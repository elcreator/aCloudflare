<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Mcp\Operations;
use Elcreator\aCloudflare\Mcp\Registration;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * eMCP and Laravel MCP are not installed here: behaviour is tested through Operations (what the
 * tools call), registration against a fake registry under test-only names (the real eMCP names
 * must stay undefined for ProviderTest), and the tool wiring by reading the sources.
 */

interface AcfFakeToolProviderContract
{
}

final class AcfFakeToolRegistry
{
    /** @var list<object> */
    public static array $providers = [];

    public function register(object $provider): void
    {
        self::$providers[] = $provider;
    }
}

final class AcfFakeToolProvider implements AcfFakeToolProviderContract
{
}

function acfMcpError(callable $call): ?ActionException
{
    try {
        $call();
    } catch (ActionException $e) {
        return $e;
    }

    return null;
}

beforeEach(function () {
    $this->app = acfReset();
    $dir = acfTempDir();
    EdgeSettings::useDir($dir . '/edge');
    AcfFakeToolRegistry::$providers = [];

    $this->tokens = new TokenStore($dir . '/none.env', $dir . '/secret/token', $dir . '/www', $dir . '/www/core/', static fn () => null);
    $this->tokens->save('cf-mcp-secret-token-0123456789');
    $this->zones = new ZoneMap($dir . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $this->zones->save([], '22222222222222222222222222222222');
    $this->app->instance(TokenStore::class, $this->tokens);
    $this->app->instance(ZoneMap::class, $this->zones);

    $this->bindPurger = function (array $responses, ?array &$history = null): void {
        $client = new Client('tok-test', acfMockHandler($responses, $history));
        $this->app->instance(Purger::class, new Purger($this->zones, $client, new UrlBuilder('https://example.com/')));
    };
});

afterEach(fn () => EdgeSettings::useDir(null));

it('registers the tool provider with eMCP\'s registry when it exists', function () {
    $registered = Registration::register($this->app, AcfFakeToolRegistry::class, AcfFakeToolProviderContract::class, AcfFakeToolProvider::class);

    expect($registered)->toBeTrue()
        ->and(AcfFakeToolRegistry::$providers)->toHaveCount(1)
        ->and(AcfFakeToolRegistry::$providers[0])->toBeInstanceOf(AcfFakeToolProvider::class);
});

it('registers nothing without eMCP, or when switched off', function () {
    $missingRegistry = Registration::register($this->app, 'No\Such\Registry', AcfFakeToolProviderContract::class, AcfFakeToolProvider::class);
    $missingContract = Registration::register($this->app, AcfFakeToolRegistry::class, 'No\Such\Contract', AcfFakeToolProvider::class);
    $default = Registration::register($this->app);

    config(['cms.settings.aCloudflare.mcp' => ['enabled' => false]]);
    $off = Registration::register($this->app, AcfFakeToolRegistry::class, AcfFakeToolProviderContract::class, AcfFakeToolProvider::class);

    expect([$missingRegistry, $missingContract, $default, $off])->toBe([false, false, false, false])
        ->and(AcfFakeToolRegistry::$providers)->toBe([])
        // Nothing of eMCP or Laravel MCP got autoloaded on the way.
        ->and(interface_exists(Registration::CONTRACT, false))->toBeFalse()
        ->and(class_exists('Elcreator\aCloudflare\Mcp\ToolProvider', false))->toBeFalse();
});

it('reports the status to a manager with acloudflare, without the token or local paths', function () {
    AcfTestCore::$permissions = ['acloudflare'];

    $status = Operations::status(['jobs' => 3]);
    $json = json_encode($status);

    expect($status)->toHaveKeys(['token', 'check', 'zones', 'recent_purges', 'real_ip', 'layout_change_pending', 'queue'])
        ->and($status['token'])->toBe(['configured' => true, 'masked' => TokenStore::mask('cf-mcp-secret-token-0123456789'), 'source' => 'file'])
        ->and($json)->not->toContain('cf-mcp-secret-token-0123456789')
        ->and($json)->not->toContain('secret')
        ->and($json)->not->toContain('zones.php');
});

it('refuses the status without the acloudflare permission', function () {
    AcfTestCore::$permissions = [];

    expect(acfMcpError(fn () => Operations::status([]))?->error)->toBe('forbidden');
});

it('purges URLs for a manager with acloudflare_manage, as reason mcp', function () {
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    ($this->bindPurger)([acfCfOk([])], $history);

    $result = Operations::purge(['urls' => ['/news/', 'https://example.com/sitemap.xml']]);

    expect($result['failed'])->toBe(0)
        ->and($result['outcomes'][0]['reason'])->toBe('mcp')
        ->and(json_decode((string) $history[0]->getBody(), true))->toBe(['files' => ['https://example.com/news/', 'https://example.com/sitemap.xml']]);
});

it('purges a document', function () {
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    AcfTestCore::$urls[4] = 'https://example.com/about/';
    ($this->bindPurger)([acfCfOk([])], $history);

    Operations::purge(['document' => 4]);

    expect(json_decode((string) $history[0]->getBody(), true))->toBe(['files' => ['https://example.com/about/']]);
});

it('refuses a purge without acloudflare_manage, and one that names nothing', function () {
    ($this->bindPurger)([], $history);

    AcfTestCore::$permissions = ['acloudflare'];
    $forbidden = acfMcpError(fn () => Operations::purge(['urls' => ['/a']]));
    $forbiddenEmpty = acfMcpError(fn () => Operations::purge([]));

    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $nothing = acfMcpError(fn () => Operations::purge([]));
    $bad = acfMcpError(fn () => Operations::purge(['urls' => ['ftp://x']]));

    expect($forbidden?->error)->toBe('forbidden')
        ->and($forbiddenEmpty?->error)->toBe('forbidden')
        ->and($nothing?->error)->toBe('invalid')
        ->and(Operations::explain($nothing))->toHaveKey('urls')
        ->and($bad?->error)->toBe('invalid')
        ->and($history)->toBe([]);
});

it('marks cloudflare.purge and cloudflare.rules.sync as writing the site', function () {
    $root = dirname(__DIR__, 2) . '/src/Mcp';
    $purge = (string) file_get_contents($root . '/Tools/PurgeTool.php');
    $status = (string) file_get_contents($root . '/Tools/StatusTool.php');
    $provider = (string) file_get_contents($root . '/ToolProvider.php');
    $rules = (string) file_get_contents($root . '/Tools/RulesSyncTool.php');

    expect($purge)->toContain("#[Name('cloudflare.purge')]")
        ->and($purge)->toMatch('/class PurgeTool extends CloudflareTool implements WritesSite/')
        ->and($purge)->toContain('use EvolutionCMS\eMCP\Contracts\WritesSite;')
        ->and($status)->toContain("#[Name('cloudflare.status')]")
        ->and($status)->not->toContain('WritesSite')
        ->and($provider)->toContain('implements Contract')
        ->and($provider)->toContain('[StatusTool::class, PurgeTool::class, RulesSyncTool::class]')
        ->and($rules)->toContain("#[Name('cloudflare.rules.sync')]")
        ->and($rules)->toMatch('/class RulesSyncTool extends CloudflareTool implements WritesSite/');
});

it('asks eMCP for the permission each tool needs and hints only the status as read-only', function () {
    $root = dirname(__DIR__, 2) . '/src/Mcp';
    $permissions = [
        'StatusTool' => null, // the base: acloudflare
        'PurgeTool' => 'Actions::MANAGE',
        'UnderAttackTool' => 'Actions::MANAGE',
        'RulesSyncTool' => '[Actions::VIEW, Actions::MANAGE]',
    ];

    expect((string) file_get_contents($root . '/CloudflareTool.php'))
        ->toContain('use EvolutionCMS\eMCP\Contracts\RequiresPermission;')
        ->toContain('extends Tool implements RequiresPermission')
        ->toContain('const PERMISSION = Actions::VIEW;');

    foreach (glob($root . '/Tools/*.php') ?: [] as $file) {
        $class = basename($file, '.php');
        $code = (string) file_get_contents($file);
        expect($permissions)->toHaveKey($class);

        preg_match('/const PERMISSION = (.+);/', $code, $m);
        expect($m[1] ?? null)->toBe($permissions[$class], $class)
            ->and(str_contains($code, "\n#[IsReadOnly]\n") && str_contains($code, 'use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;'))->toBe($class === 'StatusTool', $class);
    }
});

it('is registered from boot()', function () {
    $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/aCloudflareServiceProvider.php');

    expect($source)->toContain('Registration::register($this->app);');
});
