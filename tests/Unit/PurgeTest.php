<?php

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\JobHandler;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\PurgeJob;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;

const ACF_Z1 = '11111111111111111111111111111111';
const ACF_Z2 = '22222222222222222222222222222222';

function acfZones(bool $default = true): ZoneMap
{
    $map = new ZoneMap(acfTempDir() . '/zones.php', [
        ['key' => 'example.com', 'hosts' => ['example.com']],
        ['key' => 'shop', 'hosts' => ['shop.example.org']],
    ]);
    $map->save(['shop' => ACF_Z2], $default ? ACF_Z1 : '');

    return $map;
}

/**
 * A Purger on the test zone map, answering from `$responses`; it is also bound in the container
 * so the collector and the queued job use it.
 */
function acfPurger(array $responses, ?array &$history = null, ?Closure $now = null, bool $default = true): Purger
{
    $client = new Client('tok-test', acfMockHandler($responses, $history));
    $purger = new Purger(acfZones($default), $client, new UrlBuilder('https://example.com/'), $now);
    \Illuminate\Container\Container::getInstance()->instance(Purger::class, $purger);

    return $purger;
}

function acfBody(\Psr\Http\Message\RequestInterface $request): array
{
    return json_decode((string) $request->getBody(), true);
}

function acfJobs(): array
{
    return Capsule::table('acf_purge_jobs')->orderBy('id')->get()->all();
}

beforeEach(function () {
    $this->app = acfReset();
    config(['cms.settings.aCloudflare.purge' => ['window' => 0]]);
    Jobs::register(Purger::JOB, PurgeJob::class);
    UrlBuilder::resetWarning();
});

it('makes no API call before the response: one deferred send for the whole request', function () {
    acfPurger([acfCfOk(['id' => 'p1'])], $history);
    $collector = PurgeCollector::instance();

    $collector->add('/news/', 'doc_save', null, 5);
    $collector->add(['https://example.com/news/', '/'], 'doc_save', null, 5);
    $collector->add('/sitemap.xml', 'doc_save', null, 5);

    expect($history)->toBe([])
        ->and(acfJobs())->toBe([])
        ->and(AcfTestCore::$deferred)->toHaveCount(1)
        ->and(PurgeCollector::instance())->toBe($collector);

    AcfTestCore::runDeferred();

    expect($history)->toHaveCount(1)
        ->and((string) $history[0]->getUri())->toEndWith('/zones/' . ACF_Z1 . '/purge_cache')
        ->and(acfBody($history[0]))->toBe(['files' => [
            'https://example.com/news/', 'https://example.com/', 'https://example.com/sitemap.xml',
        ]])
        ->and(acfJobs())->toHaveCount(1)
        ->and(acfJobs()[0]->status)->toBe('done')
        ->and(acfJobs()[0]->reason)->toBe('doc_save');
});

it('schedules again after a flush', function () {
    acfPurger([acfCfOk([]), acfCfOk([])], $history);
    $collector = PurgeCollector::instance();

    $collector->add('/a', 'x');
    AcfTestCore::runDeferred();
    $collector->add('/b', 'x');

    expect(AcfTestCore::$deferred)->toHaveCount(1);
    AcfTestCore::runDeferred();
    expect($history)->toHaveCount(2);
});

it('holds a console purge until the CMS has cleared its page cache, and sends a manual one at once', function () {
    $this->app->console = true;
    acfPurger([acfCfOk([]), acfCfOk([])], $history);
    $collector = PurgeCollector::instance();

    $collector->add('/a', 'import');

    expect(AcfTestCore::$deferred)->toBe([])->and($history)->toHaveCount(0);

    $collector->release();

    expect($history)->toHaveCount(1)
        ->and(acfBody($history[0])['files'])->toBe(['https://example.com/a']);

    $collector->add('/b', 'manual');

    expect($history)->toHaveCount(2);

    $collector->release();

    expect($history)->toHaveCount(2);
});

it('lets CollectPurgeUrls listeners add URLs, with reason, document id and URLs', function () {
    $seen = [];

    app('events')->listen(Purger::EVENT_COLLECT, function (array $payload) use (&$seen) {
        $seen[] = $payload;

        return ['/shop/cart/', ['https://shop.example.org/item-5'], 42, null];
    });
    app('events')->listen(Purger::EVENT_COLLECT, fn () => 'https://example.com/feed.xml');

    $outcomes = acfPurger([acfCfOk([]), acfCfOk([])], $history)->purge([
        ['reason' => 'doc_save', 'document_id' => 5, 'urls' => ['/news/']],
    ]);

    $files = [];

    foreach ($history as $request) {
        $files[] = acfBody($request)['files'];
    }

    expect($seen)->toBe([['reason' => 'doc_save', 'document_id' => 5, 'urls' => ['https://example.com/news/']]])
        ->and($files)->toBe([
            ['https://example.com/news/', 'https://example.com/shop/cart/', 'https://example.com/feed.xml'],
            ['https://shop.example.org/item-5'],
        ])
        ->and($outcomes)->toHaveCount(2)
        ->and(array_column($outcomes, 'zone'))->toBe([ACF_Z1, ACF_Z2]);
});

it('dispatches aCloudflare.Purged per host after success', function () {
    $purged = [];
    app('events')->listen(Purger::EVENT_PURGED, function (array $payload) use (&$purged) {
        $purged[] = $payload;
    });

    acfPurger([acfCfOk([])], $history, fn () => 1_800_000_000)->purge([
        ['reason' => 'doc_save', 'urls' => ['https://example.com/a', 'https://www.example.com/b']],
    ]);

    expect($purged)->toBe([
        ['host' => 'example.com', 'urls' => ['https://example.com/a'], 'prefixes' => [], 'all' => false, 'reason' => 'doc_save', 'at' => date(DATE_ATOM, 1_800_000_000)],
        ['host' => 'www.example.com', 'urls' => ['https://www.example.com/b'], 'prefixes' => [], 'all' => false, 'reason' => 'doc_save', 'at' => date(DATE_ATOM, 1_800_000_000)],
    ]);
});

it('purges prefixes after the URLs, with no scheme or query, the site root as its exact URL', function () {
    $purged = [];
    app('events')->listen(Purger::EVENT_PURGED, function (array $payload) use (&$purged) {
        $purged[] = $payload;
    });
    $collector = PurgeCollector::instance();
    acfPurger([acfCfOk([]), acfCfOk([])], $history, fn () => 1_800_000_000);

    $collector->add('/shop/toys/robot', 'scommerce');
    $collector->prefix(['/shop/toys/', 'https://www.example.com/shop/?page=2', '/'], 'scommerce');
    AcfTestCore::runDeferred();

    expect(array_map(fn ($r) => acfBody($r), $history))->toBe([
        ['files' => ['https://example.com/shop/toys/robot', 'https://example.com/']],
        ['prefixes' => ['example.com/shop/toys/', 'www.example.com/shop/']],
    ])
        ->and(json_decode(acfJobs()[0]->prefixes, true))->toBe(['example.com/shop/toys/', 'www.example.com/shop/'])
        ->and(acfJobs()[0]->status)->toBe('done')
        ->and(array_column($purged, 'prefixes', 'host'))->toBe(['example.com' => ['example.com/shop/toys/'], 'www.example.com' => ['www.example.com/shop/']]);
});

it('purges a prefix from cloudflare:purge --prefix', function () {
    acfPurger([acfCfOk([])], $history);
    $command = new \Elcreator\aCloudflare\Console\PurgeCommand();
    $command->setLaravel($this->app);
    $code = $command->run(new \Symfony\Component\Console\Input\ArrayInput(['--prefix' => ['/water-filters/']]), $out = new \Symfony\Component\Console\Output\BufferedOutput());

    expect($code)->toBe(0)
        ->and(acfBody($history[0]))->toBe(['prefixes' => ['example.com/water-filters/']])
        ->and($out->fetch())->toContain('0 URL(s), 1 prefix(es)');
});

it('sends prefixes alone without purging everything, and escalates past purge.prefix_requests', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'prefix_requests' => 1]]);
    $purger = acfPurger([acfCfOk([]), acfCfOk([])], $history);

    $purger->purge([['reason' => 'scommerce', 'prefixes' => ['/shop/']]]);
    $purger->purge([['reason' => 'scommerce', 'prefixes' => array_map(fn ($i) => '/c' . $i . '/', range(1, 101))]]);

    expect(acfBody($history[0]))->toBe(['prefixes' => ['example.com/shop/']])
        ->and(acfBody($history[1]))->toBe(['purge_everything' => true])
        ->and((bool) acfJobs()[1]->everything)->toBeTrue()
        ->and(acfJobs()[1]->cf_error)->toContain('101 prefixes need more than 1 requests of 100');
});

it('retries a rate-limited prefix purge through the queue instead of purging everything', function () {
    $purger = acfPurger([acfCfError(429, 10000, 'Rate limited')], $history);

    $purger->purge([['reason' => 'scommerce', 'prefixes' => ['/shop/']]]);

    expect($history)->toHaveCount(1)
        ->and(acfJobs()[0]->status)->toBe('queued')
        ->and((bool) acfJobs()[0]->everything)->toBeFalse();
});

it('round-trips prefixes against the fake API, which refuses a scheme or a query string', function () {
    $fake = new FakeCloudflare(null, [ACF_Z1 => 'example.com']);
    $client = new Client('tok-fake', $fake);

    $client->post('zones/' . ACF_Z1 . '/purge_cache', ['prefixes' => ['example.com/shop/']]);

    expect($fake->purges[0]['body'])->toBe(['prefixes' => ['example.com/shop/']])
        ->and(fn () => $client->post('zones/' . ACF_Z1 . '/purge_cache', ['prefixes' => ['https://example.com/shop/']]))->toThrow(ApiException::class)
        ->and(fn () => $client->post('zones/' . ACF_Z1 . '/purge_cache', ['prefixes' => ['example.com/shop/?a=1']]))->toThrow(ApiException::class);
});

it('purges everything in every zone, or in the zone of one host', function () {
    $purged = [];
    app('events')->listen(Purger::EVENT_PURGED, function (array $payload) use (&$purged) {
        $purged[] = $payload['host'] . ':' . ($payload['all'] ? 'all' : 'urls');
    });

    $purger = acfPurger([acfCfOk([]), acfCfOk([]), acfCfOk([])], $history);
    $purger->purge([['reason' => 'site_refresh', 'everything' => true]]);
    $purger->purge([['reason' => 'manual', 'host' => 'shop.example.org', 'everything' => true, 'urls' => ['/ignored']]]);

    expect(array_map(fn ($r) => acfBody($r), $history))->toBe(array_fill(0, 3, ['purge_everything' => true]))
        ->and((string) $history[2]->getUri())->toContain(ACF_Z2)
        ->and($purged)->toBe(['shop.example.org:all', 'example.com:all', 'shop.example.org:all'])
        ->and(acfJobs()[0]->urls)->toBeNull()
        ->and((bool) acfJobs()[0]->everything)->toBeTrue();
});

it('merges URLs into Purge Everything when both are asked in one zone', function () {
    $collector = PurgeCollector::instance();
    acfPurger([acfCfOk([])], $history);

    $collector->add('/a', 'doc_save');
    $collector->all('chunk_save', 'example.com');
    AcfTestCore::runDeferred();

    expect($history)->toHaveCount(1)
        ->and(acfBody($history[0]))->toBe(['purge_everything' => true])
        ->and(acfJobs()[0]->reason)->toBe('doc_save,chunk_save');
});

it('learns the URL limit from the error and re-batches', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'batch_size' => 50]]);
    $urls = array_map(fn ($i) => 'https://example.com/p' . $i, range(1, 40));

    acfPurger([
        acfCfError(400, 1004, 'You may purge a maximum of 30 files per request'),
        acfCfOk([]),
        acfCfOk([]),
    ], $history)->purge([['reason' => 'import', 'urls' => $urls]]);

    expect(array_map(fn ($r) => count(acfBody($r)['files']), $history))->toBe([40, 30, 10])
        ->and(State::get(Purger::STATE_LIMIT))->toBe(30)
        ->and(acfJobs()[0]->status)->toBe('done');

    // The next purge starts from the learned limit.
    acfPurger([acfCfOk([]), acfCfOk([])], $next)->purge([['reason' => 'import', 'urls' => $urls]]);
    expect(array_map(fn ($r) => count(acfBody($r)['files']), $next))->toBe([30, 10]);
});

it('escalates to Purge Everything when rate-limited, with a log line', function () {
    $purged = [];
    app('events')->listen(Purger::EVENT_PURGED, function (array $payload) use (&$purged) {
        $purged[] = $payload;
    });

    acfPurger([
        acfCfError(429, 971, 'Please wait and consider throttling your request speed'),
        acfCfOk([]),
    ], $history)->purge([['reason' => 'import', 'urls' => ['/a', '/b']]]);

    $job = acfJobs()[0];
    $log = array_column(AcfTestCore::$events, 2);

    expect(acfBody($history[1]))->toBe(['purge_everything' => true])
        ->and($job->status)->toBe('done')
        ->and((bool) $job->everything)->toBeTrue()
        ->and($job->cf_error)->toContain('Escalated to Purge Everything')
        ->and(implode("\n", $log))->toContain('Purge of 2 URL(s) in zone ' . ACF_Z1 . ' escalated to Purge Everything')
        ->and($purged[0]['all'])->toBeTrue()
        ->and($purged[0]['urls'])->toBe([]);
});

it('escalates when the URLs need more batches than allowed', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'batch_size' => 2, 'max_batches' => 1]]);

    acfPurger([acfCfOk([])], $history)->purge([['reason' => 'import', 'urls' => ['/a', '/b', '/c']]]);

    expect($history)->toHaveCount(1)
        ->and(acfBody($history[0]))->toBe(['purge_everything' => true])
        ->and((bool) acfJobs()[0]->everything)->toBeTrue();
});

it('fails an auth refusal without escalating or retrying', function () {
    acfPurger([acfCfError(403, 10000, 'Authentication error')], $history)->purge([['reason' => 'x', 'urls' => ['/a']]]);

    expect($history)->toHaveCount(1)
        ->and(acfJobs()[0]->status)->toBe('failed')
        ->and(acfJobs()[0]->cf_error)->toContain('10000')
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(0);
});

it('retries a transient failure through the queue', function () {
    $purger = acfPurger([acfCfError(503, 0, 'Service unavailable'), acfCfOk([])], $history);

    $purger->purge([['reason' => 'x', 'urls' => ['/a']]]);

    $task = Capsule::table('system_cli_tasks')->first();

    expect(acfJobs()[0]->status)->toBe('queued')
        ->and((int) acfJobs()[0]->attempts)->toBe(1)
        ->and($task->type)->toBe(JobHandler::TYPE)
        ->and($task->target)->toBe(Purger::JOB_KEY)
        ->and(json_decode($task->payload_json, true)['job'])->toBe(Purger::JOB);

    $result = Jobs::run(Purger::JOB);

    expect($result['message'])->toBe('1/1 purge(s) sent')
        ->and(acfJobs()[0]->status)->toBe('done')
        ->and((int) acfJobs()[0]->attempts)->toBe(2)
        ->and(acfBody($history[1]))->toBe(['files' => ['https://example.com/a']]);
});

it('gives up after the configured attempts', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 0, 'max_attempts' => 1]]);

    acfPurger([acfCfError(502, 0, 'Bad gateway')])->purge([['reason' => 'x', 'urls' => ['/a']]]);

    expect(acfJobs()[0]->status)->toBe('failed')
        ->and(acfJobs()[0]->cf_error)->toContain('Gave up after 1 attempt(s)')
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(0);
});

it('retries an escalated purge as Purge Everything', function () {
    $purger = acfPurger([
        acfCfError(429, 971, 'Slow down'),
        acfCfError(429, 971, 'Slow down'),
        acfCfOk([]),
    ], $history);

    $purger->purge([['reason' => 'x', 'urls' => ['/a']]]);

    expect(acfJobs()[0]->status)->toBe('queued')->and((bool) acfJobs()[0]->everything)->toBeTrue();

    $purger->drain();

    expect(acfBody($history[2]))->toBe(['purge_everything' => true])
        ->and(acfJobs()[0]->status)->toBe('done');
});

it('merges purges of one zone inside the window into one later call', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 10]]);
    $clock = 1_000;
    $purger = acfPurger([acfCfOk([]), acfCfOk([])], $history, function () use (&$clock) {
        return $clock;
    });

    $purger->purge([['reason' => 'doc_save', 'urls' => ['/a']]]);
    $clock = 1_003;
    $second = $purger->purge([['reason' => 'doc_save', 'urls' => ['/b']]]);

    expect($history)->toHaveCount(1)
        ->and($second[0]['status'])->toBe('queued')
        ->and(Capsule::table('system_cli_tasks')->where('target', Purger::JOB_KEY)->count())->toBe(1);

    $clock = 1_011;
    $purger->purge([['reason' => 'doc_save', 'urls' => ['/c']]]);

    expect($history)->toHaveCount(2)
        ->and(acfBody($history[1]))->toBe(['files' => ['https://example.com/b', 'https://example.com/c']])
        ->and(array_column(acfJobs(), 'status'))->toBe(['done', 'done', 'done']);
});

it('ignores the window when asked to purge now', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 60]]);
    $purger = acfPurger([acfCfOk([]), acfCfOk([])], $history);

    $purger->purge([['reason' => 'a', 'urls' => ['/a']]]);
    $purger->purge([['reason' => 'b', 'urls' => ['/b']]], true);

    expect($history)->toHaveCount(2);
});

it('never sends localhost URLs or hosts without a zone, and says so', function () {
    acfPurger([], $history, null, false)->purge([
        ['reason' => 'x', 'urls' => ['http://localhost/a', 'http://127.0.0.1/b', 'https://unknown.test/c', 'mailto:a@b.c']],
    ]);

    $log = implode("\n", array_column(AcfTestCore::$events, 2));

    expect($history)->toBe([])
        ->and(acfJobs())->toBe([])
        ->and($log)->toContain('Skipped 2 purge URL(s) on a local host')
        ->and($log)->toContain('No Cloudflare zone is mapped for: unknown.test');
});

it('moves full loopback URLs onto a pinned purge.site_url and sends them', function () {
    config(['cms.settings.aCloudflare.purge' => ['site_url' => 'https://example.com/']]);
    $builder = new UrlBuilder('https://example.com/');

    expect($builder->absolute('http://localhost:8081/news/?p=2'))->toBe('https://example.com/news/?p=2')
        ->and($builder->absolute('http://127.0.0.1/a'))->toBe('https://example.com/a')
        ->and($builder->absolute('https://other.example.org/a'))->toBe('https://other.example.org/a');

    acfPurger([acfCfOk([])], $history)->purge([['reason' => 'doc_save', 'urls' => ['http://localhost:8081/news/']]]);

    expect(acfBody($history[0]))->toBe(['files' => ['https://example.com/news/']]);

    config(['cms.settings.aCloudflare.purge' => ['site_url' => 'http://localhost/']]);

    expect((new UrlBuilder('https://example.com/'))->absolute('http://localhost:8081/a'))->toBe('http://localhost:8081/a');
});

it('builds absolute URLs from paths, hosts and the site URL', function () {
    $builder = new UrlBuilder('https://example.com/sub/');
    AcfTestCore::$urls = [7 => 'https://example.com/sub/about/', 8 => 'news/item.html'];

    expect($builder->absolute('/a'))->toBe('https://example.com/a')
        ->and($builder->absolute('a/b'))->toBe('https://example.com/sub/a/b')
        ->and($builder->absolute('/a', 'shop.example.org'))->toBe('https://shop.example.org/a')
        ->and($builder->absolute('//cdn.example.com/x'))->toBe('https://cdn.example.com/x')
        ->and($builder->absolute('http://example.com/x'))->toBe('http://example.com/x')
        ->and($builder->absolute('javascript:alert(1)'))->toBeNull()
        ->and($builder->absolute('  '))->toBeNull()
        ->and($builder->forDocument(7))->toBe('https://example.com/sub/about/')
        ->and($builder->forDocument(8))->toBe('https://example.com/sub/news/item.html')
        ->and($builder->forDocument(9))->toBeNull();
});

it('warns once when a console process builds URLs on localhost', function () {
    $this->app->console = true;
    AcfTestCore::$config['site_url'] = '';

    (new UrlBuilder())->absolute('/a');
    (new UrlBuilder())->absolute('/b');

    $warnings = array_filter(AcfTestCore::$events, fn ($e) => str_contains($e[2], 'http://localhost/'));

    expect($warnings)->toHaveCount(1)->and(array_values($warnings)[0][1])->toBe(2);
});

it('takes the site_url setting when EVO_SITE_URL is not defined', function () {
    AcfTestCore::$config['site_url'] = 'https://example.com/';

    expect((new UrlBuilder())->absolute('/a'))->toBe('https://example.com/a')
        ->and(AcfTestCore::$events)->toBe([]);
});

it('prefers purge.site_url, then a non-loopback base, for URLs built from paths', function () {
    AcfTestCore::$config['site_url'] = 'https://example.com/';

    expect((new UrlBuilder())->absolute('/a'))->toBe('https://example.com/a');

    config(['cms.settings.aCloudflare.purge' => ['site_url' => 'https://www.example.com']]);

    expect((new UrlBuilder())->absolute('/a', 'shop.example.org'))->toBe('https://shop.example.org/a')
        ->and((new UrlBuilder())->siteUrl())->toBe('https://www.example.com/');
});

it('never lets a failing console flush break the caller', function () {
    $this->app->console = true;
    $collector = new PurgeCollector(new Purger(acfZones(), new Client('tok', acfMockHandler([])), new UrlBuilder('https://example.com/'), fn () => throw new RuntimeException('clock broke')));

    $collector->add('/a', 'import');
    $collector->release();

    expect(implode("\n", array_column(AcfTestCore::$events, 2)))->toContain('Purge failed: clock broke');
});

it('puts claimed rows back in the queue when something other than the API fails', function () {
    $calls = 0;
    $purger = new Purger(acfZones(), new Client('tok', acfMockHandler([])), new UrlBuilder('https://example.com/'), function () use (&$calls) {
        // record() reads the clock first; the send then fails on the second read.
        if (++$calls === 2) {
            throw new RuntimeException('state broke');
        }

        return 1_000;
    });

    $purger->purge([['reason' => 'x', 'urls' => ['/a']]]);

    expect(acfJobs()[0]->status)->toBe('queued')
        ->and(acfJobs()[0]->cf_error)->toBe('state broke');
});
