<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\ExpireCommand;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Manager\Ui;
use Elcreator\aCloudflare\Mcp\Operations;
use Elcreator\aCloudflare\Rules\Adapters;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Security\Panic;
use Elcreator\aCloudflare\Security\Toggles;
use Elcreator\aCloudflare\Security\WafTemplates;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

const ACF_SEC_HOSTS = '{"example.com" "shop.example.org" "www.example.com" "www.shop.example.org"}';

/** A person's WAF rule: must never appear in a request. */
const ACF_SEC_HUMAN = ['id' => 'human-waf', 'ref' => 'human-waf', 'description' => 'my block', 'expression' => '(ip.src eq 198.51.100.7)', 'action' => 'block', 'enabled' => true];

/** WafTemplates on a mock (or the fake API) with no package installed, bound in the container. */
function acfSecWaf(array $responses, ?array &$history = null, ?callable $handler = null): WafTemplates
{
    $waf = new WafTemplates(
        new Client('tok-sec', $handler ?? acfMockHandler($responses, $history)),
        acfEdgeZones([ACF_EZ1]),
        new BypassRegistry(new Adapters(static fn () => false), static fn () => []),
        acfEdgeTokens(),
    );
    Container::getInstance()->instance(WafTemplates::class, $waf);

    return $waf;
}

function acfSecPanic(array $responses, ?array &$history, Closure $now): Panic
{
    $panic = new Panic(new Client('tok-sec', acfMockHandler($responses, $history)), acfEdgeZones([ACF_EZ1]), acfEdgeTokens(), $now);
    Container::getInstance()->instance(Panic::class, $panic);

    return $panic;
}

function acfSecRuleset(string $phase, array $rules, string $id = 'rs-waf'): array
{
    return ['id' => $id, 'phase' => $phase, 'kind' => 'zone', 'rules' => $rules];
}

function acfSecPost(string $path, array $data = []): Request
{
    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => 'csrf-sec']);
}

function acfSecJson(JsonResponse $response): array
{
    return json_decode((string) $response->getContent(), true);
}

function acfSecError(callable $call): ?ActionException
{
    try {
        $call();
    } catch (ActionException $e) {
        return $e;
    }

    return null;
}

function acfSecSettings(array $input): void
{
    [$settings, $errors] = WafTemplates::validate($input);
    expect($errors)->toBe([]);
    State::put(WafTemplates::SETTINGS, $settings);
}

beforeEach(function () {
    $this->app = acfReset();
    $_SESSION = ['_token' => 'csrf-sec'];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $this->now = strtotime('2026-12-10 12:00:00');
    $this->server = $_SERVER;
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => [
        'source' => 'aFina',
        'paths' => ['/afina/webhooks/*', '/_cb/apple', '/manager/hook*', '/manag*', '/manager', '/management-api/*'],
        'cookies' => ['let_me_in'],
    ]);
});

afterEach(function () {
    $_SESSION = [];
    $_SERVER = $this->server;
});

// ---------------------------------------------------------------- templates: preview

it('always previews the skip rule for third-party paths, and nothing else until a template is chosen', function () {
    $plan = acfSecWaf([], $history)->preview()[0];

    expect(array_column($plan['phases'][WafTemplates::PHASE_CUSTOM], 'ref'))->toBe([WafTemplates::REF_SKIP])
        ->and($plan['phases'][WafTemplates::PHASE_RATELIMIT])->toBe([])
        ->and($history)->toBe([]);

    $this->app->make('events')->forget(BypassRegistry::EVENT);

    expect(acfSecWaf([])->preview()[0]['phases'])->toBe([WafTemplates::PHASE_CUSTOM => [], WafTemplates::PHASE_RATELIMIT => []]);
});

it('builds the skip, allowlist, probe and login rules locally, skipping only third-party paths', function () {
    acfSecSettings(['allowlist' => '1', 'ips' => "203.0.113.5\n2001:db8::/32", 'countries' => 'de, cz', 'probes' => '1', 'login_rate' => '1']);
    BypassRegistry::saveUser(['paths' => ['/account/*'], 'cookies' => [], 'query_params' => []]);

    $plan = acfSecWaf([], $history)->preview()[0];
    [$skip, $allow, $probes] = $plan['phases'][WafTemplates::PHASE_CUSTOM];
    $login = $plan['phases'][WafTemplates::PHASE_RATELIMIT][0];

    expect($history)->toBe([])
        ->and($plan['skip_paths'])->toBe(['/_cb/apple', '/_cb/apple/', '/afina/webhooks/*', '/management-api/*'])
        ->and($skip['ref'])->toBe(WafTemplates::REF_SKIP)
        ->and($skip['action'])->toBe('skip')
        ->and($skip['action_parameters'])->toBe(WafTemplates::SKIP_PARAMETERS)
        ->and($skip['expression'])->toBe('(http.host in ' . ACF_SEC_HOSTS . ' and (http.request.uri.path in {"/_cb/apple" "/_cb/apple/"} or starts_with(http.request.uri.path, "/afina/webhooks/") or starts_with(http.request.uri.path, "/management-api/")))')
        ->and($skip['expression'])->not->toContain('"/manager')
        ->and($skip['expression'])->not->toContain('"/manag"')
        ->and($skip['expression'])->not->toContain('/account')
        ->and($skip['expression'])->not->toContain('let_me_in')
        ->and($allow['ref'])->toBe(WafTemplates::REF_ALLOW)
        ->and($allow['action'])->toBe('block')
        ->and($allow['expression'])->toBe('(http.host in ' . ACF_SEC_HOSTS . ' and (http.request.uri.path eq "/manager" or starts_with(http.request.uri.path, "/manager/")) and not (ip.src in {203.0.113.5 2001:db8::/32} or ip.src.country in {"DE" "CZ"}))')
        ->and($probes['expression'])->toBe('(http.host in ' . ACF_SEC_HOSTS . ' and (http.request.uri.path in {"/wp-login.php" "/xmlrpc.php"} or starts_with(http.request.uri.path, "/.env") or starts_with(http.request.uri.path, "/.git")))')
        ->and($login['ref'])->toBe(WafTemplates::REF_LOGIN)
        ->and($login['expression'])->toBe('(http.request.method eq "POST" and http.request.uri.path eq "/manager/")')
        ->and($login['ratelimit'])->toBe(['characteristics' => ['cf.colo.id', 'ip.src'], 'period' => 10, 'requests_per_period' => 5, 'mitigation_timeout' => 10]);

    foreach ([$skip, $allow, $probes, $login] as $rule) {
        expect($rule['description'])->toStartWith('[aCloudflare] ');
    }
});

it('refuses addresses, countries and an empty allowlist that would break the expression', function () {
    [, $ip] = WafTemplates::validate(['allowlist' => '1', 'ips' => '1.2.3.4} or true {', 'countries' => '']);
    [, $country] = WafTemplates::validate(['allowlist' => '1', 'ips' => '', 'countries' => 'DEU']);
    [, $empty] = WafTemplates::validate(['allowlist' => '1', 'ips' => '', 'countries' => '']);
    [$off, $none] = WafTemplates::validate(['allowlist' => '0', 'probes' => '1']);

    expect($ip)->toHaveKey('ips')
        ->and($country)->toHaveKey('countries')
        ->and($empty)->toHaveKey('allowlist')
        ->and($none)->toBe([])
        ->and($off['probes']['enabled'])->toBeTrue()
        ->and($off['allowlist']['enabled'])->toBeFalse();
});

// ---------------------------------------------------------------- templates: apply

it('creates both entrypoints in one PUT each, exactly as previewed, in order', function () {
    acfSecSettings(['allowlist' => '1', 'ips' => '203.0.113.5', 'probes' => '1', 'login_rate' => '1']);
    $waf = acfSecWaf([
        acfCfError(404, 10003, 'no entrypoint'),
        acfCfOk(acfSecRuleset(WafTemplates::PHASE_CUSTOM, [])),
        acfCfError(404, 10003, 'no entrypoint'),
        acfCfOk(acfSecRuleset(WafTemplates::PHASE_RATELIMIT, [], 'rs-rl')),
    ], $history);
    $plan = $waf->preview()[0];

    $results = $waf->apply();

    expect($results[0]['status'])->toBe('changed')
        ->and($history[1]->getMethod())->toBe('PUT')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/phases/http_request_firewall_custom/entrypoint')
        ->and(acfBodyOf($history[1]))->toBe(['rules' => $plan['phases'][WafTemplates::PHASE_CUSTOM]])
        ->and(array_column(acfBodyOf($history[1])['rules'], 'ref'))->toBe([WafTemplates::REF_SKIP, WafTemplates::REF_ALLOW, WafTemplates::REF_PROBES])
        ->and((string) $history[3]->getUri())->toEndWith('/rulesets/phases/http_ratelimit/entrypoint')
        ->and(acfBodyOf($history[3]))->toBe(['rules' => $plan['phases'][WafTemplates::PHASE_RATELIMIT]])
        ->and(WafTemplates::state()[ACF_EZ1]['hash'])->toBe($plan['hash']);
});

it('adds its rules ahead of a person\'s rules, skip first, and never sends theirs', function () {
    acfSecSettings(['allowlist' => '1', 'countries' => 'DE', 'probes' => '1', 'login_rate' => '1']);
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $fake->phaseRulesets[WafTemplates::PHASE_CUSTOM][ACF_EZ1] = acfSecRuleset(WafTemplates::PHASE_CUSTOM, [ACF_SEC_HUMAN]);
    $fake->phaseRulesets[WafTemplates::PHASE_RATELIMIT][ACF_EZ1] = acfSecRuleset(WafTemplates::PHASE_RATELIMIT, [['id' => 'human-rl', 'ref' => 'human-rl', 'expression' => '(true)', 'action' => 'block']], 'rs-rl');
    $waf = acfSecWaf([], $history, $fake);
    $plan = $waf->preview()[0];

    $results = $waf->apply();
    $custom = $fake->phaseRulesets[WafTemplates::PHASE_CUSTOM][ACF_EZ1]['rules'];
    $posts = array_values(array_filter($fake->requests, static fn ($r) => $r['method'] === 'POST'));

    expect($results[0]['status'])->toBe('changed')
        ->and(array_column($custom, 'ref'))->toBe([WafTemplates::REF_SKIP, WafTemplates::REF_ALLOW, WafTemplates::REF_PROBES, 'human-waf'])
        ->and($posts[0]['body']['position'])->toBe(['before' => ''])
        ->and($posts[1]['body']['position'])->toBe(['after' => $custom[0]['id']])
        ->and($posts[2]['body']['position'])->toBe(['after' => $custom[1]['id']])
        ->and(array_column($fake->phaseRulesets[WafTemplates::PHASE_RATELIMIT][ACF_EZ1]['rules'], 'ref'))->toBe([WafTemplates::REF_LOGIN, 'human-rl'])
        ->and(WafTemplates::state()[ACF_EZ1]['foreign_ratelimit'])->toBe(1);

    foreach ($fake->requests as $request) {
        expect($request['path'])->not->toContain('human')
            ->and((string) json_encode($request['body']))->not->toContain('human');
    }

    // Nothing changed: a second apply only reads.
    $fake->requests = [];
    expect($waf->apply()[0]['status'])->toBe('unchanged')
        ->and(array_column($fake->requests, 'method'))->toBe(['GET', 'GET'])
        ->and(WafTemplates::state()[ACF_EZ1]['hash'])->toBe($plan['hash']);

    // Remove deletes only the package's rules.
    $waf->remove();

    expect(array_column($fake->phaseRulesets[WafTemplates::PHASE_CUSTOM][ACF_EZ1]['rules'], 'ref'))->toBe(['human-waf'])
        ->and(array_column($fake->phaseRulesets[WafTemplates::PHASE_RATELIMIT][ACF_EZ1]['rules'], 'ref'))->toBe(['human-rl']);
});

it('reports a refused phase as failed and leaves the hash unknown', function () {
    acfSecSettings(['probes' => '1']);
    $waf = acfSecWaf([
        acfCfError(403, 10000, 'Authentication error'),
        acfCfError(404, 10003, 'no entrypoint'),
    ], $history);

    $results = $waf->apply();

    expect($results[0]['status'])->toBe('failed')
        ->and($results[0]['error'])->toContain('Authentication error')
        ->and(WafTemplates::state()[ACF_EZ1]['hash'])->toBeNull();
});

it('refuses an allowlist that would lock out the person saving it, unless confirmed', function () {
    acfSecWaf([]);
    $_SERVER['REMOTE_ADDR'] = '198.51.100.20';

    $locked = acfSecJson((new ApiController())->saveWaf(acfSecPost('security/waf', ['allowlist' => '1', 'ips' => '203.0.113.5'])));

    expect($locked['ok'])->toBeFalse()
        ->and($locked['errors'])->toHaveKey('confirm_lockout')
        ->and(WafTemplates::settings()['allowlist']['enabled'])->toBeFalse();

    $covered = acfSecJson((new ApiController())->saveWaf(acfSecPost('security/waf', ['allowlist' => '1', 'ips' => "203.0.113.5\n198.51.100.0/24"])));
    $confirmed = acfSecJson((new ApiController())->saveWaf(acfSecPost('security/waf', ['allowlist' => '1', 'ips' => '203.0.113.5', 'confirm_lockout' => '1'])));

    expect($covered['ok'])->toBeTrue()
        ->and($confirmed['ok'])->toBeTrue()
        ->and(WafTemplates::settings()['allowlist']['ips'])->toBe(['203.0.113.5'])
        ->and(WafTemplates::coversVisitor(WafTemplates::settings(), ['REMOTE_ADDR' => '203.0.113.5']))->toBeTrue()
        ->and(WafTemplates::coversVisitor(WafTemplates::settings(), []))->toBeNull();
});

it('judges the visitor behind a Cloudflare peer by CF-Connecting-IP, and never believes that header from elsewhere', function () {
    $settings = ['allowlist' => ['enabled' => true, 'ips' => ['203.0.113.5'], 'countries' => []]];
    $ranges = ['173.245.48.0/20'];

    expect(WafTemplates::coversVisitor($settings, ['REMOTE_ADDR' => '173.245.48.10', 'HTTP_CF_CONNECTING_IP' => '203.0.113.5'], $ranges))->toBeTrue()
        ->and(WafTemplates::coversVisitor($settings, ['REMOTE_ADDR' => '173.245.48.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.1'], $ranges))->toBeFalse()
        ->and(WafTemplates::coversVisitor($settings, ['REMOTE_ADDR' => '173.245.48.10'], $ranges))->toBeNull()
        ->and(WafTemplates::coversVisitor($settings, ['REMOTE_ADDR' => '198.51.100.1', 'HTTP_CF_CONNECTING_IP' => '203.0.113.5'], $ranges))->toBeFalse()
        ->and(WafTemplates::coversVisitor(['allowlist' => ['enabled' => true, 'ips' => [], 'countries' => ['DE']]], ['REMOTE_ADDR' => '198.51.100.1', 'HTTP_CF_IPCOUNTRY' => 'DE'], $ranges))->toBeTrue();
});

// ---------------------------------------------------------------- panic

it('raises the level, keeps the old one and puts it back by itself when the time is up', function () {
    $panic = acfSecPanic([
        acfCfOk(['id' => 'security_level', 'value' => 'medium']),
        acfCfOk(['id' => 'security_level', 'value' => 'under_attack']),
        acfCfOk(['id' => 'security_level', 'value' => 'under_attack']),
        acfCfOk(['id' => 'security_level', 'value' => 'medium']),
    ], $history, fn () => $this->now);
    $start = $this->now;

    $engaged = $panic->engage('under_attack', 2);

    expect($engaged[0]['status'])->toBe('engaged')
        ->and($engaged[0]['previous'])->toBe('medium')
        ->and($history[1]->getMethod())->toBe('PATCH')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/settings/security_level')
        ->and(acfBodyOf($history[1]))->toBe(['value' => 'under_attack'])
        ->and(Panic::state()[ACF_EZ1]['until'])->toBe($start + 7200);

    // One second before the end: nothing is sent.
    $this->now = $start + 7199;
    expect($panic->revertDue())->toBe(['released' => 0, 'failed' => 0])
        ->and(count($history))->toBe(2);

    $this->now = $start + 7200;
    expect($panic->revertDue())->toBe(['released' => 1, 'failed' => 0])
        ->and($history[2]->getMethod())->toBe('GET')
        ->and($history[3]->getMethod())->toBe('PATCH')
        ->and(acfBodyOf($history[3]))->toBe(['value' => 'medium'])
        ->and(Panic::state())->toBe([]);
});

it('reverts through cloudflare:expire after the clock moves past the end', function () {
    acfSecPanic([
        acfCfOk(['value' => 'low']),
        acfCfOk(['value' => 'high']),
        acfCfOk(['value' => 'high']),
        acfCfOk(['value' => 'low']),
    ], $history, fn () => $this->now);
    Panic::make()->engage('high', 1);
    $run = function () {
        $command = new ExpireCommand();
        $command->setLaravel($this->app);
        $code = $command->run(new ArrayInput([]), $output = new BufferedOutput());

        return [$code, $output->fetch()];
    };

    $this->now += 3599;
    [$early] = $run();

    expect($early)->toBe(0)->and(count($history))->toBe(2);

    $this->now += 1;
    [$code, $output] = $run();

    expect($code)->toBe(0)
        ->and($output)->toContain('1 put back')
        ->and(acfBodyOf($history[3]))->toBe(['value' => 'low'])
        ->and(Panic::state())->toBe([]);
});

it('keeps the first previous level on a second press and only extends the time', function () {
    $panic = acfSecPanic([
        acfCfOk(['value' => 'medium']),
        acfCfOk(['value' => 'high']),
        acfCfOk(['value' => 'under_attack']),
    ], $history, fn () => $this->now);

    $panic->engage('high', 1);
    $this->now += 600;
    $second = $panic->engage('under_attack', 3);

    expect($second[0]['status'])->toBe('extended')
        ->and(count($history))->toBe(3)
        ->and(Panic::state()[ACF_EZ1])->toMatchArray(['previous' => 'medium', 'level' => 'under_attack', 'until' => $this->now + 3 * 3600]);
});

it('leaves a level a person changed meanwhile, and keeps a failed revert for the next run', function () {
    $panic = acfSecPanic([
        acfCfOk(['value' => 'medium']),
        acfCfOk(['value' => 'under_attack']),
        acfCfError(503, 0, 'Service unavailable'),
        acfCfOk(['value' => 'essentially_off']),
    ], $history, fn () => $this->now);
    $panic->engage('under_attack', 1);
    $this->now += 3600;

    expect($panic->revertDue())->toBe(['released' => 0, 'failed' => 1])
        ->and(Panic::state())->toHaveKey(ACF_EZ1);

    expect($panic->revertDue())->toBe(['released' => 1, 'failed' => 0])
        ->and(count($history))->toBe(4)
        ->and($history[3]->getMethod())->toBe('GET')
        ->and(Panic::state())->toBe([]);
});

it('runs the panic from the manager and eMCP with acloudflare_manage only, and validates the input', function () {
    acfSecPanic([
        acfCfOk(['value' => 'medium']),
        acfCfOk(['value' => 'under_attack']),
        acfCfOk(['value' => 'under_attack']),
        acfCfOk(['value' => 'medium']),
    ], $history, fn () => $this->now);
    $actions = new Actions(acfEdgeTokens(), acfEdgeZones([ACF_EZ1]));

    AcfTestCore::$permissions = ['acloudflare'];
    $forbidden = acfSecError(fn () => Operations::underAttack([], $actions));
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $level = acfSecError(fn () => $actions->underAttack('off'));
    $hours = acfSecError(fn () => $actions->underAttack('under_attack', 500));

    expect($forbidden?->error)->toBe('forbidden')
        ->and($level?->errors)->toHaveKey('level')
        ->and($hours?->errors)->toHaveKey('hours')
        ->and($history)->toBe([]);

    $on = Operations::underAttack(['hours' => 2], $actions);
    $status = Operations::status([], $actions);
    $unclear = acfSecError(fn () => Operations::underAttack(['enabled' => 'maybe'], $actions));
    $off = Operations::underAttack(['enabled' => false], $actions);
    $none = acfSecError(fn () => Operations::underAttack(['enabled' => false], $actions));

    expect($on['failed'])->toBe(0)
        ->and($on['zones'][0]['status'])->toBe('engaged')
        ->and($status['under_attack'][0])->toMatchArray(['zone' => ACF_EZ1, 'level' => 'under_attack'])
        ->and($unclear?->errors)->toHaveKey('enabled')
        ->and($off['zones'][0]['status'])->toBe('released')
        ->and($none?->error)->toBe('nothing');
});

it('marks cloudflare.under_attack as destructive and offers it only with that eMCP marker', function () {
    $root = dirname(__DIR__, 2) . '/src/Mcp';
    $tool = (string) file_get_contents($root . '/Tools/UnderAttackTool.php');
    $provider = (string) file_get_contents($root . '/ToolProvider.php');

    expect($tool)->toContain("#[Name('cloudflare.under_attack')]")
        ->and($tool)->toMatch('/class UnderAttackTool extends CloudflareTool implements DestructiveSite/')
        ->and($tool)->toContain('use EvolutionCMS\eMCP\Contracts\DestructiveSite;')
        ->and($provider)->toContain("'EvolutionCMS\\eMCP\\Contracts\\DestructiveSite'")
        ->and($provider)->toContain('if (interface_exists(self::DESTRUCTIVE))');
});

// ---------------------------------------------------------------- toggles

it('reads the switches with GETs only and stores a snapshot with the security level', function () {
    $toggles = new Toggles(new Client('tok-sec', acfMockHandler([
        acfCfOk(['id' => 'hotlink_protection', 'value' => 'off']),
        acfCfOk(['id' => 'email_obfuscation', 'value' => 'on']),
        acfCfOk(['id' => 'security_level', 'value' => 'medium']),
        acfCfOk(['fight_mode' => false, 'ai_bots_protection' => 'block', 'enable_js' => true, 'using_latest_model' => true]),
    ], $history)), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());

    $toggles->read();
    $report = Toggles::report()[0];
    $items = array_column($report['items'], 'on', 'key');

    expect(array_unique(array_map(static fn ($r) => $r->getMethod(), $history)))->toBe(['GET'])
        ->and($report['security_level'])->toBe('medium')
        ->and($items)->toBe(['bot_fight_mode' => false, 'ai_bots' => true, 'hotlink_protection' => false, 'email_obfuscation' => true])
        ->and($report['items'][0]['warn'])->toContain('aMount mesh')
        ->and($report['items'][2]['warn'])->toContain('Pinterest');
});

it('turns a switch on, keeping the other bot fields, and goes read-only on an auth refusal', function () {
    $toggles = new Toggles(new Client('tok-sec', acfMockHandler([
        acfCfOk(['fight_mode' => false, 'ai_bots_protection' => 'block', 'enable_js' => true]),
        acfCfOk(['fight_mode' => true, 'ai_bots_protection' => 'block', 'enable_js' => true]),
        acfCfOk(['id' => 'hotlink_protection', 'value' => 'on']),
        acfCfError(403, 10000, 'Authentication error'),
    ], $history)), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());
    $this->app->instance(Toggles::class, $toggles);
    $actions = new Actions(acfEdgeTokens(), acfEdgeZones([ACF_EZ1]));

    $bots = $actions->setToggle(ACF_EZ1, 'bot_fight_mode', '1');
    $hotlink = $actions->setToggle(ACF_EZ1, 'hotlink_protection', '1');
    $refused = $actions->setToggle(ACF_EZ1, 'email_obfuscation', '0');
    $bad = acfSecError(fn () => $actions->setToggle(ACF_EZ1, 'ssl', '1'));

    expect($bots)->toMatchArray(['status' => 'set', 'on' => true])
        ->and($history[1]->getMethod())->toBe('PUT')
        ->and(acfBodyOf($history[1]))->toBe(['fight_mode' => true, 'ai_bots_protection' => 'block', 'enable_js' => true])
        ->and($hotlink['status'])->toBe('set')
        ->and(acfBodyOf($history[2]))->toBe(['value' => 'on'])
        ->and($refused['status'])->toBe('read_only')
        ->and(Toggles::state()[ACF_EZ1]['items']['email_obfuscation']['read_only'])->toBeTrue()
        ->and($bad?->errors)->toHaveKey('key');
});

it('reads a switch the token may not see as read-only, so the page asks for the permission', function () {
    $toggles = new Toggles(new Client('tok-sec', new \Elcreator\aCloudflare\Api\FakeCloudflare(['zone_read', 'zone_settings'], [ACF_EZ1 => 'example.com'])), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());

    $toggles->read();
    $items = Toggles::state()[ACF_EZ1]['items'];

    expect($items['bot_fight_mode'])->toBe(['on' => null, 'read_only' => true])
        ->and($items['ai_bots'])->toBe(['on' => null, 'read_only' => true])
        ->and($items['hotlink_protection']['read_only'])->toBeFalse()
        // The missing permission is the row's link, not a raw "10000 Authentication error".
        ->and(Toggles::state()[ACF_EZ1]['error'])->toBeNull();
});

it('shows a refusal stored by an older read as read-only rows, and keeps other errors', function () {
    State::put(Toggles::STATE, ['zones' => [
        ACF_EZ1 => ['checked_at' => '2026-12-01T00:00:00+00:00', 'error' => '10000 Authentication error', 'security_level' => 'medium',
            'items' => ['bot_fight_mode' => ['on' => null, 'read_only' => false], 'hotlink_protection' => ['on' => true, 'read_only' => false]]],
        ACF_EZ2 => ['checked_at' => '2026-12-01T00:00:00+00:00', 'error' => '1000 Invalid API Token', 'items' => []],
    ]]);

    $report = collect(Toggles::report())->keyBy('zone');
    $legacy = collect($report[ACF_EZ1]['items'])->keyBy('key');

    expect($report[ACF_EZ1]['error'])->toBeNull()
        ->and($legacy['bot_fight_mode']['read_only'])->toBeTrue()
        ->and($legacy['hotlink_protection']['read_only'])->toBeFalse()
        ->and($report[ACF_EZ2]['error'])->toBe('1000 Invalid API Token');
});

it('keeps the error of a read refused because the token itself is bad', function () {
    $toggles = new Toggles(new Client('tok-sec', acfMockHandler(array_fill(0, 4, acfCfError(401, 1000, 'Invalid API Token')))), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());

    $toggles->read();

    expect(Toggles::state()[ACF_EZ1]['error'])->toContain('1000 Invalid API Token');
});

// ---------------------------------------------------------------- IP actions from the Security tab

it('applies a suggestion with its expiry, lists the active rule and lifts it', function () {
    $actions = new IpActions(new Client('tok-sec', acfMockHandler([acfCfOk(['id' => 'cf-1']), acfCfOk(['id' => 'cf-1'])], $history)), acfEdgeZones([ACF_EZ1]), acfEdgePolicy(), acfEdgeTokens(), fn () => $this->now);
    $this->app->instance(IpActions::class, $actions);
    Suggestions::add(['ip' => '203.0.113.9', 'mode' => 'block', 'score' => 80, 'kinds' => ['login'], 'ttl' => 3600, 'note' => 'brute force'], $this->now);
    $manager = new Actions(acfEdgeTokens(), acfEdgeZones([ACF_EZ1]));

    $placed = $manager->acceptSuggestion('203.0.113.9');
    $security = $manager->security();

    expect($placed['rules'])->toBe(1)
        ->and(acfBodyOf($history[0])['mode'])->toBe('block')
        ->and($security['suggestions'])->toBe([])
        ->and($security['ip_actions'][0])->toMatchArray(['ip' => '203.0.113.9', 'source' => 'manager', 'expires_at' => date('Y-m-d H:i:s', $this->now + 3600), 'zones' => [ACF_EZ1]]);

    $lifted = $manager->liftIp('203.0.113.9');
    $again = acfSecError(fn () => $manager->liftIp('203.0.113.9'));

    expect($lifted['lifted'])->toBeTrue()
        ->and($history[1]->getMethod())->toBe('DELETE')
        ->and($manager->security()['ip_actions'])->toBe([])
        ->and($again?->error)->toBe('nothing');
});

it('reports a lift Cloudflare refused instead of claiming it is done', function () {
    $actions = new IpActions(new Client('tok-sec', acfMockHandler([acfCfOk(['id' => 'cf-2']), acfCfError(500, 0, 'Internal error')], $history)), acfEdgeZones([ACF_EZ1]), acfEdgePolicy(), acfEdgeTokens());
    $this->app->instance(IpActions::class, $actions);
    $manager = new Actions(acfEdgeTokens(), acfEdgeZones([ACF_EZ1]));
    $manager->placeIp('203.0.113.10', 'challenge', 3600);

    $failed = acfSecError(fn () => $manager->liftIp('203.0.113.10'));

    expect($failed?->error)->toBe('api')
        ->and($manager->security()['ip_actions'][0]['ip'])->toBe('203.0.113.10');
});

it('refuses a manual rule the policy forbids and a bad mode or expiry', function () {
    $this->app->instance(IpActions::class, new IpActions(new Client('tok-sec', acfMockHandler([], $history)), acfEdgeZones([ACF_EZ1]), acfEdgePolicy(), acfEdgeTokens()));
    $manager = new Actions(acfEdgeTokens(), acfEdgeZones([ACF_EZ1]));

    expect(acfSecError(fn () => $manager->placeIp('10.0.0.1', 'block'))?->errors)->toHaveKey('ip')
        ->and(acfSecError(fn () => $manager->placeIp('203.0.113.9', 'ban'))?->errors)->toHaveKey('mode')
        ->and(acfSecError(fn () => $manager->placeIp('203.0.113.9', 'block', '1h'))?->errors)->toHaveKey('ttl')
        ->and($history)->toBe([]);
});

// ---------------------------------------------------------------- page

it('renders the Security tab from local state with suggestions, IP rules, templates, panic and switches', function () {
    acfViews($this->app);
    Ui::$evoUi = false;
    $dir = acfTempDir();
    $zones = new ZoneMap($dir . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $zones->save([], ACF_EZ1);
    $this->app->instance(ZoneMap::class, $zones);
    $this->app->instance(TokenStore::class, acfEdgeTokens());
    acfSecSettings(['probes' => '1']);
    // Any call to Cloudflare while the page is built would be recorded here.
    $this->app->instance(Client::HANDLER, acfMockHandler([], $history));
    Suggestions::add(['ip' => '203.0.113.77', 'mode' => 'challenge', 'score' => 60, 'kinds' => [], 'ttl' => null, 'note' => '<script>x</script>'], $this->now);
    Illuminate\Database\Capsule\Manager::table('acf_ip_actions')->insert([
        'ip' => '198.51.100.44', 'zone_id' => ACF_EZ1, 'mode' => 'block', 'note' => 'spam', 'source' => 'aAnalytics',
        'expires_at' => '2026-12-11 12:00:00', 'cf_rule_id' => 'cf-9', 'created_at' => '2026-12-10 12:00:00', 'updated_at' => '2026-12-10 12:00:00',
    ]);
    State::put(Panic::STATE, ['zones' => [ACF_EZ1 => ['previous' => 'medium', 'level' => 'under_attack', 'until' => $this->now + 3600, 'since' => $this->now, 'by' => 'manager', 'error' => null]]]);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('data-acf-suggestion="203.0.113.77"')
        ->toContain('&lt;script&gt;x&lt;/script&gt;')
        ->not->toContain('<script>x</script>')
        ->toContain('data-acf-ip-action="198.51.100.44"')
        ->toContain('2026-12-11 12:00:00')
        ->toContain('data-acf-post="security/ip/lift"')
        ->toContain('data-acf-form="security/waf"')
        ->toContain("placeholder=\"203.0.113.10\n198.51.100.0/24\n2001:db8::/32\"")
        ->toContain('data-acf-waf-zone="' . ACF_EZ1 . '"')
        ->toContain('data-acf-panic-zone="' . ACF_EZ1 . '"')
        ->toContain('data-acf-form="security/panic"')
        ->toContain('data-acf-post="security/toggles/read"')
        ->and($history)->toBe([]);
});

it('has every dynamic security key in English', function () {
    $keys = [
        ...array_map(static fn ($l) => 'panic_level_' . $l, Panic::LEVELS),
        'security_auto_off', 'security_auto_challenge', 'security_auto_block',
        'security_mode_block', 'security_mode_challenge',
        ...array_merge(...array_values(Toggles::TEXTS)),
    ];

    foreach ($keys as $key) {
        expect(Lang::get($key))->not->toBe($key);
    }
});
