<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;

const ACF_CHECK_TOKEN = 'cf-TOKEN-zyxwvutsrqponmlkjihgfedcba987';
const ACF_CHECK_ZONE = 'dddddddddddddddddddddddddddddddd';

beforeEach(function () {
    acfReset();
    $this->dir = acfTempDir();
    $this->tokens = new TokenStore($this->dir . '/none.env', $this->dir . '/token', $this->dir . '/web', $this->dir . '/web/core', static fn () => null);
    $this->tokens->save(ACF_CHECK_TOKEN);
    $this->zones = new ZoneMap($this->dir . '/zones.php', ZoneMap::fromHostnames('example.com'));
    $this->zones->save(['example.com' => ACF_CHECK_ZONE]);
});

function acfCheck(object $t, callable $handler): TokenCheck
{
    return new TokenCheck($t->tokens, $t->zones, new Client(ACF_CHECK_TOKEN, $handler));
}

/** verify ok, then the eight probes in TokenCheck::PERMISSIONS order. */
function acfProbeAnswers(array $probes): array
{
    return [acfCfOk(['id' => 't1', 'status' => 'active']), ...$probes];
}

it('reports every feature when verify and all probes pass', function () {
    $result = acfCheck($this, acfMockHandler(acfProbeAnswers([
        acfCfOk(['id' => ACF_CHECK_ZONE]),
        acfCfError(400, 1012, 'Request must contain one of "purge_everything", "files"'),
        acfCfError(404, 10003, 'Could not find entrypoint ruleset'),
        acfCfOk(['id' => 'ssl', 'value' => 'full']),
        acfCfOk(['rules' => []]),
        acfCfOk([]),
        acfCf(200, ['data' => ['viewer' => ['zones' => [['zoneTag' => ACF_CHECK_ZONE]]]], 'errors' => null]),
        acfCfError(404, 10003, 'Could not find entrypoint ruleset'),
    ]), $history))->run();

    expect($result['ok'])->toBeTrue()
        ->and($result['status'])->toBe('active')
        ->and($result['source'])->toBe('file')
        ->and(array_unique(array_values($result['permissions'])))->toBe([true])
        ->and(array_unique(array_values($result['features'])))->toBe([true])
        ->and($history[0]->getUri()->getPath())->toEndWith('/user/tokens/verify')
        ->and($history[2]->getMethod())->toBe('POST')
        ->and(json_decode((string) $history[2]->getBody(), true))->toBe(['files' => []])
        ->and(AcfTestCore::$events)->toBe([]);
});

it('reports an invalid token without probing', function () {
    $result = acfCheck($this, acfMockHandler([acfCfError(401, 1000, 'Invalid API Token')], $history))->run();

    expect($result['ok'])->toBeFalse()
        ->and($result['status'])->toBe('invalid')
        ->and($result['error_code'])->toBe(1000)
        ->and($history)->toHaveCount(1)
        ->and(array_unique(array_values($result['features'])))->toBe([false]);
});

it('says the token is missing when none is configured', function () {
    $this->tokens->forget();

    $result = acfCheck($this, acfMockHandler([], $history))->run();

    expect($result['status'])->toBe('missing')->and($history)->toBe([]);
});

it('lists only the features the granted permissions serve', function () {
    $result = acfCheck($this, acfMockHandler(acfProbeAnswers([
        acfCfOk(['id' => ACF_CHECK_ZONE]),
        acfCfError(400, 1012, 'Request must contain one of "purge_everything", "files"'),
        acfCfError(403, 10000, 'Authentication error'),
        acfCfError(403, 9109, 'Unauthorized to access requested resource'),
        acfCfError(403, 10000, 'Authentication error'),
        acfCfError(429, 971, 'Please wait and consider throttling your request speed', ['Retry-After' => '5']),
        acfCf(200, ['data' => null, 'errors' => [['message' => 'not authorized for that account', 'extensions' => ['code' => 'authz']]]]),
        acfCfError(403, 10000, 'Authentication error'),
    ])))->run();

    expect($result['ok'])->toBeTrue()
        ->and($result['permissions'])->toBe([
            'zone_read' => true,
            'cache_purge' => true,
            'cache_rules' => false,
            'zone_settings' => false,
            'waf' => false,
            'firewall_services' => null,
            'analytics' => false,
            'single_redirect' => false,
        ])
        ->and($result['features'])->toBe([
            'zones' => true,
            'purge' => true,
            'cache_rules' => false,
            'settings_doctor' => false,
            'waf' => false,
            'ip_actions' => false,
            'analytics' => false,
            'redirects' => false,
        ])
        // Only the rate limit is logged: refusals are what a probe expects.
        ->and(AcfTestCore::$events)->toHaveCount(1)
        ->and(AcfTestCore::$events[0][2])->toContain('Cloudflare error 971')
        // Inconclusive (one probe unknown): not cached, so the next status() asks again.
        ->and(State::get(TokenCheck::STATE_KEY))->toBeNull();
});

it('grants nothing on a zone id Cloudflare does not know', function () {
    $result = acfCheck($this, new FakeCloudflare())->run();

    expect(array_keys($result['zones']))->toBe([ACF_CHECK_ZONE])
        ->and(array_unique(array_values($result['permissions'])))->toBe([null])
        ->and(array_unique(array_values($result['features'])))->toBe([false])
        ->and(State::get(TokenCheck::STATE_KEY))->toBeNull();
});

it('does not cache an unreachable API', function () {
    $result = acfCheck($this, acfMockHandler([acfCfError(503, 0, 'Service unavailable')]))->run();

    expect($result['status'])->toBe('unreachable')->and(State::get(TokenCheck::STATE_KEY))->toBeNull();
});

it('needs every mapped zone to grant a permission', function () {
    expect(TokenCheck::combine([
        'z1' => ['zone_read' => true, 'cache_purge' => true, 'waf' => null],
        'z2' => ['zone_read' => true, 'cache_purge' => false, 'waf' => true],
    ]))->toMatchArray(['zone_read' => true, 'cache_purge' => false, 'waf' => null, 'analytics' => null]);
});

it('probes the first listed zone when none is mapped yet', function () {
    $this->zones->save([]);
    $fake = new FakeCloudflare(['zone_read', 'cache_purge']);

    $result = acfCheck($this, $fake)->run();

    expect(array_keys($result['zones']))->toBe([FakeCloudflare::ZONE_ID])
        ->and($result['features']['purge'])->toBeTrue()
        ->and($result['features']['cache_rules'])->toBeFalse();
});

it('caches the result in acf_state per token and refreshes on demand', function () {
    $this->zones->save([]);
    $check = acfCheck($this, new FakeCloudflare());
    $first = $check->status();

    expect(State::get(TokenCheck::STATE_KEY)['checked_at'])->toBe($first['checked_at'])
        ->and($check->cached())->not->toBeNull();

    $fake = new FakeCloudflare();
    $again = acfCheck($this, $fake)->status();
    expect($fake->requests)->toBe([])->and($again['features'])->toBe($first['features']);

    $this->tokens->save('another-token-abcdefghijklmnop');
    expect($check->cached())->toBeNull();

    $check->status(true);
    expect($check->cached())->not->toBeNull();

    config(['cms.settings.aCloudflare.token.check_ttl' => 0]);
    State::put(TokenCheck::STATE_KEY, ['checked_at' => time() - 10] + $check->cached());
    expect($check->cached())->toBeNull();
});

it('runs the demo check entirely on the fake API', function () {
    config(['cms.settings.aCloudflare.api.fake_api' => true]);

    $this->zones->save(['example.com' => FakeCloudflare::ZONE_ID]);

    $result = (new TokenCheck($this->tokens, new ZoneMap($this->dir . '/zones.php', [])))->run();

    expect($result['ok'])->toBeTrue()->and(array_unique(array_values($result['features'])))->toBe([true]);
});

it('never lets the token reach the database or the event log', function () {
    // Every path that writes: check (cached), a failing call that logs, zone map save, token save.
    $check = acfCheck($this, acfMockHandler(acfProbeAnswers([
        acfCfOk(['id' => ACF_CHECK_ZONE]),
        acfCfError(400, 1012, 'Invalid request for ' . ACF_CHECK_TOKEN),
        acfCfError(403, 10000, 'Authentication error'),
        acfCfOk([]),
        acfCfOk([]),
        acfCfOk([]),
        acfCf(200, ['data' => ['viewer' => ['zones' => [['zoneTag' => ACF_CHECK_ZONE]]]], 'errors' => null]),
        acfCfError(404, 10003, 'Could not find entrypoint ruleset'),
    ])));
    $check->status();

    try {
        (new Client(ACF_CHECK_TOKEN, acfMockHandler([acfCfError(400, 1004, 'bad ' . ACF_CHECK_TOKEN)])))->get('zones');
    } catch (Throwable) {
    }

    $haystack = [];

    foreach (Capsule::select("select name from sqlite_master where type = 'table'") as $table) {
        foreach (Capsule::table($table->name)->get() as $row) {
            $haystack[] = json_encode($row);
        }
    }

    $haystack[] = json_encode(AcfTestCore::$events);
    $haystack[] = (string) file_get_contents($this->zones->file());
    $haystack = implode("\n", $haystack);

    expect(AcfTestCore::$events)->not->toBe([])
        ->and($haystack)->toContain(TokenCheck::STATE_KEY)
        ->and($haystack)->not->toContain(ACF_CHECK_TOKEN)
        ->and($haystack)->not->toContain(substr(ACF_CHECK_TOKEN, -12))
        ->and($haystack)->not->toContain(TokenStore::mask(ACF_CHECK_TOKEN));
});
