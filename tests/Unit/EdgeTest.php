<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\IpsCommand;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\aCloudflareServiceProvider;
use Illuminate\Http\Request;

function acfCfServer(array $extra = []): array
{
    return $extra + [
        'REMOTE_ADDR' => '172.70.1.2',
        'HTTP_CF_CONNECTING_IP' => '203.0.113.9',
        'HTTP_CF_VISITOR' => '{"scheme":"https"}',
        'HTTP_X_FORWARDED_FOR' => '6.6.6.6, 203.0.113.9',
        'HTTP_CLIENT_IP' => '6.6.6.6',
        'SERVER_PORT' => 80,
        'REQUEST_SCHEME' => 'http',
    ];
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir);
    $this->ranges = EdgeRanges::load();
    $this->trusted = [Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
});

afterEach(function () {
    EdgeSettings::useDir(null);
    Request::setTrustedProxies(...$this->trusted);
});

it('takes the visitor IP and scheme from a Cloudflare peer and clears the spoofable headers', function () {
    $server = EdgeEnvironment::apply(acfCfServer(), $this->ranges);

    expect($server['REMOTE_ADDR'])->toBe('203.0.113.9')
        ->and($server['CF_PEER_ADDR'])->toBe('172.70.1.2')
        ->and($server['HTTP_X_FORWARDED_FOR'])->toBe('203.0.113.9')
        ->and($server)->not->toHaveKey('HTTP_CLIENT_IP')
        ->and($server['HTTPS'])->toBe('on')
        ->and($server['SERVER_PORT'])->toBe('443')
        ->and($server['REQUEST_SCHEME'])->toBe('https');
});

it('changes nothing when the headers come from a peer outside Cloudflare', function () {
    $server = acfCfServer(['REMOTE_ADDR' => '198.51.100.7']);

    expect(EdgeEnvironment::apply($server, $this->ranges))->toBe($server);
});

it('leaves nginx real_ip alone: REMOTE_ADDR is already the visitor', function () {
    $server = acfCfServer(['REMOTE_ADDR' => '203.0.113.9', 'HTTPS' => 'on', 'SERVER_PORT' => 443]);

    expect(EdgeEnvironment::apply($server, $this->ranges))->toBe($server);
});

it('handles IPv6 peers and visitors, and IPv4-mapped peers', function () {
    $v6 = EdgeEnvironment::apply(acfCfServer(['REMOTE_ADDR' => '2a06:98c7::1', 'HTTP_CF_CONNECTING_IP' => '2001:db8::42']), $this->ranges);
    $mapped = EdgeEnvironment::apply(acfCfServer(['REMOTE_ADDR' => '::ffff:104.23.255.1']), $this->ranges);
    $outside = acfCfServer(['REMOTE_ADDR' => '2a06:98d0::1']);

    expect($v6['REMOTE_ADDR'])->toBe('2001:db8::42')
        ->and($v6['CF_PEER_ADDR'])->toBe('2a06:98c7::1')
        ->and($mapped['REMOTE_ADDR'])->toBe('203.0.113.9')
        ->and(EdgeEnvironment::apply($outside, $this->ranges))->toBe($outside);
});

it('matches non-byte-aligned prefixes and never mixes families', function () {
    expect(EdgeEnvironment::cidrMatch('162.159.255.255', '162.158.0.0/15'))->toBeTrue()
        ->and(EdgeEnvironment::cidrMatch('162.160.0.0', '162.158.0.0/15'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('104.23.255.255', '104.16.0.0/13'))->toBeTrue()
        ->and(EdgeEnvironment::cidrMatch('104.24.0.0', '104.16.0.0/13'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('2a06:98c7:ffff::1', '2a06:98c0::/29'))->toBeTrue()
        ->and(EdgeEnvironment::cidrMatch('2a06:98c8::1', '2a06:98c0::/29'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('104.16.0.1', '2606:4700::/32'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('10.0.0.1', '10.0.0.1'))->toBeTrue()
        ->and(EdgeEnvironment::cidrMatch('garbage', '10.0.0.0/8'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('10.0.0.1', '10.0.0.0/33'))->toBeFalse()
        ->and(EdgeEnvironment::cidrMatch('10.0.0.1', 'nonsense/8'))->toBeFalse();
});

it('is idempotent: a second pass keeps the original peer', function () {
    // The visitor itself inside Cloudflare's ranges (a Worker subrequest) must not become the peer.
    $once = EdgeEnvironment::apply(acfCfServer(['HTTP_CF_CONNECTING_IP' => '104.16.0.5']), $this->ranges);

    expect(EdgeEnvironment::apply($once, $this->ranges))->toBe($once)
        ->and($once['CF_PEER_ADDR'])->toBe('172.70.1.2');
});

it('ignores an invalid CF-Connecting-IP and a non-https or broken CF-Visitor', function () {
    $server = EdgeEnvironment::apply(acfCfServer(['HTTP_CF_CONNECTING_IP' => '1.2.3.4<script>', 'HTTP_CF_VISITOR' => '{"scheme":"http"}']), $this->ranges);
    $broken = EdgeEnvironment::apply(acfCfServer(['HTTP_CF_VISITOR' => 'not json']), $this->ranges);

    expect($server['REMOTE_ADDR'])->toBe('172.70.1.2')
        ->and($server)->not->toHaveKey('HTTP_X_FORWARDED_FOR')
        ->and($server)->not->toHaveKey('HTTPS')
        ->and($server['SERVER_PORT'])->toBe(80)
        ->and($broken)->not->toHaveKey('HTTPS');
});

it('does nothing in CLI or with the toggle off, and loads ranges only when needed', function () {
    $server = acfCfServer();
    $loaded = 0;
    $ranges = function () use (&$loaded) {
        $loaded++;

        return $this->ranges;
    };

    expect(EdgeEnvironment::handle($server, 'cli', true, $ranges))->toBe($server)
        ->and(EdgeEnvironment::handle($server, 'fpm-fcgi', false, $ranges))->toBe($server)
        ->and($loaded)->toBe(0)
        ->and(EdgeEnvironment::handle($server, 'fpm-fcgi', true, $ranges)['REMOTE_ADDR'])->toBe('203.0.113.9')
        ->and($loaded)->toBe(1);
});

it('leaves $_SERVER untouched when booted from the command line', function () {
    EdgeSettings::setEnabled(true);
    $before = $_SERVER;
    $_SERVER = acfCfServer() + $before;
    $expected = $_SERVER;

    EdgeEnvironment::boot();
    $after = $_SERVER;
    $_SERVER = $before;

    expect($after)->toBe($expected);
});

it('keeps the toggle in a file, off until written', function () {
    expect(EdgeSettings::enabled())->toBeFalse();

    EdgeSettings::setEnabled(true);
    expect(EdgeSettings::enabled())->toBeTrue()
        ->and(EdgeSettings::toggleFile())->toBe($this->dir . '/realip.php');

    EdgeSettings::setEnabled(false);
    expect(EdgeSettings::enabled())->toBeFalse();

    file_put_contents(EdgeSettings::toggleFile(), '<?php syntax error');
    expect(EdgeSettings::enabled())->toBeFalse();
});

it('falls back to the bundled ranges until a valid cache exists', function () {
    expect(EdgeRanges::source())->toBe('bundled')
        ->and($this->ranges)->toContain('173.245.48.0/20')
        ->and($this->ranges)->toContain('2a06:98c0::/29');

    file_put_contents(EdgeSettings::rangesFile(), '<?php return ["ipv4" => [], "ipv6" => ["2606:4700::/32"]];');
    expect(EdgeRanges::source())->toBe('bundled');

    file_put_contents(EdgeSettings::rangesFile(), '<?php broken(');
    expect(EdgeRanges::load())->toBe($this->ranges);
});

it('refreshes the ranges from GET /ips without a token and writes the cache', function () {
    $this->app->instance(Client::HANDLER, acfMockHandler([acfCfOk([
        'ipv4_cidrs' => ['10.1.0.0/16'],
        'ipv6_cidrs' => ['2001:db8::/32'],
        'etag' => 'x',
    ])], $history));

    $data = EdgeRanges::refresh();

    expect($history[0]->getUri()->getPath())->toEndWith('/ips')
        ->and($history[0]->hasHeader('Authorization'))->toBeFalse()
        ->and($data['ipv4'])->toBe(['10.1.0.0/16'])
        ->and(EdgeRanges::source())->toBe('cache')
        ->and(EdgeRanges::load())->toBe(['10.1.0.0/16', '2001:db8::/32']);
});

it('refuses a refresh with a bad, empty or implausibly wide list and keeps the old file', function (array $result) {
    EdgeSettings::write(EdgeSettings::rangesFile(), ['ipv4' => ['10.1.0.0/16'], 'ipv6' => ['2001:db8::/32']], 'test');
    $this->app->instance(Client::HANDLER, acfMockHandler([acfCfOk($result)]));

    expect(fn () => EdgeRanges::refresh())->toThrow(RuntimeException::class)
        ->and(EdgeRanges::load())->toBe(['10.1.0.0/16', '2001:db8::/32']);
})->with([
    'empty v6' => [['ipv4_cidrs' => ['10.1.0.0/16'], 'ipv6_cidrs' => []]],
    'bad entry' => [['ipv4_cidrs' => ['10.1.0.0/16', 'nope'], 'ipv6_cidrs' => ['2001:db8::/32']]],
    'too wide' => [['ipv4_cidrs' => ['0.0.0.0/0'], 'ipv6_cidrs' => ['2001:db8::/32']]],
    'swapped' => [['ipv4_cidrs' => ['2001:db8::/32'], 'ipv6_cidrs' => ['10.1.0.0/16']]],
]);

it('runs cloudflare:ips against the fake API and logs a failure', function () {
    config(['cms.settings.aCloudflare' => ['api' => ['fake_api' => true]]]);
    $command = new IpsCommand();
    $command->setLaravel($this->app);

    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput([]), $output = new Symfony\Component\Console\Output\BufferedOutput());

    expect($code)->toBe(0)
        ->and($output->fetch())->toContain('Saved 15 IPv4 and 7 IPv6')
        ->and(EdgeRanges::source())->toBe('cache')
        ->and(EdgeRanges::load())->toBe($this->ranges);

    config(['cms.settings.aCloudflare' => []]);
    $this->app->instance(Client::HANDLER, acfMockHandler([acfCfOk(['ipv4_cidrs' => [], 'ipv6_cidrs' => []])]));

    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\BufferedOutput());

    expect($code)->toBe(1)
        ->and(AcfTestCore::$events)->toHaveCount(1)
        ->and(AcfTestCore::$events[0][3])->toBe('aCloudflare');
});

it('trusts the Cloudflare ranges in the Request when the toggle is on, keeping existing proxies', function () {
    Request::setTrustedProxies(['10.0.0.1'], Request::HEADER_X_FORWARDED_FOR);
    EdgeSettings::setEnabled(true);

    (new aCloudflareServiceProvider($this->app))->register();

    $request = Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '172.70.1.2', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9']);

    expect(Request::getTrustedProxies())->toContain('10.0.0.1')
        ->and(Request::getTrustedProxies())->toContain('172.64.0.0/13')
        ->and(Request::getTrustedHeaderSet())->toBe(Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO)
        ->and($request->ip())->toBe('203.0.113.9');
});

it('leaves the Request proxies alone when the toggle is off', function () {
    Request::setTrustedProxies([], -1);

    (new aCloudflareServiceProvider($this->app))->register();

    expect(Request::getTrustedProxies())->toBe([]);
});

it('schedules cloudflare:ips, cloudflare:expire and the rule refresh once, also when the Schedule was resolved first', function () {
    $this->app->instance(Illuminate\Contracts\Cache\Factory::class, new Illuminate\Cache\CacheManager(tap(new Illuminate\Container\Container(), function ($c) {
        $c['config'] = ['cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array']];
    })));
    $this->app->singleton(Illuminate\Console\Scheduling\Schedule::class, fn () => new Illuminate\Console\Scheduling\Schedule());
    $schedule = $this->app->make(Illuminate\Console\Scheduling\Schedule::class);

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $provider->boot();

    $events = array_values(array_filter($schedule->events(), fn ($e) => $e->description === 'cloudflare:ips'));

    $expire = array_values(array_filter($schedule->events(), fn ($e) => $e->description === 'cloudflare:expire'));

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('17 4 * * *')
        ->and($expire)->toHaveCount(1)
        ->and($expire[0]->expression)->toBe('*/5 * * * *');

    $rules = array_values(array_filter($schedule->events(), fn ($e) => $e->description === 'cloudflare:rules'));

    expect($rules)->toHaveCount(1)
        ->and($rules[0]->expression)->toBe('23 * * * *')
        ->and($rules[0]->command)->toContain('cloudflare:rules')->toContain('--refresh')->not->toContain('--apply');
});

it('does not schedule the rule refresh when rules.auto_refresh is off', function () {
    config(['cms.settings.aCloudflare.rules.auto_refresh' => false]);
    $this->app->instance(Illuminate\Contracts\Cache\Factory::class, new Illuminate\Cache\CacheManager(tap(new Illuminate\Container\Container(), function ($c) {
        $c['config'] = ['cache.default' => 'array', 'cache.stores.array' => ['driver' => 'array']];
    })));
    $this->app->singleton(Illuminate\Console\Scheduling\Schedule::class, fn () => new Illuminate\Console\Scheduling\Schedule());

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $names = array_column($this->app->make(Illuminate\Console\Scheduling\Schedule::class)->events(), 'description');

    expect($names)->toContain('cloudflare:ips')->not->toContain('cloudflare:rules');
});

it('shows what the site sees, before and after the override', function () {
    $raw = WhatSiteSees::report(acfCfServer(), $this->ranges, false);
    $applied = WhatSiteSees::report(EdgeEnvironment::apply(acfCfServer(), $this->ranges), $this->ranges, true);
    $direct = WhatSiteSees::report(acfCfServer(['REMOTE_ADDR' => '198.51.100.7']), $this->ranges, true);

    expect($raw)->toMatchArray([
        'enabled' => false, 'applied' => false, 'peer' => '172.70.1.2', 'peer_is_cloudflare' => true,
        'header' => '203.0.113.9', 'visitor_scheme' => 'https', 'ip' => '172.70.1.2', 'scheme' => 'http',
        'would_be' => ['ip' => '203.0.113.9', 'scheme' => 'https'],
    ])
        ->and($applied)->toMatchArray(['applied' => true, 'peer' => '172.70.1.2', 'peer_is_cloudflare' => true, 'ip' => '203.0.113.9', 'scheme' => 'https'])
        ->and($direct)->toMatchArray(['peer_is_cloudflare' => false, 'upstream' => false, 'ip' => '198.51.100.7', 'would_be' => ['ip' => '198.51.100.7', 'scheme' => 'http']])
        ->and($raw['upstream'])->toBeFalse()
        ->and($applied['upstream'])->toBeFalse()
        // nginx real_ip already ran: the peer is the visitor the header names.
        ->and(WhatSiteSees::report(acfCfServer(['REMOTE_ADDR' => '203.0.113.9']), $this->ranges, false))
        ->toMatchArray(['peer_is_cloudflare' => false, 'upstream' => true])
        ->and(WhatSiteSees::report(acfCfServer(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '']), $this->ranges, false)['upstream'])->toBeFalse()
        ->and(WhatSiteSees::current())->toHaveKeys(['ranges_source', 'ranges_updated', 'worker_mode']);
});

it('answers GET /ips in the fake API', function () {
    $client = new Client('', new FakeCloudflare());

    expect($client->get('ips')->result['ipv4_cidrs'])->toContain('173.245.48.0/20');
});

it('finds core/custom/config/aCloudflare/ from Composer when EVO_CORE_PATH is not defined yet', function () {
    EdgeSettings::useDir(null);

    expect(defined('EVO_CORE_PATH'))->toBeFalse()
        ->and(EdgeSettings::dir())->toBe(rtrim(str_replace('\\', '/', ACLOUDFLARE_EVO_CORE), '/') . '/custom/config/aCloudflare/');
});
