<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Console\ExpireCommand;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Edge\IpActionJob;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Policy;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Edge\ThreatListener;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** IpActions on mock responses, bound in the container so the binding, job and listeners use it. */
function acfEdgeActions(array $responses, ?array &$history = null, array $zones = [ACF_EZ1], ?Policy $policy = null, ?Closure $now = null): IpActions
{
    $actions = new IpActions(
        new Client('tok-edge', acfMockHandler($responses, $history)),
        acfEdgeZones($zones),
        $policy ?? acfEdgePolicy(),
        acfEdgeTokens(),
        $now,
    );
    \Illuminate\Container\Container::getInstance()->instance(IpActions::class, $actions);

    return $actions;
}

function acfIpRows(): array
{
    return Capsule::table('acf_ip_actions')->orderBy('id')->get()->all();
}

function acfTasks(): array
{
    return Capsule::table('system_cli_tasks')->orderBy('id')->get()->map(function ($t) {
        $t->payload = json_decode($t->payload_json, true)['payload'] ?? null;

        return $t;
    })->all();
}

beforeEach(function () {
    $this->app = acfReset();
    Jobs::register(IpActionJob::NAME, IpActionJob::class);
    $this->now = strtotime('2026-12-10 12:00:00');
    $this->events = [];
    $this->app->make('events')->listen(IpActions::EVENT, function ($payload) {
        $this->events[] = $payload;
    });
});

it('places a block on every mapped zone with a local expiry and announces it', function () {
    $actions = acfEdgeActions([acfCfOk(['id' => 'r1']), acfCfOk(['id' => 'r2'])], $history, [ACF_EZ1, ACF_EZ2], null, fn () => $this->now);

    $outcome = $actions->place('203.0.113.9', 'block', 'scanner', 3600, 'aAnalytics');

    expect($outcome)->toBe(['ok' => true, 'rules' => 2])
        ->and($history)->toHaveCount(2)
        ->and(array_map(fn ($r) => (string) $r->getUri(), $history))->toEqualCanonicalizing([
            'https://api.cloudflare.com/client/v4/zones/' . ACF_EZ1 . '/firewall/access_rules/rules',
            'https://api.cloudflare.com/client/v4/zones/' . ACF_EZ2 . '/firewall/access_rules/rules',
        ])
        ->and($history[0]->getMethod())->toBe('POST')
        ->and(acfBodyOf($history[0]))->toMatchArray([
            'mode' => 'block',
            'configuration' => ['target' => 'ip', 'value' => '203.0.113.9'],
        ])
        ->and(acfBodyOf($history[0])['notes'])->toStartWith('[aCloudflare] scanner (aAnalytics, until ');

    $rows = acfIpRows();

    expect($rows)->toHaveCount(2)
        ->and(array_column(array_map(fn ($r) => (array) $r, $rows), 'zone_id'))->toEqualCanonicalizing([ACF_EZ1, ACF_EZ2])
        ->and($rows[0]->cf_rule_id)->toBe('r1')
        ->and($rows[1]->cf_rule_id)->toBe('r2')
        ->and($rows[0]->source)->toBe('aAnalytics')
        ->and($rows[0]->expires_at)->toBe(date('Y-m-d H:i:s', $this->now + 3600))
        ->and($this->events)->toBe([['ip' => '203.0.113.9', 'mode' => 'block', 'ttl' => 3600, 'note' => 'scanner', 'source' => 'aAnalytics']]);
});

it('challenges with a managed challenge and targets IPv6 as ip6', function () {
    $actions = acfEdgeActions([acfCfOk(['id' => 'r6'])], $history);

    $actions->place('2001:db8::7', 'challenge', '', 600, 'contract');

    expect(acfBodyOf($history[0]))->toMatchArray(['mode' => 'managed_challenge', 'configuration' => ['target' => 'ip6', 'value' => '2001:db8::7']])
        ->and(acfIpRows()[0]->mode)->toBe('challenge');
});

it('gives automatic rules the default expiry, capped, and lets a person place a permanent one', function () {
    config(['cms.settings.aCloudflare.security' => ['default_ttl' => 900, 'max_ttl' => 7200]]);
    $actions = acfEdgeActions([acfCfOk(['id' => 'a']), acfCfOk(['id' => 'b']), acfCfOk(['id' => 'c'])], $history, [ACF_EZ1], null, fn () => $this->now);

    $actions->place('203.0.113.1', 'block', '', null, 'aAnalytics');
    $actions->place('203.0.113.2', 'block', '', 999999, 'contract');
    $actions->place('203.0.113.3', 'block', '', null, 'manager');

    $rows = acfIpRows();

    expect($rows[0]->expires_at)->toBe(date('Y-m-d H:i:s', $this->now + 900))
        ->and($rows[1]->expires_at)->toBe(date('Y-m-d H:i:s', $this->now + 7200))
        ->and($rows[2]->expires_at)->toBeNull();
});

it('can never block a Cloudflare range, through any entry point', function (string $ip) {
    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'block']]);
    $actions = acfEdgeActions([acfCfOk(['id' => 'never'])], $history);
    $edge = new EdgeService([], $actions, acfEdgeZones());

    expect($actions->place($ip, 'block', '', 60, 'manager'))->toMatchArray(['ok' => false, 'reason' => 'cloudflare'])
        ->and($edge->blockIp($ip, 'block', 'x', 60))->toBeFalse()
        ->and(Jobs::run(IpActionJob::NAME, ['action' => 'place', 'ip' => $ip, 'mode' => 'block', 'ttl' => 60, 'source' => 'aAnalytics'])['result']['reason'])->toBe('cloudflare');

    $events = $this->app->make('events');
    (new ThreatListener())->register($events);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => $ip, 'score' => 99, 'recommended' => 'block', 'ttl' => 60]]);

    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'off']]);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => $ip, 'score' => 99, 'recommended' => 'block', 'ttl' => 60]]);

    expect($history)->toBe([])
        ->and(acfIpRows())->toBe([])
        ->and(acfTasks())->toBe([])
        ->and(Suggestions::list())->toBe([])
        ->and($this->events)->toBe([]);
})->with(['173.245.48.1', '104.16.0.1', '::ffff:172.64.0.5', '2606:4700::1', '162.158.10.10']);

it('refuses a Cloudflare CIDR range outright: only single addresses are accepted', function () {
    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'block']]);
    $actions = acfEdgeActions([acfCfOk(['id' => 'never'])], $history);
    $edge = new EdgeService([], $actions, acfEdgeZones());

    expect($edge->blockIp('173.245.48.0/20', 'block', '', 60))->toBeFalse()
        ->and($actions->place('2606:4700::/32', 'block', '', 60, 'manager'))->toMatchArray(['ok' => false, 'reason' => 'invalid'])
        ->and($history)->toBe([])
        ->and(acfIpRows())->toBe([]);
});

it('drops a queued block when the threat was cleared before the worker ran it', function () {
    acfEdgeActions([], $history);
    $now = $this->now;
    $events = $this->app->make('events');
    (new ThreatListener(function () use (&$now) {
        return $now;
    }))->register($events);
    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'block']]);

    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.9', 'recommended' => 'block']]);
    $now += 30;
    $events->dispatch(ThreatListener::CLEARED, [['ip' => '203.0.113.9']]);

    $result = Jobs::run(IpActionJob::NAME, acfTasks()[0]->payload);

    expect($result['result']['reason'])->toBe('cleared')
        ->and($history)->toBe([])
        ->and(acfIpRows())->toBe([]);
});

it('fails the queued task when Cloudflare refuses the rule', function () {
    acfEdgeActions([acfCfError(503, 0, 'Service unavailable')]);

    expect(fn () => Jobs::run(IpActionJob::NAME, ['action' => 'place', 'ip' => '203.0.113.9', 'mode' => 'block', 'ttl' => 60, 'source' => 'aAnalytics']))
        ->toThrow(RuntimeException::class, 'refused');
});

it('refuses private, own, allowlisted and crawler addresses, and everything without ranges', function () {
    config(['cms.settings.aCloudflare.security' => ['allowlist' => ['198.51.100.0/24'], 'server_ips' => '192.0.2.200']]);
    $policy = acfEdgePolicy(['SERVER_ADDR' => '192.0.2.10'], null, ['66.249.66.1']);

    expect($policy->refusal('10.0.0.5'))->toBe('private')
        ->and($policy->refusal('127.0.0.1'))->toBe('private')
        ->and($policy->refusal('192.0.2.10'))->toBe('server')
        ->and($policy->refusal('192.0.2.200'))->toBe('server')
        ->and($policy->refusal('198.51.100.77'))->toBe('allowlist')
        ->and($policy->refusal('66.249.66.1'))->toBe('good_bot')
        ->and($policy->refusal('66.249.66.1', false))->toBeNull()
        ->and($policy->refusal('not an ip'))->toBe('invalid')
        ->and($policy->refusal('203.0.113.0/24'))->toBe('invalid')
        ->and($policy->refusal('203.0.113.9'))->toBeNull()
        ->and(acfEdgePolicy([], [])->refusal('203.0.113.9'))->toBe('no_ranges');

    config(['cms.settings.aCloudflare.security' => ['verify_bots' => false]]);

    expect($policy->refusal('66.249.66.1'))->toBeNull();
});

it('does not trust a crawler name that does not resolve back to the address', function () {
    $policy = new Policy([], EdgeRanges::load(), fn () => 'crawl-1.googlebot.com', fn () => ['66.249.66.2']);
    $fake = new Policy([], EdgeRanges::load(), fn () => 'googlebot.com.evil.example', fn () => ['66.249.66.1']);

    expect($policy->verifiedCrawler('66.249.66.1'))->toBeFalse()
        ->and($fake->verifiedCrawler('66.249.66.1'))->toBeFalse();
});

it('rejects an unknown mode and drops the row when Cloudflare refuses, never adopting its rule', function () {
    $actions = acfEdgeActions([acfCfError(400, 10009, 'firewallaccessrules.api.duplicate_of_existing')], $history);

    expect($actions->place('203.0.113.9', 'whitelist', '', 60, 'manager'))->toMatchArray(['ok' => false, 'reason' => 'mode'])
        ->and($actions->place('203.0.113.9', 'block', '', 60, 'manager'))->toMatchArray(['ok' => false, 'reason' => 'api'])
        ->and($history)->toHaveCount(1)
        ->and(acfIpRows())->toBe([])
        ->and($this->events)->toBe([]);
});

it('refuses without a token or a zone', function () {
    $actions = new IpActions(new Client('t', acfMockHandler([])), acfEdgeZones([]), acfEdgePolicy(), acfEdgeTokens());
    $noToken = new IpActions(new Client('t', acfMockHandler([])), acfEdgeZones(), acfEdgePolicy(), acfEdgeTokens(null));

    expect($actions->place('203.0.113.9', 'block', '', 60, 'manager')['reason'])->toBe('unconfigured')
        ->and($noToken->place('203.0.113.9', 'block', '', 60, 'manager')['reason'])->toBe('unconfigured');
});

it('updates its own rule on a repeat, and an automatic request never touches a person\'s rule', function () {
    $actions = acfEdgeActions([acfCfOk(['id' => 'r1']), acfCfOk(['id' => 'r1']), acfCfOk(['id' => 'm1'])], $history, [ACF_EZ1], null, fn () => $this->now);

    $actions->place('203.0.113.9', 'challenge', 'first', 600, 'aAnalytics');
    $actions->place('203.0.113.9', 'block', 'second', 1200, 'aAnalytics');

    expect($history[1]->getMethod())->toBe('PATCH')
        ->and((string) $history[1]->getUri())->toEndWith('/firewall/access_rules/rules/r1')
        ->and(acfBodyOf($history[1])['mode'])->toBe('block')
        ->and(acfIpRows())->toHaveCount(1)
        ->and(acfIpRows()[0]->mode)->toBe('block')
        ->and(acfIpRows()[0]->expires_at)->toBe(date('Y-m-d H:i:s', $this->now + 1200));

    $actions->place('203.0.113.50', 'block', 'by hand', null, 'manager');
    $actions->place('203.0.113.50', 'challenge', 'auto', 60, 'aAnalytics');

    expect($history)->toHaveCount(3)
        ->and(acfIpRows()[1]->source)->toBe('manager')
        ->and(acfIpRows()[1]->mode)->toBe('block');
});

it('lifts only the rules it was asked to, treating a rule deleted by hand as lifted', function () {
    $actions = acfEdgeActions([
        acfCfOk(['id' => 'auto']), acfCfOk(['id' => 'hand']),
        acfCfError(404, 10001, 'firewallaccessrules.api.not_found'),
    ], $history, [ACF_EZ1], null, fn () => $this->now);

    $actions->place('203.0.113.9', 'block', '', 60, 'aAnalytics');
    Capsule::table('acf_ip_actions')->insert(['ip' => '203.0.113.9', 'zone_id' => ACF_EZ2, 'mode' => 'block', 'source' => 'manager', 'cf_rule_id' => 'hand']);
    $this->events = [];

    expect($actions->lift('203.0.113.9', IpActions::AUTOMATIC))->toBeTrue()
        ->and($history[1]->getMethod())->toBe('DELETE')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/firewall/access_rules/rules/auto')
        ->and(acfIpRows()[0]->lifted_at)->not->toBeNull()
        ->and(acfIpRows()[1]->lifted_at)->toBeNull()
        ->and($this->events)->toBe([['ip' => '203.0.113.9', 'mode' => 'unblock', 'ttl' => null, 'note' => '', 'source' => 'unblock']]);
});

it('expires due rules from cloudflare:expire, keeping a transient failure for the next run', function () {
    $now = $this->now;
    $actions = acfEdgeActions([
        acfCfOk(['id' => 'due']), acfCfOk(['id' => 'later']), acfCfOk(['id' => 'flaky']),
        acfCfOk(['id' => 'due']), acfCfError(503, 0, 'Service unavailable'),
    ], $history, [ACF_EZ1], null, function () use (&$now) {
        return $now;
    });

    $actions->place('203.0.113.1', 'block', '', 60, 'aAnalytics');
    $actions->place('203.0.113.2', 'block', '', 7200, 'aAnalytics');
    $actions->place('203.0.113.3', 'block', '', 60, 'aAnalytics');
    $this->events = [];
    $now += 120;

    $command = new ExpireCommand();
    $command->setLaravel($this->app);
    $code = $command->run(new ArrayInput([]), $output = new BufferedOutput());

    $rows = acfIpRows();

    expect($code)->toBe(1)
        ->and($output->fetch())->toContain('1 lifted, 1 left')
        ->and($rows[0]->lifted_at)->not->toBeNull()
        ->and($rows[1]->lifted_at)->toBeNull()
        ->and($rows[2]->lifted_at)->toBeNull()
        ->and($this->events)->toBe([['ip' => '203.0.113.1', 'mode' => 'unblock', 'ttl' => null, 'note' => '', 'source' => 'expire']]);
});

it('only suggests when auto-respond is off, and never for observe', function () {
    $actions = acfEdgeActions([], $history);
    $events = $this->app->make('events');
    (new ThreatListener(fn () => $this->now))->register($events);

    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.9', 'subnet' => '203.0.113.0/24', 'score' => 87, 'kinds' => ['scanner', 'login_bruteforce'], 'recommended' => 'block', 'ttl' => 3600]]);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.10', 'score' => 40, 'recommended' => 'observe']]);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.9', 'score' => 90, 'kinds' => ['scanner'], 'recommended' => 'block']]);

    $list = Suggestions::list();

    expect($history)->toBe([])
        ->and(acfTasks())->toBe([])
        ->and($list)->toHaveCount(1)
        ->and($list[0])->toMatchArray(['ip' => '203.0.113.9', 'mode' => 'block', 'score' => 90, 'count' => 2, 'actor' => null]);

    $events->dispatch(ThreatListener::CLEARED, [['ip' => '203.0.113.9']]);

    expect(Suggestions::list())->toBe([])
        ->and(acfTasks())->toBe([]);
});

it('queues the action under auto-respond, capped at challenge, and the job places it', function () {
    $actions = acfEdgeActions([acfCfOk(['id' => 'q1'])], $history);
    $events = $this->app->make('events');
    (new ThreatListener())->register($events);
    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'challenge']]);

    // Sent bare, so Laravel spreads it; the listener copes.
    $events->dispatch(ThreatListener::DETECTED, ['ip' => '203.0.113.9', 'score' => 95, 'kinds' => ['scanner'], 'recommended' => 'block', 'ttl' => 600]);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.9', 'score' => 95, 'kinds' => ['scanner'], 'recommended' => 'block', 'ttl' => 600]]);

    $tasks = acfTasks();

    expect($history)->toBe([])
        ->and($tasks)->toHaveCount(1)
        ->and($tasks[0]->target)->toBe('acloudflare:ip:place:203.0.113.9')
        ->and($tasks[0]->payload)->toMatchArray(['action' => 'place', 'ip' => '203.0.113.9', 'mode' => 'challenge', 'ttl' => 600, 'source' => 'aAnalytics']);

    $result = Jobs::run(IpActionJob::NAME, $tasks[0]->payload);

    expect($result['result'])->toBe(['ok' => true, 'rules' => 1])
        ->and(acfBodyOf($history[0])['mode'])->toBe('managed_challenge')
        ->and(acfIpRows()[0]->note)->toBe('aAnalytics: scanner (score 95)');
});

it('lifts its aAnalytics rule on ThreatCleared through the queue, leaving a person\'s rule', function () {
    $actions = acfEdgeActions([acfCfOk(['id' => 'q1']), acfCfOk(['id' => 'q1'])], $history);
    $events = $this->app->make('events');
    (new ThreatListener())->register($events);

    $actions->place('203.0.113.9', 'block', '', 60, 'aAnalytics');
    Capsule::table('acf_ip_actions')->insert(['ip' => '203.0.113.9', 'zone_id' => ACF_EZ1, 'mode' => 'block', 'source' => 'manager', 'cf_rule_id' => 'hand']);
    $events->dispatch(ThreatListener::CLEARED, [['ip' => '203.0.113.9']]);
    $events->dispatch(ThreatListener::CLEARED, [['ip' => '203.0.113.77']]);

    $tasks = acfTasks();

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]->payload)->toMatchArray(['action' => 'lift', 'ip' => '203.0.113.9', 'sources' => ['aAnalytics']]);

    Jobs::run(IpActionJob::NAME, $tasks[0]->payload);

    expect($history[1]->getMethod())->toBe('DELETE')
        ->and(acfIpRows()[0]->lifted_at)->not->toBeNull()
        ->and(acfIpRows()[1]->lifted_at)->toBeNull();
});

it('keeps a broken threat payload from reaching the site', function () {
    acfEdgeActions([]);
    $events = $this->app->make('events');
    (new ThreatListener())->register($events);

    $events->dispatch(ThreatListener::DETECTED, ['nonsense']);
    $events->dispatch(ThreatListener::DETECTED, [['ip' => '203.0.113.9', 'recommended' => 'nuke']]);
    $events->dispatch(ThreatListener::CLEARED, [42]);

    expect(Suggestions::list())->toBe([])->and(acfTasks())->toBe([]);
});

it('answers the edge API from the fake Cloudflare too', function () {
    config(['cms.settings.aCloudflare' => ['api' => ['fake_api' => true]]]);
    $fake = new \Elcreator\aCloudflare\Api\FakeCloudflare();
    $client = new Client('tok', $fake);
    $actions = new IpActions($client, acfEdgeZones([\Elcreator\aCloudflare\Api\FakeCloudflare::ZONE_ID]), acfEdgePolicy(), acfEdgeTokens());

    expect($actions->place('203.0.113.9', 'block', 'demo', 60, 'manager')['ok'])->toBeTrue()
        ->and($fake->accessRules)->toHaveCount(1)
        ->and($actions->lift('203.0.113.9'))->toBeTrue()
        ->and($fake->accessRules)->toBe([]);
});
