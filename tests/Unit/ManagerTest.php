<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Api\TokenPermissions;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Manager\Ui;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneDetector;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The module page and its JSON endpoints, called as the router would after the `mgr`
 * middleware: permissions from `evo()->hasPermission()`, the CSRF token from the session.
 */

const ACF_CSRF = 'csrf-test-token-0123456789';
const ACF_ZONE = '11111111111111111111111111111111';
const ACF_TOKEN = 'cf-secret-token-ABCDEFGHIJKLMNOP';

function acfPost(string $path, array $data = [], ?string $csrf = ACF_CSRF): Request
{
    $server = $csrf !== null ? ['HTTP_X_CSRF_TOKEN' => $csrf] : [];

    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], $server);
}

function acfJson(JsonResponse $response): array
{
    return json_decode((string) $response->getContent(), true);
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir . '/edge');
    Ui::$evoUi = null;
    $_SESSION = ['_token' => ACF_CSRF];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];

    $this->tokenFile = $this->dir . '/secret/token';
    $this->tokens = new TokenStore($this->dir . '/none.env', $this->tokenFile, $this->dir . '/www', $this->dir . '/www/core/', static fn () => null);
    $this->zones = new ZoneMap($this->dir . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']]]);
    $this->zones->save([], ACF_ZONE);
    $this->app->instance(TokenStore::class, $this->tokens);
    $this->app->instance(ZoneMap::class, $this->zones);

    $this->bindPurger = function (array $responses, ?array &$history = null): void {
        $client = new Client('tok-test', acfMockHandler($responses, $history));
        $this->app->instance(Purger::class, new Purger($this->zones, $client, new UrlBuilder('https://example.com/')));
    };
});

afterEach(function () {
    EdgeSettings::useDir(null);
    Ui::$evoUi = null;
    $_SESSION = [];
});

// ---------------------------------------------------------------- permissions and CSRF

it('shows the denied page without the acloudflare permission', function () {
    acfViews($this->app);
    AcfTestCore::$permissions = [];

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('denied')->not->toContain('data-acf-tab');
});

it('refuses the status endpoint without the acloudflare permission', function () {
    AcfTestCore::$permissions = [];

    $response = (new ApiController())->status(Request::create('/status'));

    expect($response->getStatusCode())->toBe(403)
        ->and(acfJson($response))->toMatchArray(['ok' => false, 'error' => 'forbidden']);
});

it('refuses every change to a manager who may only look', function () {
    AcfTestCore::$permissions = ['acloudflare'];
    $controller = new ApiController();

    $calls = [
        fn () => $controller->purge(acfPost('purge', ['urls' => '/a'])),
        fn () => $controller->purge(acfPost('purge', ['document' => 3])),
        fn () => $controller->purgeEverything(acfPost('purge-everything', ['confirm' => '1'])),
        fn () => $controller->purgeEverything(acfPost('purge-everything')),
        fn () => $controller->saveToken(acfPost('token', ['token' => ACF_TOKEN])),
        fn () => $controller->checkToken(acfPost('token/check')),
        fn () => $controller->saveZones(acfPost('zones', ['zones' => ['example.com' => ACF_ZONE]])),
        fn () => $controller->detectZones(acfPost('zones/detect')),
        fn () => $controller->realIp(acfPost('realip', ['enabled' => '1'])),
        fn () => $controller->dismissLayout(acfPost('layout/dismiss')),
    ];

    foreach ($calls as $call) {
        expect($call()->getStatusCode())->toBe(403);
    }

    expect(is_file($this->tokenFile))->toBeFalse()
        ->and(EdgeSettings::enabled())->toBeFalse();
});

it('refuses a change without the CSRF token, with a wrong one, or when the session has none', function () {
    ($this->bindPurger)([acfCfOk([])], $history);
    $controller = new ApiController();

    $missing = $controller->purge(acfPost('purge', ['urls' => '/a'], null));
    $wrong = $controller->purge(acfPost('purge', ['urls' => '/a'], 'nope'));
    $array = $controller->purge(acfPost('purge', ['urls' => '/a', '_token' => [ACF_CSRF]], null));
    $_SESSION = [];
    $noSession = $controller->purge(acfPost('purge', ['urls' => '/a'], ''));

    foreach ([$missing, $wrong, $array, $noSession] as $response) {
        expect($response->getStatusCode())->toBe(419)
            ->and(acfJson($response)['error'])->toBe('csrf');
    }

    expect($history)->toBe([]);
});

it('accepts the token as a _token field too', function () {
    ($this->bindPurger)([acfCfOk([])]);

    $response = (new ApiController())->purge(acfPost('purge', ['urls' => '/a', '_token' => ACF_CSRF], null));

    expect($response->getStatusCode())->toBe(200);
});

// ---------------------------------------------------------------- page

it('renders the page without evo-ui, with the masked token and no secret', function () {
    acfViews($this->app);
    Ui::$evoUi = false;
    $this->tokens->save(ACF_TOKEN);
    State::put(DocumentEvents::STATE_LAYOUT_PENDING, [['event' => 'OnChunkFormSave', 'id' => 1, 'at' => 1]]);
    Illuminate\Database\Capsule\Manager::table('acf_purge_jobs')->insert([
        'host' => 'example.com', 'reason' => 'save', 'urls' => json_encode(['https://example.com/<b>x</b>']),
        'everything' => 1, 'status' => 'done', 'attempts' => 1, 'cf_error' => 'Escalated to Purge Everything: limit', 'zone_id' => ACF_ZONE,
    ]);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('data-base-url="/manager/modules/abc"')
        ->toContain('data-csrf="' . ACF_CSRF . '"')
        ->toContain(TokenStore::mask(ACF_TOKEN))
        ->not->toContain(ACF_TOKEN)
        ->not->toContain('evo::partials')
        ->toContain('data-acf-form="purge"')
        ->toContain('data-acf-form="token"')
        ->toContain('data-acf-everything>')
        ->toContain('data-acf-panel="doctor"')
        ->toContain('Templates or chunks changed 1 time(s)')
        ->toContain('Escalated to Purge Everything: limit')
        ->toContain('&lt;b&gt;x&lt;/b&gt;')
        ->not->toContain('<b>x</b>')
        ->toContain(ACF_ZONE);
});

it('shows a read-only page to a manager who may only look', function () {
    acfViews($this->app);
    AcfTestCore::$permissions = ['acloudflare'];

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->not->toContain('data-acf-form="purge"')
        ->not->toContain('data-acf-form="token"')
        ->not->toContain('data-acf-everything>')
        ->not->toContain('name="zones[')
        ->toContain('data-acf-realip');
});

it('labels the connecting address by what it means, not just Cloudflare or not', function (array $server, string $badge) {
    acfViews($this->app);
    $saved = $_SERVER;
    unset($_SERVER['HTTP_CF_CONNECTING_IP'], $_SERVER['CF_PEER_ADDR']);
    $_SERVER = $server + $_SERVER;

    try {
        $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));
    } finally {
        $_SERVER = $saved;
    }

    expect($html)->toContain($badge)
        ->not->toMatch('/acf-badge acf-no">[^<]*Cloudflare/');
})->with([
    'cloudflare peer' => [['REMOTE_ADDR' => '172.70.1.2', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], 'acf-badge acf-yes">Cloudflare'],
    'nginx real_ip' => [['REMOTE_ADDR' => '203.0.113.9', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], 'visitor, already set by the web server'],
    'proxy or forged header' => [['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '203.0.113.9'], 'acf-badge acf-unknown">not Cloudflare: another proxy'],
    'direct' => [['REMOTE_ADDR' => '198.51.100.7'], '<span class="acf-badge">not through Cloudflare'],
]);

it('warns that a token in .env shadows a saved one', function () {
    acfViews($this->app);
    $env = new TokenStore($this->dir . '/none.env', '', $this->dir . '/www', $this->dir . '/www/core/', static fn () => ACF_TOKEN);
    $this->app->instance(TokenStore::class, $env);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('It wins over the token file')
        ->toContain('data-acf-form="token"')
        ->not->toContain(ACF_TOKEN);
});

// ---------------------------------------------------------------- status

it('reports the dashboard without calling Cloudflare', function () {
    ($this->bindPurger)([]);
    $this->tokens->save(ACF_TOKEN);

    $response = (new ApiController())->status(Request::create('/status'));
    $body = acfJson($response);

    expect($response->getStatusCode())->toBe(200)
        ->and($body['ok'])->toBeTrue()
        ->and($body['token'])->toMatchArray(['configured' => true, 'source' => 'file', 'masked' => TokenStore::mask(ACF_TOKEN), 'shadowed' => false])
        ->and($body['check'])->toBeNull()
        ->and($body['zones']['default'])->toBe(ACF_ZONE)
        ->and($body['may_manage'])->toBeTrue()
        ->and((string) $response->getContent())->not->toContain(ACF_TOKEN);
});

// ---------------------------------------------------------------- purge

it('purges URLs and paths now, ignoring the merge window', function () {
    config(['cms.settings.aCloudflare.purge' => ['window' => 600]]);
    ($this->bindPurger)([acfCfOk([]), acfCfOk([])], $history);
    $controller = new ApiController();

    $controller->purge(acfPost('purge', ['urls' => '/a']));
    $response = $controller->purge(acfPost('purge', ['urls' => "https://example.com/b\n/c\n\n/c "]));
    $body = acfJson($response);

    expect($response->getStatusCode())->toBe(200)
        ->and($body['failed'])->toBe(0)
        ->and($body['outcomes'][0])->toMatchArray(['status' => 'done', 'urls' => 2, 'reason' => 'manager'])
        ->and($history)->toHaveCount(2)
        ->and(json_decode((string) $history[1]->getBody(), true))->toBe(['files' => ['https://example.com/b', 'https://example.com/c']]);
});

it('validates the URLs and the host', function () {
    ($this->bindPurger)([], $history);
    $controller = new ApiController();

    $cases = [
        ['urls' => ''],
        ['urls' => "  \n "],
        ['urls' => 'javascript:alert(1)'],
        ['urls' => 'example.com/page'],
        ['urls' => ['/a', ['nested']]],
        ['urls' => implode("\n", array_map(static fn ($i) => '/p' . $i, range(1, 501)))],
        ['urls' => '/a', 'host' => 'bad host!'],
        ['urls' => '/a', 'host' => ['x']],
        ['document' => 'abc'],
        ['document' => '-4'],
    ];

    foreach ($cases as $data) {
        $response = $controller->purge(acfPost('purge', $data));

        expect($response->getStatusCode())->toBe(422)
            ->and(acfJson($response)['error'])->toBe('invalid')
            ->and(acfJson($response)['errors'])->toBeArray();
    }

    expect($history)->toBe([]);
});

it('purges a document by its URL', function () {
    AcfTestCore::$urls[7] = 'https://example.com/news/';
    ($this->bindPurger)([acfCfOk([])], $history);

    $response = (new ApiController())->purge(acfPost('purge', ['document' => '7']));

    expect($response->getStatusCode())->toBe(200)
        ->and(json_decode((string) $history[0]->getBody(), true))->toBe(['files' => ['https://example.com/news/']]);
});

it('says so when a document has no URL', function () {
    ($this->bindPurger)([]);

    $response = (new ApiController())->purge(acfPost('purge', ['document' => 99]));

    expect($response->getStatusCode())->toBe(422)
        ->and(acfJson($response)['errors'])->toHaveKey('document');
});

it('refuses a purge that reaches no zone at all', function () {
    $this->zones->save([], '');
    ($this->bindPurger)([], $history);

    $response = (new ApiController())->purge(acfPost('purge', ['urls' => '/a']));

    expect($response->getStatusCode())->toBe(422)
        ->and(acfJson($response)['error'])->toBe('nothing')
        ->and($history)->toBe([]);
});

it('reports a purge Cloudflare refused as failed', function () {
    ($this->bindPurger)([acfCfError(403, 10000, 'Authentication error')]);

    $body = acfJson((new ApiController())->purge(acfPost('purge', ['urls' => '/a'])));

    expect($body['ok'])->toBeTrue()
        ->and($body['failed'])->toBe(1)
        ->and($body['outcomes'][0]['status'])->toBe('failed');
});

it('purges everything only when confirmed, and clears the layout prompt', function () {
    ($this->bindPurger)([acfCfOk([])], $history);
    State::put(DocumentEvents::STATE_LAYOUT_PENDING, [['event' => 'OnTempFormSave', 'id' => 2, 'at' => 1]]);
    $controller = new ApiController();

    $unconfirmed = $controller->purgeEverything(acfPost('purge-everything'));
    $response = $controller->purgeEverything(acfPost('purge-everything', ['confirm' => '1']));

    expect($unconfirmed->getStatusCode())->toBe(422)
        ->and($response->getStatusCode())->toBe(200)
        ->and(acfJson($response)['outcomes'][0]['everything'])->toBeTrue()
        ->and($history)->toHaveCount(1)
        ->and(json_decode((string) $history[0]->getBody(), true))->toBe(['purge_everything' => true])
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING))->toBeNull();
});

it('dismisses the layout prompt without purging', function () {
    State::put(DocumentEvents::STATE_LAYOUT_PENDING, [['event' => 'OnTempFormSave', 'id' => 2, 'at' => 1]]);

    $response = (new ApiController())->dismissLayout(acfPost('layout/dismiss'));

    expect($response->getStatusCode())->toBe(200)
        ->and(State::get(DocumentEvents::STATE_LAYOUT_PENDING))->toBeNull();
});

// ---------------------------------------------------------------- token

it('saves the token to the token file, answering only its masked form', function () {
    State::put(TokenCheck::STATE_KEY, ['fingerprint' => 'x', 'checked_at' => time()]);

    $response = (new ApiController())->saveToken(acfPost('token', ['token' => ' ' . ACF_TOKEN . ' ']));
    $body = acfJson($response);

    expect($response->getStatusCode())->toBe(200)
        ->and($body['token'])->toMatchArray(['configured' => true, 'source' => 'file', 'masked' => TokenStore::mask(ACF_TOKEN)])
        ->and((string) $response->getContent())->not->toContain(ACF_TOKEN)
        ->and(trim((string) file_get_contents($this->tokenFile)))->toBe(ACF_TOKEN)
        ->and(State::get(TokenCheck::STATE_KEY))->toBeNull()
        ->and(json_encode(AcfTestCore::$events))->not->toContain(ACF_TOKEN);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($this->tokenFile) & 0777)->toBe(0600);
    }
});

it('refuses a malformed token or a missing token file, without echoing the token', function () {
    $controller = new ApiController();

    $array = $controller->saveToken(acfPost('token', ['token' => ['x']]));
    $spaces = $controller->saveToken(acfPost('token', ['token' => 'two words']));

    $this->app->instance(TokenStore::class, new TokenStore($this->dir . '/none.env', '', $this->dir . '/www', $this->dir . '/www/core/', static fn () => null));
    $unset = $controller->saveToken(acfPost('token', ['token' => ACF_TOKEN]));

    foreach ([$array, $spaces, $unset] as $response) {
        expect($response->getStatusCode())->toBe(422)
            ->and(acfJson($response)['errors'])->toHaveKey('token')
            ->and((string) $response->getContent())->not->toContain(ACF_TOKEN);
    }

    expect(is_file($this->tokenFile))->toBeFalse();
});

it('offers the token form with no file configured, saving under core/custom', function () {
    acfViews($this->app);
    Ui::$evoUi = false;
    config(['cms.settings.aCloudflare.token' => ['file' => '']]);
    $core = $this->dir . '/www/core/';
    mkdir($core . 'custom', 0777, true);

    expect(Config::tokenFile())->toBe(Paths::core() . 'custom/acloudflare/.token')
        ->and(Config::turnstileKeysFile())->toBe(Paths::core() . 'custom/acloudflare/.turnstile.json');

    $file = $core . 'custom/acloudflare/.token';
    $tokens = new TokenStore($this->dir . '/none.env', $file, $this->dir . '/www', $core, static fn () => null);
    $this->app->instance(TokenStore::class, $tokens);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));
    $response = (new ApiController())->saveToken(acfPost('token', ['token' => ACF_TOKEN]));

    expect($html)->toContain('data-acf-form="token"')->toContain('data-acf-form="turnstile/keys"')
        ->and($response->getStatusCode())->toBe(200)
        ->and(trim((string) file_get_contents($file)))->toBe(ACF_TOKEN);
});

it('follows the manager theme, with every colour of the page in a variable', function () {
    acfViews($this->app);
    Ui::$evoUi = false;
    $render = static fn () => (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    foreach (['dark' => 'light', 'light' => 'light', 'darkness' => 'dark'] as $style => $mode) {
        $this->app->instance('ManagerTheme', new class($style) {
            public function __construct(private string $style)
            {
            }

            public function getThemeStyle(): string
            {
                return $this->style;
            }
        });

        expect(Ui::theme()['mode'])->toBe($mode)
            ->and($render())->toMatch('/<body class="acf[^>]* data-theme-mode="' . $mode . '"/');
    }

    // A fixed text or background colour is unreadable on one of the themes; only the accent buttons keep theirs.
    $css = (string) preg_replace('/body\.acf(\[[^\]]*\])? \{\s*color-scheme.*?\n        \}/s', '', (string) preg_replace('#.*<style>|</style>.*#s', '', $render()));
    preg_match_all('/^.*(?<!-)\b(?:color|background): #.*$/m', $css, $fixed);

    expect(array_values(array_filter($fixed[0], static fn ($line) => !preg_match('/acf-(primary|danger)/', $line))))->toBe([]);
});

it('checks the token on demand', function () {
    config(['cms.settings.aCloudflare.api' => ['fake_api' => true]]);

    $response = (new ApiController())->checkToken(acfPost('token/check'));
    $body = acfJson($response);

    expect($response->getStatusCode())->toBe(200)
        ->and($body['check'])->toHaveKeys(['ok', 'status', 'features', 'permissions', 'checked_at'])
        ->and($body['check'])->not->toHaveKey('fingerprint');
});

// ---------------------------------------------------------------- zones and real IP

it('saves the zone map, keeping the default when it is not posted', function () {
    $zone = str_repeat('ab', 16);

    $response = (new ApiController())->saveZones(acfPost('zones', ['zones' => ['example.com' => strtoupper($zone)]]));

    expect($response->getStatusCode())->toBe(200)
        ->and(acfJson($response)['entries'][0]['zone_id'])->toBe($zone);

    $fresh = new ZoneMap($this->zones->file(), [['key' => 'example.com', 'hosts' => ['example.com']]]);

    expect($fresh->zoneForKey('example.com'))->toBe($zone)
        ->and($fresh->zoneForHost(''))->toBe(ACF_ZONE);
});

it('lets a site inherit the default: the form posts an empty id, and a new default applies to it', function () {
    acfViews($this->app);
    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));
    $new = str_repeat('cd', 16);

    $response = (new ApiController())->saveZones(acfPost('zones', ['zones' => ['example.com' => ''], 'default' => $new]));
    $fresh = new ZoneMap($this->zones->file(), [['key' => 'example.com', 'hosts' => ['example.com']]]);

    expect($html)->toContain('name="zones[example.com]" value=""')
        ->and($html)->toContain('placeholder="' . ACF_ZONE . ' (default)"')
        ->and($response->getStatusCode())->toBe(200)
        ->and(acfJson($response)['entries'][0])->toMatchArray(['zone_id' => $new, 'explicit' => ''])
        ->and($fresh->stored()['zones'])->toBe([])
        ->and($fresh->zoneForKey('example.com'))->toBe($new);
});

it('keeps hand-written host keys the page does not list', function () {
    $extra = str_repeat('ef', 16);
    $this->zones->save(['cdn.example.com' => $extra], ACF_ZONE);

    (new ApiController())->saveZones(acfPost('zones', ['zones' => ['example.com' => ACF_ZONE]]));
    $fresh = new ZoneMap($this->zones->file(), [['key' => 'example.com', 'hosts' => ['example.com']]]);

    expect($fresh->stored()['zones'])->toBe(['cdn.example.com' => $extra, 'example.com' => ACF_ZONE]);
});

it('validates zone ids and site keys', function () {
    $controller = new ApiController();

    $badId = $controller->saveZones(acfPost('zones', ['zones' => ['example.com' => 'not-a-zone']]));
    $unknown = $controller->saveZones(acfPost('zones', ['zones' => ['evil.org' => ACF_ZONE]]));
    $badDefault = $controller->saveZones(acfPost('zones', ['zones' => [], 'default' => ['x']]));

    foreach ([$badId, $unknown, $badDefault] as $response) {
        expect($response->getStatusCode())->toBe(422);
    }

    expect((new ZoneMap($this->zones->file(), [['key' => 'example.com', 'hosts' => ['example.com']]]))->zoneForKey('example.com'))->toBe(ACF_ZONE);
});

it('finds the zones on request and says why when it cannot', function () {
    $detect = function (callable $handler) {
        $this->zones->save([]);
        $this->app->instance(ZoneDetector::class, new ZoneDetector($this->zones, $this->tokens, new Client('tok-test', $handler)));

        return (new ApiController())->detectZones(acfPost('zones/detect'));
    };

    $noToken = $detect(acfMockHandler([]));
    $this->tokens->save(ACF_TOKEN);
    $found = $detect(new FakeCloudflare());
    $saved = $this->zones->zoneForKey('example.com');
    $other = $detect(new FakeCloudflare(null, [ACF_ZONE => 'other.test']));
    $denied = $detect(new FakeCloudflare(['cache_purge']));

    expect($noToken->getStatusCode())->toBe(422)
        ->and(acfJson($found)['detect'])->toMatchArray(['found' => ['example.com' => 'example.com'], 'message' => 'Found: example.com.'])
        ->and($saved)->toBe(FakeCloudflare::ZONE_ID)
        ->and($other->getStatusCode())->toBe(422)
        ->and(acfJson($other)['message'])->toBe('No zone found for example.com. If the domain is in your Cloudflare account, the token\'s Zone Resources leave it out: edit the token there. The token can see: other.test.')
        ->and($denied->getStatusCode())->toBe(422)
        ->and(acfJson($denied)['message'])->toContain('Zone → Zone → Read')
        ->and($this->zones->zoneIds())->toBe([]);
});

it('fills an empty zone map along with the token check, and a refused list does not stop the check', function () {
    config(['cms.settings.aCloudflare.api.fake_api' => true]);
    $this->zones->save([]);

    $body = acfJson((new ApiController())->checkToken(acfPost('token/check')));

    expect($body['ok'])->toBeTrue()
        ->and($body['check']['ok'])->toBeTrue()
        ->and($body['detect']['message'])->toBe('Found: example.com.')
        ->and($this->zones->zoneForKey('example.com'))->toBe(FakeCloudflare::ZONE_ID);

    $this->zones->save([]);
    $this->app->instance(ZoneDetector::class, new ZoneDetector($this->zones, $this->tokens, new Client('tok-test', new FakeCloudflare([]))));
    $body = acfJson((new ApiController())->checkToken(acfPost('token/check')));

    expect($body['ok'])->toBeTrue()->and($body['detect'])->toBe(['found' => [], 'message' => null]);
});

it('explains the setup on every tab that needs a zone, until there is one', function () {
    acfViews($this->app);
    $render = static fn () => (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    $this->zones->save([]);
    $without = $render();
    $this->zones->save([], ACF_ZONE);
    $noToken = $render();
    $this->tokens->save(ACF_TOKEN);
    $with = $render();

    // Overview, cache rules, redirects, doctor, security, analytics.
    expect(substr_count($without, 'data-acf-setup'))->toBe(6)
        ->and(substr_count($noToken, 'data-acf-setup'))->toBe(1)
        ->and($with)->not->toContain('data-acf-setup')
        // The permission table stays.
        ->and(substr_count($with, 'data-acf-permission='))->toBe(count(TokenPermissions::ROWS))
        ->and($with)->toContain('Zone → Cache Rules → Edit');
});

it('turns the real IP override on and off', function () {
    $controller = new ApiController();

    $on = $controller->realIp(acfPost('realip', ['enabled' => '1']));
    $enabledAfterOn = EdgeSettings::enabled();
    $off = $controller->realIp(acfPost('realip', ['enabled' => '0']));

    expect($on->getStatusCode())->toBe(200)
        ->and(acfJson($on)['site']['enabled'])->toBeTrue()
        ->and($enabledAfterOn)->toBeTrue()
        ->and(acfJson($off)['site']['enabled'])->toBeFalse()
        ->and(EdgeSettings::enabled())->toBeFalse();
});

// ---------------------------------------------------------------- lang

it('has every dynamic page key in English', function () {
    $english = require dirname(__DIR__, 2) . '/lang/en/global.php';
    $keys = [
        ...array_map(static fn ($t) => 'tab_' . $t, ['overview', 'rules', 'redirects', 'doctor', 'security', 'analytics']),
        ...array_map(static fn ($p) => 'perm_' . $p, array_keys(TokenPermissions::ROWS)),
        ...array_map(static fn ($s) => 'perm_set_' . $s, [TokenPermissions::MINIMAL, TokenPermissions::FULL, TokenPermissions::EXTRA]),
        'state_yes', 'state_no', 'state_unknown',
    ];

    expect(array_values(array_diff($keys, array_keys($english))))->toBe([]);
});
