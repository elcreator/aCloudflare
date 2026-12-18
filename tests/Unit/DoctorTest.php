<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\DoctorCommand;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\TemplateScan;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Elcreator\aCloudflare\Manager\Dashboard;
use Elcreator\aCloudflare\Manager\Ui;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The settings doctor, the template scan and the origin check. Cloudflare and the site are
 * answered by MockHandlers; nothing reaches the network.
 */

/** A value each recommendation should flag, and the value its fix must send. */
const ACF_DOCTOR_CASES = [
    'ssl' => ['flexible', 'full'],
    'always_use_https' => ['off', 'on'],
    'min_tls_version' => ['1.0', '1.2'],
    'tls_1_3' => ['off', 'on'],
    'http3' => ['off', 'on'],
    '0rtt' => ['off', 'on'],
    'early_hints' => ['off', 'on'],
    'brotli' => ['off', 'on'],
    'tiered_cache' => ['off', 'on'],
    'always_online' => ['off', 'on'],
    'browser_cache_ttl' => [14400, 0],
    'rocket_loader' => ['on', 'off'],
];

/** The settings list as Cloudflare answers it, every value flagged unless overridden. */
function acfSettingsList(array $override = [], array $editable = []): array
{
    $list = [];

    foreach (ACF_DOCTOR_CASES as $key => [$bad]) {
        if ($key !== 'tiered_cache') {
            $list[] = ['id' => $key, 'value' => array_key_exists($key, $override) ? $override[$key] : $bad, 'editable' => $editable[$key] ?? true];
        }
    }

    return $list;
}

/** The two GETs of a run: the settings list, then Smart Tiered Cache. */
function acfDoctorReads(array $override = [], array $editable = []): array
{
    return [
        acfCfOk(acfSettingsList($override, $editable)),
        acfCfOk(['id' => 'tiered_cache_smart_topology_enable', 'value' => $override['tiered_cache'] ?? 'off', 'editable' => true]),
    ];
}

function acfDoctor(array $responses, ?array &$history = null): ZoneDoctor
{
    $doctor = new ZoneDoctor(new Client('tok-doctor', acfMockHandler($responses, $history)), acfEdgeZones([ACF_EZ1]), acfEdgeTokens());
    \Illuminate\Container\Container::getInstance()->instance(ZoneDoctor::class, $doctor);

    return $doctor;
}

function acfDoctorPost(string $path, array $data = []): Request
{
    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => 'csrf-doctor']);
}

function acfDoctorJson(JsonResponse $response): array
{
    return json_decode((string) $response->getContent(), true);
}

/** `$_SERVER` of a web request; `REMOTE_ADDR` 173.245.48.10 is inside Cloudflare's ranges. */
function acfDoctorServer(array $extra = []): array
{
    return $extra + ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'example.com'];
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir . '/edge');
    Ui::$evoUi = null;
    $_SESSION = ['_token' => 'csrf-doctor'];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $this->app->instance(TokenStore::class, acfEdgeTokens());
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
});

afterEach(function () {
    EdgeSettings::useDir(null);
    $_SESSION = [];
});

// ---------------------------------------------------------------- zone settings

it('covers exactly the recommendations of the card', function () {
    expect(array_keys(ZoneDoctor::RECOMMENDATIONS))->toBe(array_keys(ACF_DOCTOR_CASES))
        ->and(array_keys(ZoneDoctor::TEXTS))->toBe(array_keys(ACF_DOCTOR_CASES));
});

it('fixes a flagged setting with the table value on a click', function (string $key) {
    [$bad, $fix] = ACF_DOCTOR_CASES[$key];
    $path = ZoneDoctor::RECOMMENDATIONS[$key]['path'];
    $doctor = acfDoctor([...acfDoctorReads(), acfCfOk(['id' => basename($path), 'value' => $fix, 'editable' => true])], $history);

    $doctor->run();
    $before = collect(ZoneDoctor::report())->first()['items'];
    $result = (new ApiController())->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => $key]));
    $after = collect(collect(ZoneDoctor::report())->first()['items'])->firstWhere('key', $key);
    $patch = end($history);

    expect(collect($before)->firstWhere('key', $key)['fixable'])->toBeTrue()
        ->and(collect($before)->firstWhere('key', $key)['value'])->toBe($bad)
        ->and($result->getStatusCode())->toBe(200)
        ->and(acfDoctorJson($result)['fix']['status'])->toBe('fixed')
        ->and($patch->getMethod())->toBe('PATCH')
        ->and((string) $patch->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/' . $path)
        ->and(acfBodyOf($patch))->toBe(['value' => $fix])
        // SSL goes one step per click: Flexible -> Full, then Full -> Strict is offered.
        ->and($after['status'])->toBe($key === 'ssl' ? 'warn' : 'ok')
        ->and($after['fixable'])->toBe($key === 'ssl')
        ->and($after['value'])->toBe($fix)
        ->and(count(array_filter($history, static fn ($r) => $r->getMethod() !== 'GET')))->toBe(1);
})->with(array_keys(ACF_DOCTOR_CASES));

it('turns read-only when the token may not edit, and then offers no fix and sends nothing', function (string $key) {
    $doctor = acfDoctor([...acfDoctorReads(), acfCfError(403, 10000, 'Authentication error')], $history);

    $doctor->run();
    $first = $doctor->fix(ACF_EZ1, $key);
    $sent = count($history);
    $second = $doctor->fix(ACF_EZ1, $key);
    $report = ZoneDoctor::report()[0];

    expect($first['status'])->toBe('read_only')
        ->and($second['status'])->toBe('read_only')
        ->and(count($history))->toBe($sent)
        ->and($report['read_only'])->toBeTrue()
        ->and(collect($report['items'])->firstWhere('key', $key)['fixable'])->toBeFalse()
        ->and(collect($report['items'])->firstWhere('key', $key)['status'])->not->toBe('ok');
})->with(array_keys(ACF_DOCTOR_CASES));

it('refuses a fix without the manage permission before any request', function (string $key) {
    $doctor = acfDoctor(acfDoctorReads(), $history);
    $doctor->run();
    $sent = count($history);
    AcfTestCore::$permissions = ['acloudflare'];

    $response = (new ApiController())->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => $key]));

    expect($response->getStatusCode())->toBe(403)
        ->and(count($history))->toBe($sent)
        ->and(collect(ZoneDoctor::report(false)[0]['items'])->firstWhere('key', $key)['fixable'])->toBeFalse();
})->with(array_keys(ACF_DOCTOR_CASES));

it('only reads when checking, and passes good values without a fix', function () {
    $good = ['ssl' => 'strict', 'always_use_https' => 'on', 'min_tls_version' => '1.3', 'tls_1_3' => 'zrt', 'http3' => 'on', '0rtt' => 'on',
        'early_hints' => 'on', 'brotli' => 'on', 'tiered_cache' => 'on', 'always_online' => 'on', 'browser_cache_ttl' => 0, 'rocket_loader' => 'off'];
    $doctor = acfDoctor(acfDoctorReads($good), $history);

    $doctor->run();
    $report = ZoneDoctor::report()[0];

    expect(array_unique(array_map(static fn ($r) => $r->getMethod(), $history)))->toBe(['GET'])
        ->and(count($history))->toBe(2)
        ->and($report['problems'])->toBe(0)
        ->and(array_unique(array_column($report['items'], 'status')))->toBe(['ok'])
        ->and(array_filter(array_column($report['items'], 'fixable')))->toBe([]);
});

it('judges values: SSL one step at a time, TLS never downgraded, locked or missing settings unavailable', function () {
    expect(ZoneDoctor::evaluate('ssl', 'off')['fix'])->toBe('full')
        ->and(ZoneDoctor::evaluate('ssl', 'flexible')['status'])->toBe('bad')
        ->and(ZoneDoctor::evaluate('ssl', 'full'))->toMatchArray(['status' => 'warn', 'fix' => 'strict'])
        ->and(ZoneDoctor::evaluate('ssl', 'strict')['status'])->toBe('ok')
        ->and(ZoneDoctor::evaluate('min_tls_version', '1.3')['status'])->toBe('ok')
        ->and(ZoneDoctor::evaluate('min_tls_version', '1.1')['fix'])->toBe('1.2')
        ->and(ZoneDoctor::evaluate('tls_1_3', 'zrt')['status'])->toBe('ok')
        ->and(ZoneDoctor::evaluate('browser_cache_ttl', '0')['status'])->toBe('ok')
        ->and(ZoneDoctor::evaluate('brotli', 'off', false))->toMatchArray(['status' => 'unavailable', 'fix' => null])
        ->and(ZoneDoctor::evaluate('http3', null)['status'])->toBe('unavailable');
});

it('reports a locked setting and a missing Tiered Cache as unavailable, with no button', function () {
    $doctor = acfDoctor([acfCfOk(acfSettingsList([], ['brotli' => false])), acfCfError(404, 1003, 'Invalid or missing zone setting')]);

    $doctor->run();
    $items = collect(ZoneDoctor::report()[0]['items']);

    expect($items->firstWhere('key', 'brotli'))->toMatchArray(['status' => 'unavailable', 'fixable' => false])
        ->and($items->firstWhere('key', 'tiered_cache'))->toMatchArray(['status' => 'unavailable', 'fixable' => false])
        ->and($doctor->fix(ACF_EZ1, 'brotli')['status'])->toBe('unavailable');
});

it('keeps fixes for a setting refused by plan, and forgets zones no longer mapped', function () {
    $doctor = acfDoctor([...acfDoctorReads(), acfCfError(403, 1025, 'Not allowed for this plan'), acfCfOk(['id' => 'http3', 'value' => 'on'])]);
    $doctor->run();
    State::put(ZoneDoctor::STATE, ['zones' => ZoneDoctor::state() + [ACF_EZ2 => ['checked_at' => 'x', 'error' => null, 'can_edit' => null, 'items' => []]]]);

    $refused = $doctor->fix(ACF_EZ1, 'early_hints');
    $other = $doctor->fix(ACF_EZ1, 'http3');
    $doctor->run();

    expect($refused['status'])->toBe('failed')
        ->and($other['status'])->toBe('fixed')
        ->and(array_keys(ZoneDoctor::state()))->toBe([ACF_EZ1]);
});

it('says so when the token may not read zone settings', function () {
    acfDoctor([acfCfError(403, 10000, 'Authentication error')]);

    $response = (new ApiController())->runDoctor(acfDoctorPost('doctor/run'));
    $zone = acfDoctorJson($response)['zones'][0];

    expect($response->getStatusCode())->toBe(200)
        ->and($zone['error'])->toContain('Zone Settings')
        ->and($zone['items'])->toBe([]);
});

it('refuses unknown keys, unmapped zones and zones never checked', function () {
    $doctor = acfDoctor([]);
    $controller = new ApiController();

    $unknown = $controller->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => 'settings/../../dns_records']));
    $unmapped = $controller->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ2, 'key' => 'http3']));
    $unchecked = $controller->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => 'http3']));

    expect($unknown->getStatusCode())->toBe(422)
        ->and($unmapped->getStatusCode())->toBe(422)
        ->and(acfDoctorJson($unmapped)['errors'])->toHaveKey('zone')
        ->and($unchecked->getStatusCode())->toBe(422)
        ->and(acfDoctorJson($unchecked)['errors']['key'])->toBe('Check the zone settings first.')
        ->and(fn () => $doctor->fix(ACF_EZ1, 'nope'))->toThrow(InvalidArgumentException::class);
});

it('works end to end against the fake API', function () {
    $doctor = new ZoneDoctor(new Client('tok', new FakeCloudflare()), acfEdgeZones([FakeCloudflare::ZONE_ID]), acfEdgeTokens());

    $doctor->run();
    $fixed = $doctor->fix(FakeCloudflare::ZONE_ID, 'always_use_https');
    $items = collect(ZoneDoctor::report()[0]['items']);

    expect($fixed['status'])->toBe('fixed')
        ->and($items->firstWhere('key', 'always_use_https')['status'])->toBe('ok')
        ->and($items->firstWhere('key', 'ssl')['fix'])->toBe('strict')
        ->and($items->firstWhere('key', 'tiered_cache')['status'])->toBe('warn');
});

it('reports and fixes from the command, fixing only with --fix and --zone', function () {
    acfDoctor([...acfDoctorReads(), acfCfOk(['id' => 'http3', 'value' => 'on'])], $history);
    $this->app->console = true;

    $report = new DoctorCommand();
    $report->setLaravel($this->app);
    $reportCode = $report->run(new ArrayInput([]), $reportOut = new BufferedOutput());
    $readsOnly = array_unique(array_map(static fn ($r) => $r->getMethod(), $history));

    $noZone = new DoctorCommand();
    $noZone->setLaravel($this->app);
    $noZoneCode = $noZone->run(new ArrayInput(['--fix' => 'http3']), new BufferedOutput());

    $fix = new DoctorCommand();
    $fix->setLaravel($this->app);
    $fixCode = $fix->run(new ArrayInput(['--fix' => 'http3', '--zone' => ACF_EZ1]), $fixOut = new BufferedOutput());

    expect($reportCode)->toBe(0)
        ->and($reportOut->fetch())->toContain('Zone ' . ACF_EZ1)->toContain('--fix=http3')->toContain('site URL console workers')
        ->and($readsOnly)->toBe(['GET'])
        ->and($noZoneCode)->toBe(1)
        ->and($fixCode)->toBe(0)
        ->and($fixOut->fetch())->toContain('http3: fixed')
        ->and(State::get(OriginCheck::CLI_STATE))->toHaveKey('url');
});

// ---------------------------------------------------------------- another allowed value

it('sets another allowed value after a fix, and offers the recommendation back', function () {
    $doctor = acfDoctor([...acfDoctorReads(['browser_cache_ttl' => 0]), acfCfOk(['id' => 'browser_cache_ttl', 'value' => 14400, 'editable' => true])], $history);
    $doctor->run();
    $before = collect(ZoneDoctor::report()[0]['items'])->firstWhere('key', 'browser_cache_ttl');

    $result = (new ApiController())->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => 'browser_cache_ttl', 'value' => '14400']));
    $after = collect(ZoneDoctor::report()[0]['items'])->firstWhere('key', 'browser_cache_ttl');

    expect($before['status'])->toBe('ok')
        ->and($before['fixable'])->toBeFalse()
        ->and($before['options'])->toHaveKey(14400)
        ->and($before['options'][0])->toBe('Respect existing headers')
        ->and($before['value_label'])->toBe('Respect existing headers')
        ->and($result->getStatusCode())->toBe(200)
        ->and(acfDoctorJson($result)['fix']['status'])->toBe('fixed')
        ->and(acfBodyOf(end($history)))->toBe(['value' => 14400])
        ->and($after['value_label'])->toBe('4 h')
        ->and($after['fixable'])->toBeTrue()
        ->and($after['fix_label'])->toBe('Respect existing headers');
});

it('switches an on/off setting back off and sends nothing for the current value', function () {
    $doctor = acfDoctor([...acfDoctorReads(['http3' => 'on']), acfCfOk(['id' => 'http3', 'value' => 'off', 'editable' => true])], $history);
    $doctor->run();
    $reads = count($history);

    $same = $doctor->fix(ACF_EZ1, 'http3', 'on');
    $off = $doctor->fix(ACF_EZ1, 'http3', 'off');

    expect($same['status'])->toBe('unchanged')
        ->and($off['status'])->toBe('fixed')
        ->and($off['item']['value'])->toBe('off')
        ->and(count($history))->toBe($reads + 1)
        ->and(acfBodyOf(end($history)))->toBe(['value' => 'off']);
});

it('refuses a value outside the allowed list before any request', function (string $key, mixed $value) {
    $doctor = acfDoctor(acfDoctorReads(), $history);
    $doctor->run();
    $sent = count($history);

    $response = (new ApiController())->fixSetting(acfDoctorPost('doctor/fix', ['zone' => ACF_EZ1, 'key' => $key, 'value' => $value]));

    expect($response->getStatusCode())->toBe(422)
        ->and(acfDoctorJson($response)['errors']['value'])->toBe('That value is not one this setting accepts.')
        ->and(count($history))->toBe($sent);
})->with([
    ['browser_cache_ttl', '999'],
    ['browser_cache_ttl', '-1'],
    ['ssl', 'evil'],
    ['http3', 'settings/../../dns_records'],
    ['min_tls_version', '1.4'],
]);

it('offers the value list only to someone who may change the setting', function () {
    $doctor = acfDoctor([...acfDoctorReads(['browser_cache_ttl' => 0]), acfCfError(403, 10000, 'Authentication error')]);
    $doctor->run();

    $manager = collect(ZoneDoctor::report(true)[0]['items'])->firstWhere('key', 'browser_cache_ttl');
    $viewer = collect(ZoneDoctor::report(false)[0]['items'])->firstWhere('key', 'browser_cache_ttl');
    $doctor->fix(ACF_EZ1, 'always_use_https');
    $readOnly = collect(ZoneDoctor::report(true)[0]['items'])->firstWhere('key', 'browser_cache_ttl');

    expect($manager['options'])->toHaveCount(count(ZoneDoctor::OPTIONS['browser_cache_ttl']))
        ->and($viewer['options'])->toBe([])
        ->and($readOnly['options'])->toBe([]);
});

it('labels Browser Cache TTL values in time units', function () {
    expect(ZoneDoctor::label('browser_cache_ttl', 0))->toBe('Respect existing headers')
        ->and(ZoneDoctor::label('browser_cache_ttl', 30))->toBe('30 s')
        ->and(ZoneDoctor::label('browser_cache_ttl', 1800))->toBe('30 min')
        ->and(ZoneDoctor::label('browser_cache_ttl', 14400))->toBe('4 h')
        ->and(ZoneDoctor::label('browser_cache_ttl', 31536000))->toBe('365 d')
        ->and(ZoneDoctor::label('min_tls_version', '1.2'))->toBe('1.2')
        ->and(ZoneDoctor::label('ssl', null))->toBe('-')
        ->and(ZoneDoctor::option('browser_cache_ttl', '7200'))->toBe(7200)
        ->and(ZoneDoctor::option('browser_cache_ttl', ['7200']))->toBeNull();
});

it('shows a value selector on the Doctor tab for managers, also for a setting that is OK', function () {
    acfDoctor(acfDoctorReads(['browser_cache_ttl' => 0]))->run();
    acfViews($this->app);
    $page = static fn () => (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    $manager = $page();
    AcfTestCore::$permissions = ['acloudflare'];
    $viewer = $page();

    expect($manager)->toContain('data-acf-doctor-set="browser_cache_ttl"')
        ->and($manager)->toMatch('/<option value="0"\s+selected>Respect existing headers<\/option>/')
        ->and($manager)->toContain('<option value="14400" >4 h</option>')
        ->and($manager)->toContain('data-acf-doctor-set="ssl" data-acf-confirm=')
        ->and($viewer)->not->toContain('data-acf-doctor-set=');
});

it('sets an allowed value from the command with --value', function () {
    acfDoctor([...acfDoctorReads(), acfCfOk(['id' => 'browser_cache_ttl', 'value' => 7200])], $history);
    $this->app->console = true;

    $set = new DoctorCommand();
    $set->setLaravel($this->app);
    $code = $set->run(new ArrayInput(['--fix' => 'browser_cache_ttl', '--zone' => ACF_EZ1, '--value' => '7200']), $out = new BufferedOutput());

    $bad = new DoctorCommand();
    $bad->setLaravel($this->app);
    $badCode = $bad->run(new ArrayInput(['--fix' => 'browser_cache_ttl', '--zone' => ACF_EZ1, '--value' => '5']), $badOut = new BufferedOutput());

    expect($code)->toBe(0)
        ->and($out->fetch())->toContain('browser_cache_ttl: fixed')
        ->and(acfBodyOf(end($history)))->toBe(['value' => 7200])
        ->and($badCode)->toBe(1)
        ->and($badOut->fetch())->toContain('not one this setting accepts')->toContain('7200');
});

// ---------------------------------------------------------------- template scan

it('lists documents whose templates, chunks or snippets make output per visitor', function () {
    Capsule::table('site_snippets')->insert([
        ['name' => 'GoLogin', 'snippet' => 'if (!$x) { evo()->sendRedirect("/login"); }'],
        ['name' => 'Menu', 'snippet' => 'return "menu";'],
    ]);
    Capsule::table('site_htmlsnippets')->insert([
        ['name' => 'form', 'snippet' => '<input name="_token" value="[(csrf)]">{{inner}}'],
        ['name' => 'inner', 'snippet' => '<?php echo csrf_token(); ?>'],
        ['name' => 'footer', 'snippet' => '[[Menu]]'],
    ]);
    Capsule::table('site_templates')->insert([
        ['id' => 1, 'templatename' => 'Clean', 'templatealias' => '', 'content' => '<body>[[Menu]] {{footer}}</body>'],
        ['id' => 2, 'templatename' => 'Cart', 'templatealias' => '', 'content' => '<body>[!Cart!]</body>'],
        ['id' => 3, 'templatename' => 'Contact', 'templatealias' => '', 'content' => '<body>{{form}}</body>'],
        ['id' => 4, 'templatename' => 'Account', 'templatealias' => 'account', 'content' => ''],
        ['id' => 5, 'templatename' => 'Gate', 'templatealias' => '', 'content' => '[[GoLogin]]'],
    ]);
    $docs = [
        [1, 1, 'Home', 1, 'text/html', 1, ''],
        [2, 2, 'Cart', 1, 'text/html', 1, ''],
        [3, 2, 'Cart JSON', 1, 'application/json', 1, ''],
        [4, 2, 'Cart draft', 0, 'text/html', 1, ''],
        [5, 2, 'Uncacheable', 1, 'text/html', 0, ''],
        [6, 3, 'Contact', 1, 'text/html', 1, ''],
        [7, 4, 'Account', 1, 'text/html', 1, ''],
        [8, 5, 'Members', 1, 'text/html', 1, ''],
        [9, 1, 'News', 1, 'text/html', 1, 'Latest: [!LatestNews? &limit=`3`!]'],
    ];

    foreach ($docs as [$id, $template, $title, $published, $type, $cacheable, $content]) {
        Capsule::table('site_content')->insert(['id' => $id, 'parent' => 0, 'alias' => 'd' . $id, 'template' => $template, 'pagetitle' => $title,
            'published' => $published, 'contentType' => $type, 'cacheable' => $cacheable, 'content' => $content]);
    }

    AcfTestCore::$urls = [2 => 'https://example.com/cart', 9 => 'https://example.com/news'];
    $scan = (new TemplateScan(static fn ($row) => $row->templatealias === 'account' ? '@csrf <form>' : ''))->scan();
    $templates = collect($scan['templates'])->keyBy('id');

    expect($templates->keys()->all())->toBe([2, 3, 4, 5])
        ->and($templates[2]['reasons'])->toBe([['reason' => 'uncached', 'via' => 'template [!Cart!]']])
        ->and($templates[2]['documents'])->toBe(1)
        ->and($templates[2]['sample'])->toBe([['id' => 2, 'title' => 'Cart', 'url' => '/cart']])
        ->and(array_column($templates[3]['reasons'], 'reason'))->toBe(['csrf'])
        ->and($templates[3]['reasons'][0]['via'])->toBe('chunk:inner')
        ->and($templates[4]['reasons'])->toBe([['reason' => 'csrf', 'via' => 'view']])
        ->and($templates[5]['reasons'])->toBe([['reason' => 'redirect', 'via' => 'template GoLogin']])
        ->and($scan['documents'])->toBe([[
            'reasons' => [['reason' => 'uncached', 'via' => 'content [!LatestNews!]']],
            'documents' => 1,
            'sample' => [['id' => 9, 'title' => 'News', 'url' => '/news']],
        ]])
        ->and($scan['total'])->toBe(5);
});

it('stores a scan run from the page and shows it on the Doctor tab', function () {
    Capsule::table('site_templates')->insert(['id' => 2, 'templatename' => 'Cart', 'templatealias' => '', 'content' => '[!Cart!]']);
    Capsule::table('site_content')->insert(['id' => 2, 'parent' => 0, 'alias' => 'cart', 'template' => 2, 'pagetitle' => 'Cart']);

    $response = (new ApiController())->scanTemplates(acfDoctorPost('doctor/scan'));
    acfViews($this->app);
    $html = (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect($response->getStatusCode())->toBe(200)
        ->and(State::get(Dashboard::TEMPLATE_SCAN)['total'])->toBe(1)
        ->and($html)->toContain('data-acf-templates')
        ->and($html)->toContain('?a=16&amp;id=2" target="_blank" rel="noopener">#2</a> Cart')
        ->and($html)->toContain('?a=27&amp;id=2" target="_blank" rel="noopener">2</a>')
        ->and($html)->toContain('Uncached snippet')
        ->and($html)->not->toContain('data-acf-csrf-advice');
});

it('advises serving the CSRF token by script when a cacheable page prints one', function () {
    Capsule::table('site_templates')->insert(['id' => 3, 'templatename' => 'Contact', 'templatealias' => '', 'content' => '<form>@csrf</form>']);
    Capsule::table('site_content')->insert(['id' => 6, 'parent' => 0, 'alias' => 'contact', 'template' => 3, 'pagetitle' => 'Contact']);
    acfDoctor(acfDoctorReads(), $history);
    $this->app->console = true;

    (new ApiController())->scanTemplates(acfDoctorPost('doctor/scan'));
    acfViews($this->app);
    $html = (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    $command = new DoctorCommand();
    $command->setLaravel($this->app);
    $command->run(new ArrayInput(['--scan' => true]), $out = new BufferedOutput());

    expect(TemplateScan::found(State::get(Dashboard::TEMPLATE_SCAN), 'csrf'))->toBeTrue()
        ->and(TemplateScan::found(State::get(Dashboard::TEMPLATE_SCAN), 'redirect'))->toBeFalse()
        ->and(TemplateScan::found(null, 'csrf'))->toBeFalse()
        ->and($html)->toContain('data-acf-csrf-advice')
        ->and($html)->toContain('serve the token by script')
        ->and($out->fetch())->toContain('csrf in template')->toContain('serve the token by script');
});

it('folds a snippet found in a template and its chunks into one row, and pages into a count with a sample', function () {
    Capsule::table('site_snippets')->insert(['name' => 'mfkMember', 'snippet' => 'evo()->sendRedirect("/login");']);
    Capsule::table('site_htmlsnippets')->insert([
        ['name' => 'headCommon', 'snippet' => '[!mfkMember!]'],
        ['name' => 'search', 'snippet' => '[!mfkMember!]'],
    ]);
    Capsule::table('site_templates')->insert(['id' => 4, 'templatename' => 'Category', 'templatealias' => '', 'content' => '[!mfkMember!] {{headCommon}} {{search}} <form>@csrf</form>']);

    // Pages outside the template that call the snippet themselves: a count and a sample, never a row each.
    for ($id = 10; $id < 40; $id++) {
        Capsule::table('site_content')->insert(['id' => $id, 'parent' => 0, 'alias' => 'p' . $id, 'template' => 1, 'pagetitle' => 'P' . $id, 'content' => '[!mfkMember!]']);
    }

    $scan = (new TemplateScan(null, 3))->scan();
    $groups = TemplateScan::groups($scan['templates'][0]['reasons']);

    expect($groups)->toBe([
        ['name' => 'mfkMember', 'reasons' => ['uncached', 'redirect'], 'where' => ['template', 'chunk:headCommon', 'chunk:search']],
        ['name' => '', 'reasons' => ['csrf'], 'where' => ['template']],
    ])
        ->and($scan['documents'])->toHaveCount(1)
        ->and($scan['documents'][0]['documents'])->toBe(30)
        ->and($scan['documents'][0]['sample'])->toHaveCount(3)
        ->and($scan['total'])->toBe(30);

    State::put(Dashboard::TEMPLATE_SCAN, $scan);
    acfViews($this->app);
    $html = (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect(substr_count($html, '<code>mfkMember</code>'))->toBe(2)
        ->and($html)->toContain('and 27 more')
        ->and($html)->toContain('<code>chunk:headCommon</code>')
        ->and($html)->toContain('<th>Snippet</th>');
});

it('still renders a scan stored before the grouping', function () {
    State::put(Dashboard::TEMPLATE_SCAN, ['templates' => [], 'total' => 1, 'checked_at' => 'x', 'documents' => [
        ['id' => 9, 'title' => 'News', 'url' => '/news', 'reasons' => [['reason' => 'uncached', 'via' => 'content [!LatestNews!]']]],
    ]]);
    acfViews($this->app);
    $html = (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect($html)->toContain('Document 9')->toContain('<code>LatestNews</code>')->toContain('<code>/news</code>');
});

// ---------------------------------------------------------------- origin check

it('suggests the real visitor IP for Cloudflare peers and reports core throttling only when shared addresses break it', function () {
    $cfPeer = acfDoctorServer(['REMOTE_ADDR' => '173.245.48.10', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']);
    $byKey = static fn (array $items) => collect($items)->keyBy('key');

    $off = $byKey((new OriginCheck($cfPeer, null, null, false))->local());

    config(['cms.auth.pipeline' => ['*' => ['\\EvolutionCMS\\Auth\\Pipes\\EnsureNotThrottled']]]);
    $shared = $byKey((new OriginCheck($cfPeer, null, null, false))->local());

    $throttledNginx = $byKey((new OriginCheck(acfDoctorServer(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']), null, null, false))->local());

    config(['cms.auth.pipeline' => []]);
    $nginx = $byKey((new OriginCheck(acfDoctorServer(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_CF_CONNECTING_IP' => '198.51.100.7']), null, null, false))->local());

    EdgeSettings::setEnabled(true);
    $applied = $byKey((new OriginCheck(acfDoctorServer(['REMOTE_ADDR' => '198.51.100.7', 'CF_PEER_ADDR' => '173.245.48.10', 'FRANKENPHP_WORKER' => '1']), null, null, false))->local());

    $notApplied = $byKey((new OriginCheck($cfPeer, null, null, false))->local());
    EdgeSettings::setEnabled(false);

    expect($off['realip']['status'])->toBe('warn')
        ->and($notApplied['realip']['status'])->toBe('bad')
        // Whether to throttle logins is the site's choice: nothing is said unless Cloudflare breaks it.
        ->and($off->has('throttle'))->toBeFalse()
        ->and($shared['throttle']['status'])->toBe('bad')
        ->and($throttledNginx->has('throttle'))->toBeFalse()
        ->and($nginx['realip']['status'])->toBe('ok')
        ->and($nginx->has('throttle'))->toBeFalse()
        ->and($applied['realip']['status'])->toBe('ok')
        ->and($applied['worker']['status'])->toBe('warn');
});

it('judges the site URL console workers use', function () {
    $check = new OriginCheck(acfDoctorServer(), null, null, false);
    $item = static fn () => collect($check->local())->firstWhere('key', 'site_url');

    $unknown = $item();
    State::put(OriginCheck::CLI_STATE, ['url' => 'http://localhost/', 'at' => 'x']);
    $local = $item();
    State::put(OriginCheck::CLI_STATE, ['url' => 'http://example.com/', 'at' => 'x']);
    $http = $item();
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $pinned = $item();

    expect($unknown['status'])->toBe('unknown')
        ->and($local['status'])->toBe('bad')
        ->and($local['text'])->toContain('EVO_SITE_URL')
        ->and($http['status'])->toBe('warn')
        ->and($pinned['status'])->toBe('ok');
});

it('fetches the site through the edge without the token and reports cookies, mixed content, https and www', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $home = new \GuzzleHttp\Psr7\Response(200, ['cf-ray' => 'abc-AMS', 'cf-cache-status' => 'DYNAMIC', 'Set-Cookie' => ['evo_session=1; path=/']],
        '<img src="http://cdn.example.net/a.png"><link rel="stylesheet" href="http://example.com/s.css"><a href="http://ok.example">x</a>');
    $http = new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/']);
    $check = new OriginCheck(acfDoctorServer(), acfMockHandler([$home, $http], $history), static fn (string $host) => false, false, static fn () => ['local' => [], 'dns' => []]);

    $this->app->instance(OriginCheck::class, $check);
    $result = (new ApiController())->checkOrigin(acfDoctorPost('doctor/origin'));
    $items = collect(acfDoctorJson($result)['origin']['items'])->keyBy('key');

    expect($items['proxied']['status'])->toBe('ok')
        ->and($items['cookie']['status'])->toBe('warn')
        ->and($items['cookie']['text'])->toContain('evo_session')
        ->and($items['mixed']['status'])->toBe('warn')
        ->and($items['mixed']['text'])->toContain('2 resources')
        ->and($items['https']['status'])->toBe('ok')
        ->and($items['www']['status'])->toBe('warn')
        ->and($items['www']['text'])->toContain('www.example.com')
        ->and($items['not_checked']['status'])->toBe('info')
        ->and(count($history))->toBe(2)
        ->and((string) $history[0]->getUri())->toBe('https://example.com/')
        ->and($history[0]->hasHeader('Authorization'))->toBeFalse()
        ->and(OriginCheck::stored()['items'])->toHaveCount(count($items));
});

it('gives no all-clear from a redirect or challenge answer', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $home = new \GuzzleHttp\Psr7\Response(301, ['cf-ray' => 'abc', 'Location' => 'https://www.example.com/']);
    $check = new OriginCheck(acfDoctorServer(), acfMockHandler([$home, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])]), static fn () => true, false, static fn () => ['local' => [], 'dns' => []]);

    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['home']['status'])->toBe('warn')
        ->and($items['home']['text'])->toContain('https://www.example.com/')
        ->and($items->has('cookie'))->toBeFalse()
        ->and($items->has('mixed'))->toBeFalse();
});

/** A handler that answers in turn and records each request's options (the pinned address travels there). */
function acfRouteHandler(array $answers, ?array &$options): callable
{
    $options = [];

    return static function (\Psr\Http\Message\RequestInterface $request, array $sent) use (&$answers, &$options) {
        $options[] = $sent;
        $answer = array_shift($answers);

        return $answer instanceof \Throwable
            ? \GuzzleHttp\Promise\Create::rejectionFor($answer)
            : \GuzzleHttp\Promise\Create::promiseFor($answer);
    };
}

it('asks Cloudflare directly when this server resolves the site name to the origin itself', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $originCert = new \GuzzleHttp\Exception\RequestException(
        'cURL error 60: SSL certificate problem: unable to get local issuer certificate',
        new \GuzzleHttp\Psr7\Request('GET', 'https://example.com/'),
    );
    $edge = new \GuzzleHttp\Psr7\Response(200, ['cf-ray' => 'abc-VIE', 'cf-cache-status' => 'HIT'], '<html></html>');
    $redirect = new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/']);
    $addresses = static fn () => ['local' => ['10.0.0.5'], 'dns' => ['2606:4700:3030::6815:239a', '104.21.35.154']];
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, $edge, $redirect], $sent), static fn () => true, false, $addresses);

    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['route']['status'])->toBe('info')
        ->and($items['route']['text'])->toContain('10.0.0.5')->toContain('104.21.35.154')
        ->and($items['proxied']['status'])->toBe('ok')
        ->and($items->has('fetch'))->toBeFalse()
        ->and($sent[0])->not->toHaveKey('curl')
        ->and($sent[1]['curl'][CURLOPT_RESOLVE])->toBe(['example.com:443:104.21.35.154', 'example.com:80:104.21.35.154'])
        // The plain-http check goes through Cloudflare too.
        ->and($sent[2]['curl'][CURLOPT_RESOLVE][1])->toBe('example.com:80:104.21.35.154');
});

it('says the checks describe the origin when it cannot pin the Cloudflare address (no cURL)', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $originCert = new \GuzzleHttp\Exception\RequestException('cURL error 60: SSL certificate problem', new \GuzzleHttp\Psr7\Request('GET', 'https://example.com/'));
    OriginCheck::$pinnable = false;

    try {
        $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
            static fn () => ['local' => ['10.0.0.5'], 'dns' => ['104.21.35.154']]);
        $items = collect($check->network()['items'])->keyBy('key');
    } finally {
        OriginCheck::$pinnable = null;
    }

    expect($items['route']['status'])->toBe('info')
        ->and($items['route']['text'])->toContain('curl extension')
        ->and($items['fetch']['status'])->toBe('unknown')
        ->and($sent)->toHaveCount(2)
        ->and($sent[1])->not->toHaveKey('curl');
});

it('pins the site URL port as well, since cURL matches host and port', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com:8443/']);
    $originCert = new \GuzzleHttp\Exception\RequestException('cURL error 60: SSL certificate problem', new \GuzzleHttp\Psr7\Request('GET', 'https://example.com:8443/'));
    $edge = new \GuzzleHttp\Psr7\Response(200, ['cf-ray' => 'abc'], '<html></html>');
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, $edge, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
        static fn () => ['local' => ['10.0.0.5'], 'dns' => ['104.21.35.154']]);

    $check->network();

    expect($sent[1]['curl'][CURLOPT_RESOLVE])->toBe(['example.com:8443:104.21.35.154', 'example.com:80:104.21.35.154']);
});

it('names an unproxied record, and an origin certificate it cannot verify, without a raw failure', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'https://example.com/']);
    $originCert = new \GuzzleHttp\Exception\RequestException('cURL error 60: SSL certificate problem', new \GuzzleHttp\Psr7\Request('GET', 'https://example.com/'));
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
        static fn () => ['local' => ['203.0.113.5'], 'dns' => ['203.0.113.5']]);

    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['route']['status'])->toBe('bad')
        ->and($items['route']['text'])->toContain('orange cloud')
        ->and($items['fetch']['status'])->toBe('unknown')
        ->and($items['fetch']['text'])->toContain('Origin CA')
        ->and($sent)->toHaveCount(2)
        ->and($sent[1])->not->toHaveKey('curl');

    // A Cloudflare answer next to the origin's still lets visitors past the edge: no retry, no all-clear.
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
        static fn () => ['local' => ['10.0.0.5'], 'dns' => ['104.21.35.154', '203.0.113.5']]);
    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['route']['status'])->toBe('bad')
        ->and($items['route']['text'])->toContain('203.0.113.5')->not->toContain('104.21.35.154')
        ->and($sent)->toHaveCount(2);

    // The same mix behind an answer that did come through Cloudflare: other visitors may still get the origin.
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([new \GuzzleHttp\Psr7\Response(200, ['cf-ray' => 'abc'], '<html></html>'), new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
        static fn () => ['local' => ['104.21.35.154'], 'dns' => ['104.21.35.154', '203.0.113.5']]);
    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['route']['status'])->toBe('bad')
        ->and($items['proxied']['status'])->toBe('ok');

    // Through Cloudflare (or nowhere known): a failure stays a failure.
    $check = new OriginCheck(acfDoctorServer(), acfRouteHandler([$originCert, new \GuzzleHttp\Psr7\Response(301, ['Location' => 'https://example.com/'])], $sent), static fn () => true, false,
        static fn () => ['local' => ['104.21.35.154'], 'dns' => ['104.21.35.154']]);
    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['fetch']['status'])->toBe('bad')
        ->and($items->has('route'))->toBeFalse();
});

it('does not fetch a local site URL', function () {
    config(['cms.settings.aCloudflare.purge.site_url' => 'http://localhost/']);
    $check = new OriginCheck(acfDoctorServer(), acfMockHandler([], $history), static fn () => true, false);

    $items = collect($check->network()['items'])->keyBy('key');

    expect($items['fetch']['status'])->toBe('unknown')
        ->and($history)->toBe([]);
});

// ---------------------------------------------------------------- page and texts

it('shows the report on the Doctor tab with fix buttons only for managers and a read-only notice', function () {
    $doctor = acfDoctor([...acfDoctorReads(['http3' => 'on']), acfCfError(403, 10000, 'Authentication error')]);
    $doctor->run();
    acfViews($this->app);
    $page = static fn () => (string) (new PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    $manager = $page();
    AcfTestCore::$permissions = ['acloudflare'];
    $viewer = $page();
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $doctor->fix(ACF_EZ1, 'always_use_https');
    $readOnly = $page();

    expect($manager)->toContain('data-acf-doctor-zone="' . ACF_EZ1 . '"')
        ->and($manager)->toContain('data-acf-post="doctor/fix"')
        ->and($manager)->toContain('&quot;key&quot;:&quot;always_use_https&quot;')
        ->and($manager)->not->toContain('&quot;key&quot;:&quot;http3&quot;')
        ->and($manager)->toContain('Rocket Loader')
        ->and($manager)->toContain('data-acf-post="doctor/run"')
        ->and($viewer)->not->toContain('data-acf-post="doctor/fix"')
        ->and($viewer)->toContain('Always Use HTTPS')
        ->and($readOnly)->toContain('data-acf-read-only')
        ->and($readOnly)->not->toContain('data-acf-post="doctor/fix"');
});

it('builds the page data without any Cloudflare or site request', function () {
    $this->app->instance(Client::HANDLER, acfMockHandler([], $cf));
    $this->app->instance(OriginCheck::HANDLER, acfMockHandler([], $site));

    $status = (new ApiController())->status(Request::create('/status'));

    expect($status->getStatusCode())->toBe(200)
        ->and(acfDoctorJson($status))->toHaveKey('doctor')
        ->and($cf)->toBe([])
        ->and($site)->toBe([]);
});

it('has an English text for every doctor and origin key, literal or built', function () {
    $english = require dirname(__DIR__, 2) . '/lang/en/global.php';
    $source = '';

    foreach (glob(dirname(__DIR__, 2) . '/src/Doctor/*.php') as $file) {
        $source .= file_get_contents($file);
    }

    preg_match_all("/'((?:doctor|origin)_[a-z0-9_]+)'/", $source, $literal);
    $built = [
        ...array_map(static fn ($s) => 'doctor_status_' . $s, ['ok', 'warn', 'bad', 'info', 'unknown', 'unavailable']),
        ...array_map(static fn ($r) => 'doctor_reason_' . $r, ['uncached', 'csrf', 'redirect']),
        ...array_map(static fn ($r) => 'doctor_invalid_' . $r, ['key', 'zone', 'unchecked']),
    ];
    // 'origin_pull' is a Cloudflare SSL value, not a text.
    $keys = array_diff(array_unique([...$literal[1], ...$built]), ['origin_pull']);

    expect(array_values(array_diff($keys, array_keys($english))))->toBe([])
        ->and(count($literal[1]))->toBeGreaterThan(40);
});
