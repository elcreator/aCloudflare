<?php

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\RedirectsCommand;
use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Manager\Ui;
use Elcreator\aCloudflare\Purge\DocumentTree;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Redirects\NotFoundSuggestions;
use Elcreator\aCloudflare\Redirects\RedirectList;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Elcreator\aCloudflare\Redirects\RedirectSyncJob;
use Elcreator\aCloudflare\Redirects\Sources;
use Elcreator\aCloudflare\Rules\PhaseRules;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A class that exists, standing in for sSeo's (whose real name must never be autoloaded here). */
const ACF_SSEO_PRESENT = 'stdClass';

const ACF_SSEO_ABSENT = 'Acf\Test\NoSuchSeo';

const ACF_REDIRECT_PHASE = 'http_request_dynamic_redirect';

/** A person's redirect rule in the same phase: must never appear in a request. */
const ACF_HUMAN_REDIRECT = [
    'id' => 'human-redirect',
    'ref' => 'human-redirect',
    'description' => 'made in the dashboard',
    'expression' => '(http.request.uri.path eq "/promo")',
    'action' => 'redirect',
    'action_parameters' => ['from_value' => ['status_code' => 302, 'target_url' => ['value' => 'https://example.com/sale']]],
    'enabled' => true,
];

function acfRedirectSync(callable $handler, array $zones = [ACF_EZ1], string $sseo = ACF_SSEO_ABSENT): RedirectSync
{
    $sync = new RedirectSync(new Client('tok-redirects', $handler), acfEdgeZones($zones), new Sources($sseo, new UrlBuilder('https://example.com/')), acfEdgeTokens());
    Illuminate\Container\Container::getInstance()->instance(RedirectSync::class, $sync);

    return $sync;
}

function acfSSeoTable(array $rows = []): void
{
    Capsule::schema()->create('s_redirects', function (Blueprint $table) {
        $table->increments('id');
        $table->string('old_url', 512);
        $table->string('new_url', 512);
        $table->string('type', 8)->default('301');
        $table->string('site_key', 64)->default('');
        $table->timestamps();
    });

    foreach ($rows as $row) {
        Capsule::table('s_redirects')->insert($row);
    }
}

function acfRedirectPost(string $path, array $data = []): Request
{
    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => 'csrf-redirects']);
}

function acfRedirectJson(\Illuminate\Http\JsonResponse $response): array
{
    return json_decode((string) $response->getContent(), true);
}

/** Paths the preview would send, per zone. */
function acfRedirectPaths(RedirectSync $sync): array
{
    $paths = [];

    foreach ($sync->preview() as $plan) {
        $paths[$plan['zone']] = array_map(static fn ($i) => $i['source'] . ' ' . $i['path'] . ' -> ' . $i['target'] . ' ' . $i['status'], $plan['items']);
    }

    return $paths;
}

final class AcfNotFoundSignals
{
    public function __construct(private array $rows)
    {
    }

    public function contractVersion(): int
    {
        return 1;
    }

    public function notFoundReport(DateTimeInterface $from, DateTimeInterface $to, int $limit = 100): array
    {
        return $this->rows;
    }
}

beforeEach(function () {
    $this->app = acfReset();
    Jobs::register(RedirectSync::JOB, RedirectSyncJob::class);
    $_SESSION = ['_token' => 'csrf-redirects'];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    Ui::$evoUi = null;
});

afterEach(function () {
    Capsule::schema()->dropIfExists('s_redirects');
    $_SESSION = [];
});

// ---------------------------------------------------------------- sources

it('collects the package list, sSeo, moved documents and weblinks in priority order', function () {
    RedirectList::put('', '/old-manual', '/new-manual', 301, 'manual');
    RedirectList::put('example.com', '/moved', 'https://example.com/moved-here', 301, 'move', 7);
    acfSSeoTable([['old_url' => '/from-sseo', 'new_url' => 'https://example.com/to-sseo', 'type' => '302', 'site_key' => '']]);
    Capsule::table('site_content')->insert([
        ['id' => 20, 'parent' => 0, 'alias' => 'link', 'type' => 'reference', 'content' => '21', 'published' => 1, 'deleted' => 0],
        ['id' => 21, 'parent' => 0, 'alias' => 'page', 'type' => 'document', 'content' => '', 'published' => 1, 'deleted' => 0],
        ['id' => 22, 'parent' => 0, 'alias' => 'off', 'type' => 'reference', 'content' => 'https://x.test/', 'published' => 0, 'deleted' => 0],
    ]);
    AcfTestCore::$urls = [20 => 'https://example.com/link', 21 => 'https://example.com/page', 22 => 'https://example.com/off'];

    $sync = acfRedirectSync(acfMockHandler([]), [ACF_EZ1], ACF_SSEO_PRESENT);

    expect(acfRedirectPaths($sync)[ACF_EZ1])->toBe([
        'manual /old-manual -> https://example.com/new-manual 301',
        'sseo /from-sseo -> https://example.com/to-sseo 302',
        'move /moved -> https://example.com/moved-here 301',
        'weblink /link -> https://example.com/page 302',
    ]);
});

it('ignores sSeo rows when sSeo is not installed, even if its table is there', function () {
    acfSSeoTable([['old_url' => '/from-sseo', 'new_url' => '/to-sseo', 'type' => '301', 'site_key' => '']]);
    RedirectList::put('', '/old', '/new', 301, 'manual');

    $built = acfRedirectSync(acfMockHandler([]))->build();

    expect($built['sseo'])->toBeFalse()
        ->and(array_column($built['plans'][0]['items'], 'source'))->toBe(['manual']);
});

it('maps an sSeo site_key to that site\'s zone and hosts only', function () {
    acfSSeoTable([
        ['old_url' => '/shop-old', 'new_url' => '/shop-new', 'type' => '301', 'site_key' => 'shop'],
        ['old_url' => 'https://example.com/main-old', 'new_url' => '/main-new', 'type' => '308', 'site_key' => ''],
    ]);

    $plans = acfRedirectSync(acfMockHandler([]), [ACF_EZ1, ACF_EZ2], ACF_SSEO_PRESENT)->preview();
    $byZone = array_column($plans, null, 'zone');

    expect($byZone[ACF_EZ2]['items'][0]['path'])->toBe('/shop-old')
        ->and($byZone[ACF_EZ2]['items'][0]['hosts'])->toBe(['shop.example.org', 'www.shop.example.org'])
        ->and($byZone[ACF_EZ2]['rules'][0]['expression'])->toBe('(http.host in {"shop.example.org" "www.shop.example.org"} and http.request.uri.path eq "/shop-old")')
        ->and($byZone[ACF_EZ1]['items'][0]['path'])->toBe('/main-old')
        ->and($byZone[ACF_EZ1]['items'][0]['status'])->toBe(308)
        ->and($byZone[ACF_EZ1]['items'][0]['target'])->toBe('https://example.com/main-new')
        ->and(count($byZone[ACF_EZ1]['items']))->toBe(1);
});

it('never lets a foreign value into an expression, and says why a redirect is not sent', function () {
    acfSSeoTable([
        ['old_url' => '/a" or true or "', 'new_url' => '/x', 'type' => '301', 'site_key' => ''],
        ['old_url' => '/search?q=1', 'new_url' => '/x', 'type' => '301', 'site_key' => ''],
        ['old_url' => '/blog/*', 'new_url' => '/x', 'type' => '301', 'site_key' => ''],
        ['old_url' => '/same', 'new_url' => 'https://example.com/same', 'type' => '301', 'site_key' => ''],
        ['old_url' => '/dup', 'new_url' => '/from-sseo', 'type' => '301', 'site_key' => ''],
        ['old_url' => '/bad-target', 'new_url' => 'javascript:alert(1)', 'type' => '301', 'site_key' => ''],
    ]);
    RedirectList::put('', '/dup', '/from-list', 301, 'manual');

    $built = acfRedirectSync(acfMockHandler([]), [ACF_EZ1], ACF_SSEO_PRESENT)->build();
    $reasons = array_column($built['skipped'], 'reason', 'value');

    expect($built['plans'][0]['items'])->toHaveCount(1)
        ->and($built['plans'][0]['items'][0]['target'])->toBe('https://example.com/from-list')
        ->and($reasons)->toBe([
            '/a" or true or "' => 'invalid',
            '/search?q=1' => 'query',
            '/blog/*' => 'wildcard',
            'javascript:alert(1)' => 'target',
            '/same' => 'loop',
            '/dup' => 'duplicate',
        ])
        ->and(json_encode($built['plans']))->not->toContain('or true');
});

/** A document listener on example.com; `$rename` saves document 3 as the core does (listing still old during the save). */
function acfMoveSetup(object $t): Closure
{
    $zones = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $zones->save([], ACF_EZ1);
    $events = $t->app->make('events');
    (new DocumentEvents(new DocumentTree(new UrlBuilder('https://example.com/')), $zones, new PurgeCollector()))->register($events);

    return function (string $alias) use ($events): void {
        $events->dispatch('evolution.OnBeforeDocFormSave', [['mode' => 'upd', 'id' => 3]]);
        Capsule::table('site_content')->where('id', 3)->update(['alias' => $alias]);
        // makeUrl() still answers the old URL during OnDocFormSave; the listing refreshes afterwards.
        $events->dispatch('evolution.OnDocFormSave', [['mode' => 'upd', 'id' => 3]]);
        AcfTestCore::$urls[3] = 'https://example.com/' . $alias;
    };
}

it('logs a 301 to the document when a public page changes its alias, resolved when rules are built', function () {
    Capsule::table('site_content')->insert(['id' => 3, 'parent' => 0, 'alias' => 'article', 'published' => 1, 'deleted' => 0]);
    AcfTestCore::$urls = [3 => 'https://example.com/article'];
    $rename = acfMoveSetup($this);
    RedirectList::put('', '/promo', 'https://example.com/article', 301, 'manual');

    $rename('story');
    $rows = array_map(static fn ($r) => [$r['host'], $r['old_path'], $r['target'], $r['source'], $r['document_id']], RedirectList::all());
    $paths = acfRedirectPaths(acfRedirectSync(acfMockHandler([])));

    expect($rows)->toBe([
        ['', '/promo', '[~3~]', 'manual', null],
        ['example.com', '/article', '[~3~]', 'move', 3],
    ])->and($paths[ACF_EZ1])->toBe([
        'manual /promo -> https://example.com/story 301',
        'move /article -> https://example.com/story 301',
    ]);
});

it('skips the old address of a page that moved back there, and keeps no chain', function () {
    Capsule::table('site_content')->insert(['id' => 3, 'parent' => 0, 'alias' => 'article', 'published' => 1, 'deleted' => 0]);
    AcfTestCore::$urls = [3 => 'https://example.com/article'];
    $rename = acfMoveSetup($this);

    $rename('story');
    $rename('tale');
    $rename('article');
    $built = acfRedirectSync(acfMockHandler([]))->build();

    expect(array_map(static fn ($i) => $i['path'] . ' -> ' . $i['target'], $built['plans'][0]['items']))
        ->toBe(['/story -> https://example.com/article', '/tale -> https://example.com/article'])
        ->and(array_column($built['skipped'], 'reason', 'value'))->toBe(['/article' => 'loop']);
});

it('queues a redirect sync after a move once redirect rules are live', function () {
    Capsule::table('site_content')->insert(['id' => 3, 'parent' => 0, 'alias' => 'article', 'published' => 1, 'deleted' => 0]);
    AcfTestCore::$urls = [3 => 'https://example.com/article'];
    $rename = acfMoveSetup($this);
    State::put(RedirectSync::STATE, ['zones' => [ACF_EZ1 => ['hash' => 'h', 'live' => 1]]]);

    $rename('story');

    expect(Capsule::table('system_cli_tasks')->count())->toBe(1);
});

it('builds the same rules in the console, where the CMS builds URLs on localhost', function () {
    RedirectList::put('', '/old', '/new', 301, 'manual');
    RedirectList::put('example.com', '/moved', '[~21~]', 301, 'move', 21);
    Capsule::table('site_content')->insert([
        ['id' => 20, 'parent' => 0, 'alias' => 'link', 'type' => 'reference', 'content' => '[~21~]#top', 'published' => 1, 'deleted' => 0],
        ['id' => 21, 'parent' => 0, 'alias' => 'page', 'type' => 'document', 'content' => '', 'published' => 1, 'deleted' => 0],
    ]);
    $zones = acfEdgeZones();
    $build = function (string $base) use ($zones): array {
        AcfTestCore::$urls = [20 => $base . 'link', 21 => $base . 'page'];
        $sync = new RedirectSync(new Client('t', acfMockHandler([])), $zones, new Sources(ACF_SSEO_ABSENT, new UrlBuilder($base)), acfEdgeTokens());

        return $sync->preview()[0];
    };

    $manager = $build('https://example.com/');
    $console = $build('http://localhost/');

    expect($console['hash'])->toBe($manager['hash'])
        ->and(array_column($console['items'], 'target', 'path'))->toBe([
            '/old' => 'https://example.com/new',
            '/moved' => 'https://example.com/page',
            '/link' => 'https://example.com/page#top',
        ])
        ->and(json_encode($console['rules']))->not->toContain('localhost');
});

it('does not log a move of a page that was never public', function () {
    Capsule::table('site_content')->insert(['id' => 3, 'parent' => 0, 'alias' => 'draft', 'published' => 0, 'deleted' => 0]);
    AcfTestCore::$urls = [3 => 'https://example.com/draft'];
    $zones = new ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $zones->save([], ACF_EZ1);
    $events = $this->app->make('events');
    (new DocumentEvents(new DocumentTree(new UrlBuilder('https://example.com/')), $zones, new PurgeCollector()))->register($events);

    $events->dispatch('evolution.OnBeforeDocFormSave', [['mode' => 'upd', 'id' => 3]]);
    Capsule::table('site_content')->where('id', 3)->update(['alias' => 'final', 'published' => 1]);
    AcfTestCore::$urls[3] = 'https://example.com/final';
    $events->dispatch('evolution.OnDocFormSave', [['mode' => 'upd', 'id' => 3]]);

    expect(RedirectList::all())->toBe([]);
});

// ---------------------------------------------------------------- sync

it('creates the entrypoint with exactly the previewed rules when there is none', function () {
    RedirectList::put('', '/old', '/new', 301, 'manual');
    $sync = acfRedirectSync(acfMockHandler([
        acfCfError(404, 10003, 'Could not find entrypoint ruleset'),
        acfCfOk(['id' => 'rs-r', 'rules' => [['id' => 'r1', 'ref' => RedirectSync::ref(['example.com', 'shop.example.org', 'www.example.com', 'www.shop.example.org'], '/old')]]]),
    ], $history));
    $plan = $sync->preview()[0];

    $result = $sync->apply();

    expect($result[0]['status'])->toBe('changed')
        ->and($history)->toHaveCount(2)
        ->and($history[1]->getMethod())->toBe('PUT')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/phases/' . ACF_REDIRECT_PHASE . '/entrypoint')
        ->and(acfBodyOf($history[1]))->toBe(['rules' => $plan['rules']])
        ->and($plan['rules'][0])->toMatchArray([
            'action' => 'redirect',
            'action_parameters' => ['from_value' => ['status_code' => 301, 'target_url' => ['value' => 'https://example.com/new'], 'preserve_query_string' => true]],
        ])
        ->and($plan['rules'][0]['ref'])->toStartWith(RedirectSync::REF_PREFIX)
        ->and(RedirectSync::state()[ACF_EZ1])->toMatchArray(['live' => 1, 'hash' => $plan['hash'], 'error' => null, 'ruleset_id' => 'rs-r']);
});

it('never sends or deletes a redirect rule someone else made, and drops its own stale ones', function () {
    $stale = ['id' => 'stale1', 'ref' => RedirectSync::REF_PREFIX . 'gone', 'description' => 'old', 'expression' => '(http.request.uri.path eq "/gone")', 'action' => 'redirect', 'action_parameters' => [], 'enabled' => true];
    RedirectList::put('', '/old', '/new', 301, 'manual');
    $sync = acfRedirectSync(acfMockHandler([
        acfCfOk(['id' => 'rs1', 'rules' => [ACF_HUMAN_REDIRECT, $stale]]),
        acfCfOk(['id' => 'rs1', 'rules' => [ACF_HUMAN_REDIRECT]]),
        acfCfOk(['id' => 'rs1', 'rules' => [['id' => 'n1', 'ref' => 'x'], ACF_HUMAN_REDIRECT]]),
    ], $history));

    $result = $sync->apply();
    $methods = array_map(static fn ($r) => $r->getMethod() . ' ' . preg_replace('#^.*/rulesets/#', '', $r->getUri()->getPath()), $history);

    expect($result[0]['status'])->toBe('changed')
        ->and($methods)->toBe(['GET phases/' . ACF_REDIRECT_PHASE . '/entrypoint', 'DELETE rs1/rules/stale1', 'POST rs1/rules'])
        ->and(acfBodyOf($history[2])['position'])->toBe(['before' => ''])
        ->and(RedirectSync::state()[ACF_EZ1]['foreign'])->toBe(1);

    foreach ($history as $request) {
        expect((string) $request->getBody())->not->toContain('human-redirect')->not->toContain('/promo')
            ->and($request->getUri()->getPath())->not->toContain('human-redirect');
    }
});

it('keeps a person\'s redirect rule through apply and remove (fake Cloudflare)', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1] = ['id' => 'rsx', 'phase' => ACF_REDIRECT_PHASE, 'kind' => 'zone', 'rules' => [ACF_HUMAN_REDIRECT + ['version' => '1']]];
    RedirectList::put('', '/one', '/uno', 301, 'manual');
    RedirectList::put('', '/two', '/dos', 302, 'manual');
    $sync = acfRedirectSync($fake);

    $sync->apply();
    $afterApply = array_column($fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1]['rules'], 'ref');
    $sync->remove();
    $afterRemove = $fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1]['rules'];

    expect($afterApply)->toHaveCount(3)
        ->and($afterApply[2])->toBe('human-redirect')
        ->and($afterRemove)->toHaveCount(1)
        ->and($afterRemove[0])->toMatchArray(ACF_HUMAN_REDIRECT)
        ->and(array_filter($fake->requests, static fn ($r) => $r['method'] === 'PUT'))->toBe([]);
});

it('learns the quota from Cloudflare\'s refusal, sends what fits and says so plainly', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $fake->redirectLimit = 3;
    $fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1] = ['id' => 'rsx', 'phase' => ACF_REDIRECT_PHASE, 'kind' => 'zone', 'rules' => [ACF_HUMAN_REDIRECT + ['version' => '1']]];

    foreach (['/a', '/b', '/c', '/d'] as $path) {
        RedirectList::put('', $path, $path . '-new', 301, 'manual');
    }

    $sync = acfRedirectSync($fake);
    $result = $sync->apply()[0];
    $plan = $sync->preview()[0];

    expect($result['status'])->toBe('limited')
        ->and($result['live'])->toBe(2)
        ->and($result['over'])->toBe(2)
        ->and($result['error'])->toContain('allows 3 redirect rules')->toContain('1 are made elsewhere')->toContain('2 of 4 redirects are live')
        ->and(RedirectSync::limits())->toBe([ACF_EZ1 => 3])
        ->and(count($fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1]['rules']))->toBe(3)
        ->and(array_column($plan['items'], 'path'))->toBe(['/a', '/b'])
        ->and(array_column($plan['over'], 'path'))->toBe(['/c', '/d'])
        ->and(RedirectSync::state()[ACF_EZ1]['hash'])->toBe($plan['hash'])
        ->and(RedirectSync::state()[ACF_EZ1]['error'])->toBe($result['error']);

    // A second run sends nothing new and still reports the cut.
    $before = count($fake->requests);
    $again = $sync->apply()[0];

    expect($again['status'])->toBe('limited')
        ->and(array_slice(array_column($fake->requests, 'method'), $before))->toBe(['GET']);
});

it('reports a refusal without a quota as a failure with Cloudflare\'s words', function () {
    RedirectList::put('', '/old', '/new', 301, 'manual');
    $sync = acfRedirectSync(acfMockHandler([
        acfCfOk(['id' => 'rs1', 'rules' => []]),
        acfCfError(400, 20120, 'redirect target is not allowed'),
    ]));

    $result = $sync->apply()[0];

    expect($result['status'])->toBe('failed')
        ->and($result['error'])->toContain('refused')->toContain('redirect target is not allowed')
        ->and(RedirectSync::limits())->toBe([]);
});

it('reads a quota from the wordings Cloudflare uses, and never from auth or rate errors', function (int $status, int $code, string $message, ?int $limit) {
    $e = new ApiException($message, $code, $status, [['code' => $code, 'message' => $message]]);

    expect(RedirectSync::limitFrom($e))->toBe($limit);
})->with([
    'out of' => [400, 20217, 'exceeded maximum number of rules in the phase: 11 out of 10', 10],
    'maximum of' => [400, 20217, 'You can have a maximum of 10 rules', 10],
    'quota' => [400, 20217, 'rules quota exceeded (limit: 25)', 25],
    'no number' => [400, 20120, 'redirect target is not allowed', null],
    'auth' => [403, 10000, 'maximum of 10 rules', null],
    'rate' => [429, 971, 'limit of 10 rules', null],
]);

it('owns rules by prefix without changing fixed-ref ownership', function () {
    expect(PhaseRules::owned(['ref' => RedirectSync::REF_PREFIX . 'abc'], RedirectSync::REF_PREFIX))->toBeTrue()
        ->and(PhaseRules::owned(['ref' => 'acloudflare_html'], RedirectSync::REF_PREFIX))->toBeFalse()
        ->and(PhaseRules::owned(['ref' => 'x'], ''))->toBeFalse()
        ->and(PhaseRules::owned(['ref' => 'acloudflare_html'], ['acloudflare_html']))->toBeTrue();
});

it('runs as a queued job and fails the task when Cloudflare refuses', function () {
    RedirectList::put('', '/old', '/new', 301, 'manual');
    acfRedirectSync(acfMockHandler([acfCfError(500, 0, 'down'), acfCfError(500, 0, 'down')]));

    expect(fn () => (new RedirectSyncJob())->handle([]))->toThrow(RuntimeException::class, 'Redirect sync failed');
});

// ---------------------------------------------------------------- suggestions

it('offers 404 paths from aAnalytics that are valid, unredirected and not dismissed', function () {
    RedirectList::put('', '/known', '/x', 301, 'manual');
    NotFoundSuggestions::dismiss('/dismissed');
    $this->app->instance(Signals::BINDING, new AcfNotFoundSignals([
        ['path' => '/wp-login.php', 'hits' => 90, 'referrers' => ['https://a.test/' => 3, 'https://b.test/' => 1]],
        ['path' => '/known', 'hits' => 50],
        ['path' => '/dismissed', 'hits' => 40],
        ['url' => '/old-page', 'count' => 12, 'top_referrers' => [['referrer' => 'https://c.test/']]],
        ['path' => '/x" or 1', 'hits' => 5],
        ['path' => '/q?a=1', 'hits' => 5],
    ]));

    $list = (new NotFoundSuggestions(new Sources(ACF_SSEO_ABSENT, new UrlBuilder('https://example.com/'))))->list();

    expect($list)->toBe([
        ['path' => '/wp-login.php', 'hits' => 90, 'referrers' => ['https://a.test/', 'https://b.test/']],
        ['path' => '/old-page', 'hits' => 12, 'referrers' => ['https://c.test/']],
    ]);
});

it('leaves out addresses that answer 404 by design', function () {
    AcfTestCore::$config['error_page'] = 4;
    AcfTestCore::$urls[4] = 'https://example.com/404';
    BypassRegistry::saveUser(['paths' => ['/moved-cart'], 'cookies' => [], 'query_params' => []]);
    // As aAnalytics names its beacon.
    $this->app->make('events')->listen('aCloudflare.CollectBypass', static fn () => ['paths' => ['/_e', '/assets/e.js'], 'cookies' => [], 'query_params' => []]);
    $this->app->instance(Signals::BINDING, new AcfNotFoundSignals(array_map(static fn ($path) => ['path' => $path, 'hits' => 9], [
        '/_e', '/assets/e.js', '/install', '/install/index.php', '/404', '/404/',
        '/installation', '/404-shoes', '/moved-cart', '/old-page',
    ])));

    $list = (new NotFoundSuggestions(new Sources(ACF_SSEO_ABSENT, new UrlBuilder('https://example.com/'))))->list();

    expect(array_column($list, 'path'))->toBe(['/installation', '/404-shoes', '/moved-cart', '/old-page']);
});

it('has no suggestions without aAnalytics', function () {
    expect(NotFoundSuggestions::available())->toBeFalse()
        ->and((new NotFoundSuggestions(new Sources(ACF_SSEO_ABSENT)))->list())->toBe([])
        ->and(Signals::notFoundReport(new DateTimeImmutable('-1 day'), new DateTimeImmutable()))->toBeNull();
});

it('writes an accepted suggestion to sSeo when it is installed, else to the package list', function () {
    acfSSeoTable();

    $toSSeo = (new NotFoundSuggestions(null, ACF_SSEO_PRESENT))->accept('/old-page', '/new-page', 301);
    $toList = (new NotFoundSuggestions(null, ACF_SSEO_ABSENT))->accept('/other', '/elsewhere', 302);
    $sseo = Capsule::table('s_redirects')->first();

    expect($toSSeo)->toBe('sseo')
        ->and([$sseo->old_url, $sseo->new_url, (string) $sseo->type, $sseo->site_key])->toBe(['/old-page', '/new-page', '301', 'all'])
        ->and($toList)->toBe('list')
        ->and(array_map(static fn ($r) => [$r['old_path'], $r['target'], $r['status'], $r['source']], RedirectList::all()))
        ->toBe([['/other', '/elsewhere', 302, 'suggestion']]);
});

// ---------------------------------------------------------------- manager + CLI

it('adds, refuses and deletes package redirects through the page endpoints', function () {
    acfRedirectSync(acfMockHandler([]));
    $controller = new ApiController();

    $bad = acfRedirectJson($controller->saveRedirect(acfRedirectPost('redirects/save', ['old' => '/search?q=x', 'target' => 'ftp://x', 'status' => '404'])));
    $ok = acfRedirectJson($controller->saveRedirect(acfRedirectPost('redirects/save', ['old' => 'https://Example.com/old', 'target' => '/new', 'status' => '308'])));
    $row = RedirectList::all()[0];
    $deleted = acfRedirectJson($controller->deleteRedirect(acfRedirectPost('redirects/delete', ['id' => $row['id']])));
    $missing = acfRedirectJson($controller->deleteRedirect(acfRedirectPost('redirects/delete', ['id' => $row['id']])));
    $noConfirm = acfRedirectJson($controller->removeRedirects(acfRedirectPost('redirects/remove')));

    expect($bad['ok'])->toBeFalse()
        ->and(array_keys($bad['errors']))->toBe(['old', 'target', 'status'])
        ->and($bad['errors']['old'])->toContain('query string')
        ->and($ok['ok'])->toBeTrue()
        ->and($ok['queued'])->toBeFalse()
        ->and([$row['host'], $row['old_path'], $row['target'], $row['status'], $row['source']])->toBe(['example.com', '/old', '/new', 308, 'manual'])
        ->and($deleted['deleted'])->toBeTrue()
        ->and($missing['ok'])->toBeFalse()
        ->and($noConfirm['errors'])->toHaveKey('confirm');
});

it('queues a re-sync after a change once redirects were applied', function () {
    acfRedirectSync(acfMockHandler([]));
    State::put(RedirectSync::STATE, ['zones' => [ACF_EZ1 => ['hash' => 'h', 'live' => 1]]]);

    $saved = acfRedirectJson((new ApiController())->saveRedirect(acfRedirectPost('redirects/save', ['old' => '/a', 'target' => '/b'])));

    expect($saved['queued'])->toBeTrue()
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(1);
});

it('refuses redirect changes without the manage permission', function () {
    AcfTestCore::$permissions = ['acloudflare'];

    $response = (new ApiController())->saveRedirect(acfRedirectPost('redirects/save', ['old' => '/a', 'target' => '/b']));

    expect($response->getStatusCode())->toBe(403)
        ->and(RedirectList::all())->toBe([]);
});

it('renders the Redirects tab with the stored quota message and the over-quota rows', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $fake->redirectLimit = 1;
    RedirectList::put('', '/a', '/a-new', 301, 'manual');
    RedirectList::put('', '/b', '/b-new', 301, 'manual');
    $sync = acfRedirectSync($fake);
    $sync->apply();

    $dir = acfTempDir();
    $this->app->instance(TokenStore::class, new TokenStore($dir . '/none.env', '', $dir . '/www', $dir . '/www/core/', static fn () => null));
    $this->app->instance(ZoneMap::class, acfEdgeZones());
    acfViews($this->app);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('data-acf-tab="redirects"')
        ->toContain('data-acf-panel="redirects"')
        ->toContain('data-acf-redirect-error')
        ->toContain('allows 1 redirect rules')
        ->toContain('data-acf-redirect-over')
        ->toContain('data-acf-form="redirects/save"')
        ->toContain('Install aAnalytics');
});

it('previews, applies and removes from the command line', function () {
    RedirectList::put('', '/old', '/new', 301, 'manual');
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    acfRedirectSync($fake);

    $run = function (array $options): array {
        $command = new RedirectsCommand();
        $command->setLaravel($this->app);
        $output = new BufferedOutput();
        $code = $command->run(new ArrayInput($options), $output);

        return [$code, $output->fetch()];
    };

    [$previewCode, $preview] = $run([]);
    [$applyCode, $apply] = $run(['--apply' => true]);
    [, $again] = $run([]);
    [$removeCode, $remove] = $run(['--remove' => true]);

    expect($previewCode)->toBe(0)
        ->and($preview)->toContain('301 /old -> https://example.com/new [manual]')->toContain('applied: never')
        ->and($applyCode)->toBe(0)
        ->and($apply)->toContain(ACF_EZ1 . ': changed (1 live)')
        ->and($again)->toContain('applied: current')
        ->and($removeCode)->toBe(0)
        ->and($remove)->toContain(ACF_EZ1 . ': changed')
        ->and($fake->phaseRulesets[ACF_REDIRECT_PHASE][ACF_EZ1]['rules'])->toBe([]);
});

it('probes the Single Redirect permission and lists the redirects feature', function () {
    expect(\Elcreator\aCloudflare\Api\TokenCheck::FEATURES['redirects'])->toBe(['single_redirect'])
        ->and(\Elcreator\aCloudflare\Api\TokenCheck::PERMISSIONS)->toHaveKey('single_redirect');
});
