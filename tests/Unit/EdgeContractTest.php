<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Policy;
use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\aCloudflareServiceProvider;

/** aAnalytics' signals binding as the contract describes it; `$version` and `$score` are set per test. */
final class AcfFakeSignals
{
    public function __construct(public int $version = 1, public ?array $score = null, public bool $throws = false)
    {
    }

    public function contractVersion(): int
    {
        if ($this->throws) {
            throw new RuntimeException('signals broke');
        }

        return $this->version;
    }

    public function record(string $kind, array $context): void
    {
    }

    public function actorScore(string $ip): ?array
    {
        return $this->score;
    }
}

function acfEdgeService(array $server = [], array $responses = [], ?TokenCheck $check = null, ?array &$history = null): EdgeService
{
    $tokens = acfEdgeTokens();
    $zones = acfEdgeZones();
    $actions = new IpActions(new Client('tok-edge', acfMockHandler($responses, $history)), $zones, acfEdgePolicy(), $tokens);

    return new EdgeService($server, $actions, $zones, $check ?? new TokenCheck($tokens, $zones));
}

beforeEach(function () {
    $this->app = acfReset();
});

it('is bound as acloudflare.edge with contract version 1, only when the package is on', function () {
    (new aCloudflareServiceProvider($this->app))->register();

    expect($this->app->bound('acloudflare.edge'))->toBeTrue()
        ->and($this->app->make('acloudflare.edge'))->toBeInstanceOf(EdgeService::class)
        ->and($this->app->make('acloudflare.edge'))->toBe($this->app->make('acloudflare.edge'))
        ->and($this->app->make('acloudflare.edge')->contractVersion())->toBe(1);

    $off = acfFreshApp();
    config(['cms.settings.aCloudflare' => ['enable' => false]]);
    (new aCloudflareServiceProvider($off))->register();

    expect($off->bound('acloudflare.edge'))->toBeFalse();
});

it('keeps the method signatures of the contract table', function () {
    $signature = static function (string $method): string {
        $m = new ReflectionMethod(EdgeService::class, $method);
        $params = array_map(static function (ReflectionParameter $p) {
            return (string) $p->getType() . ' $' . $p->getName() . ($p->isDefaultValueAvailable() ? ' = ' . var_export($p->getDefaultValue(), true) : '');
        }, $m->getParameters());

        return $method . '(' . implode(', ', $params) . '): ' . $m->getReturnType();
    };

    expect(array_map($signature, ['contractVersion', 'isProxiedRequest', 'htmlEdgeCached', 'visitorCountry', 'canBlock', 'blockIp', 'unblockIp', 'edgeStats']))->toBe([
        'contractVersion(): int',
        'isProxiedRequest(): bool',
        'htmlEdgeCached(?string $host = NULL): bool',
        'visitorCountry(): ?string',
        'canBlock(): bool',
        'blockIp(string $ip, string $mode, string $note, ?int $ttlSeconds): bool',
        'unblockIp(string $ip): bool',
        'edgeStats(DateTimeInterface $from, DateTimeInterface $to, ?string $host): ?array',
    ]);
});

it('tells a proxied request from a direct one with forged headers', function () {
    $applied = EdgeEnvironment::apply(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9', 'HTTP_CF_IPCOUNTRY' => 'de'], EdgeRanges::load());

    expect(acfEdgeService($applied)->isProxiedRequest())->toBeTrue()
        ->and(acfEdgeService($applied)->visitorCountry())->toBe('DE')
        ->and(acfEdgeService(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_IPCOUNTRY' => 'T1'])->visitorCountry())->toBe('T1')
        ->and(acfEdgeService(['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_IPCOUNTRY' => 'XX'])->visitorCountry())->toBeNull()
        ->and(acfEdgeService(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_IPCOUNTRY' => 'US', 'HTTP_CF_RAY' => 'abc'])->isProxiedRequest())->toBeFalse()
        ->and(acfEdgeService(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_IPCOUNTRY' => 'US'])->visitorCountry())->toBeNull()
        ->and(acfEdgeService([])->isProxiedRequest())->toBeFalse();
});

it('reads the HTML cache rule state, false until a rule is recorded', function () {
    $edge = acfEdgeService();

    expect($edge->htmlEdgeCached())->toBeFalse()
        ->and($edge->htmlEdgeCached('example.com'))->toBeFalse();

    State::put(EdgeService::CACHE_RULE_STATE, ['zones' => [ACF_EZ1 => ['active' => true]]]);

    expect($edge->htmlEdgeCached())->toBeTrue()
        ->and($edge->htmlEdgeCached('www.example.com'))->toBeTrue()
        ->and($edge->edgeStats(new DateTimeImmutable('-1 day'), new DateTimeImmutable(), null))->toBeNull();
});

it('can block only with auto-respond on and IP Access Rules not known to be refused', function () {
    $tokens = acfEdgeTokens();
    $check = new TokenCheck($tokens, acfEdgeZones());

    expect(acfEdgeService([], [], $check)->canBlock())->toBeFalse();

    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'block']]);

    expect(acfEdgeService([], [], $check)->canBlock())->toBeTrue();

    State::put(TokenCheck::STATE_KEY, ['fingerprint' => $tokens->fingerprint(), 'checked_at' => time(), 'features' => ['ip_actions' => false]]);

    expect(acfEdgeService([], [], $check)->canBlock())->toBeFalse();
});

it('keeps a blockIp as a suggestion while auto-respond is off, and blocks with it on', function () {
    $off = acfEdgeService([], [], null, $history);

    expect($off->blockIp('203.0.113.9', 'block', 'from aAnalytics', 600))->toBeFalse()
        ->and($history)->toBe([])
        ->and(Suggestions::list()[0])->toMatchArray(['ip' => '203.0.113.9', 'mode' => 'block', 'ttl' => 600]);

    config(['cms.settings.aCloudflare.security' => ['auto_respond' => 'block']]);
    $on = acfEdgeService([], [acfCfOk(['id' => 'c1']), acfCfOk(['id' => 'c1'])], null, $history);

    expect($on->blockIp('203.0.113.9', 'block', 'from aAnalytics', null))->toBeTrue()
        ->and($on->blockIp('203.0.113.9', 'ban', '', null))->toBeFalse()
        ->and(\Illuminate\Database\Capsule\Manager::table('acf_ip_actions')->value('source'))->toBe('contract')
        ->and(\Illuminate\Database\Capsule\Manager::table('acf_ip_actions')->value('expires_at'))->not->toBeNull()
        ->and($on->unblockIp('203.0.113.9'))->toBeTrue()
        ->and($history[1]->getMethod())->toBe('DELETE');
});

it('degrades without errors when aanalytics.signals is absent, old, broken or present', function (?Closure $bind, ?array $actor, bool $bot) {
    if ($bind !== null) {
        $this->app->bind(Signals::BINDING, $bind);
    }

    Suggestions::add(['ip' => '203.0.113.9', 'mode' => 'block', 'score' => 80, 'kinds' => [], 'ttl' => null, 'note' => ''], time());
    $policy = new Policy([], EdgeRanges::load(), fn () => null, fn () => []);

    expect(Suggestions::list()[0]['actor'])->toBe($actor)
        ->and(Signals::isVerifiedBot('203.0.113.9'))->toBe($bot)
        ->and($policy->refusal('203.0.113.9'))->toBe($bot ? 'good_bot' : null);
})->with([
    'absent' => [null, null, false],
    'present' => [fn () => new AcfFakeSignals(1, ['score' => 12]), ['score' => 12], false],
    'present, verified bot' => [fn () => new AcfFakeSignals(1, ['class' => 'good_bot']), ['class' => 'good_bot'], true],
    'newer' => [fn () => new AcfFakeSignals(2, ['verified_bot' => true]), ['verified_bot' => true], true],
    // aAnalytics v1's real shape: the crawler's name, '' when unverified.
    'aAnalytics v1, verified crawler' => [fn () => new AcfFakeSignals(1, ['score' => 0, 'verified_bot' => 'Googlebot']), ['score' => 0, 'verified_bot' => 'Googlebot'], true],
    'aAnalytics v1, not verified' => [fn () => new AcfFakeSignals(1, ['score' => 40, 'verified_bot' => '']), ['score' => 40, 'verified_bot' => ''], false],
    'old version' => [fn () => new AcfFakeSignals(0, ['verified_bot' => true]), null, false],
    'broken' => [fn () => new AcfFakeSignals(1, null, true), null, false],
    'not resolvable' => [fn () => throw new RuntimeException('no'), null, false],
    'no contract method' => [fn () => new stdClass(), null, false],
]);

it('references no aAnalytics class', function () {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        expect(file_get_contents($file->getPathname()))->not->toMatch('/Elcreator\\\\{1,2}aAnalytics\\\\/');
    }
});
