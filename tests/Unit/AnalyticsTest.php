<?php

use Elcreator\aCloudflare\Analytics\Format;
use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Analytics\PathGroups;
use Elcreator\aCloudflare\Analytics\WebAnalytics;
use Elcreator\aCloudflare\Analytics\Widget;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Http\Controllers\PageController;
use Elcreator\aCloudflare\Manager\Dashboard;
use Elcreator\aCloudflare\Manager\Ui;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Elcreator\aCloudflare\aCloudflareServiceProvider;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GraphQL Analytics, the dashboard widget, edgeStats, the Analytics tab and the Web Analytics
 * toggle. Cloudflare is answered by MockHandlers (or FakeCloudflare); nothing reaches the network.
 */

/** 2026-12-10 12:30 UTC: a fixed clock for the stored figures. */
const ACF_AN_NOW = 1796905800;

const ACF_AN_CSRF = 'csrf-analytics-0123456789';

/** aAnalytics' signals binding with the methods the Analytics tab reads. */
final class AcfAnalyticsSignals
{
    /** @var list<array{string, string, ?string}> */
    public array $calls = [];

    public function __construct(public ?int $pageviews = 300, public ?array $vitals = null)
    {
    }

    public function contractVersion(): int
    {
        return 1;
    }

    public function humanPageviews(DateTimeInterface $from, DateTimeInterface $to, ?string $host): ?int
    {
        $this->calls[] = [$from->format(DATE_ATOM), $to->format(DATE_ATOM), $host];

        return $this->pageviews;
    }

    public function vitalsSummary(?int $docId = null): ?array
    {
        return $this->vitals;
    }
}

/** One hourly/daily GraphQL group. */
function acfAnGroup(array $dimensions, int $requests, int $cached, int $bytes = 0, int $cachedBytes = 0, int $threats = 0, int $views = 0): array
{
    return ['dimensions' => $dimensions, 'sum' => ['requests' => $requests, 'cachedRequests' => $cached, 'bytes' => $bytes, 'cachedBytes' => $cachedBytes, 'threats' => $threats, 'pageViews' => $views]];
}

function acfGql(array $data): GuzzleHttp\Psr7\Response
{
    return new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['data' => $data, 'errors' => null]));
}

function acfGqlError(string $message, string $code = 'authz'): GuzzleHttp\Psr7\Response
{
    return new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['data' => null, 'errors' => [['message' => $message, 'extensions' => ['code' => $code]]]]));
}

/** The totals answer: two hours today, a day 10 days ago (only in 30d) and today. */
function acfAnTotals(): GuzzleHttp\Psr7\Response
{
    return acfGql(['viewer' => ['zones' => [[
        'hours' => [
            acfAnGroup(['datetime' => '2026-12-10T11:00:00Z'], 100, 60, 1000, 700, 2, 30),
            acfAnGroup(['datetime' => '2026-12-10T12:00:00Z'], 100, 80, 1000, 900, 1, 20),
        ],
        'days' => [
            acfAnGroup(['date' => '2026-11-30'], 1000, 500, 10000, 6000, 10, 300),
            acfAnGroup(['date' => '2026-12-10'], 200, 140, 2000, 1600, 3, 50),
        ],
    ]]]]);
}

function acfAnPaths(): GuzzleHttp\Psr7\Response
{
    $rows = [];

    foreach ([['/', 'hit', 90], ['/', 'miss', 10], ['/blog/', 'hit', 30], ['/blog', 'dynamic', 10], ['/blog/post', 'stale', 5], ['/blog/post', 'bypass', 15], ['/assets/a.css?v=2', 'hit', 50]] as [$path, $status, $count]) {
        $rows[] = ['count' => $count, 'dimensions' => ['clientRequestPath' => $path, 'cacheStatus' => $status]];
    }

    return acfGql(['viewer' => ['zones' => [['paths' => $rows]]]]);
}

function acfAnGraphQl(array $responses, ?array &$history = null): GraphQl
{
    $graphql = new GraphQl(
        new Client('tok-analytics', acfMockHandler($responses, $history)),
        test()->zones,
        test()->tokens,
        new PathGroups(['/blog'], ['css', 'js']),
        static fn () => ACF_AN_NOW,
    );
    test()->app->instance(GraphQl::class, $graphql);

    return $graphql;
}

/** The core's own merge of OnManagerWelcomeHome answers (manager/views/page/2.blade.php). */
function acfCoreWidgets(array $widgets, array $answers): array
{
    $newwidgets = [];

    foreach ($answers as $widget) {
        $newwidgets = array_merge($newwidgets, unserialize($widget, ['allowed_classes' => false]));
    }

    return count($newwidgets) > 0 ? $newwidgets : $widgets;
}

function acfCoreWidgetSet(): array
{
    return [
        'welcome' => ['menuindex' => '10', 'id' => 'welcome', 'cols' => 'col-sm-12', 'icon' => 'tabler-home', 'title' => '[%welcome_title%]', 'body' => 'core', 'hide' => '0'],
        'onlineinfo' => ['menuindex' => '20', 'id' => 'onlineinfo', 'cols' => 'col-lg-6', 'icon' => 'tabler-users', 'title' => '[%onlineusers_title%]', 'body' => '[+OnlineInfo+]', 'hide' => '0'],
    ];
}

/** Fire the event as the core's invokeEvent does and collect non-null answers. */
function acfFireWelcome(Illuminate\Events\Dispatcher $events, array $widgets): array
{
    $out = $events->dispatch(Widget::EVENT, [['widgets' => $widgets]]);

    return array_values(array_filter(is_array($out) ? $out : [], static fn ($r) => $r !== null));
}

function acfAnPost(string $path, array $data = []): Request
{
    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => ACF_AN_CSRF]);
}

function acfAnJson(JsonResponse $response): array
{
    return json_decode((string) $response->getContent(), true);
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir . '/edge');
    Ui::$evoUi = null;
    $_SESSION = ['_token' => ACF_AN_CSRF];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $this->tokens = acfEdgeTokens('tok-analytics');
    $this->zones = acfEdgeZones([ACF_EZ1]);
    $this->app->instance(TokenStore::class, $this->tokens);
    $this->app->instance(ZoneMap::class, $this->zones);
});

afterEach(function () {
    EdgeSettings::useDir(null);
    Ui::$evoUi = null;
    $_SESSION = [];
});

// ---------------------------------------------------------------- GraphQL

it('fetches totals per period and the cache ratio by path group, and stores them', function () {
    $graphql = acfAnGraphQl([acfAnTotals(), acfAnPaths()], $history);

    expect($graphql->refresh())->toBe([['zone' => ACF_EZ1, 'status' => 'ok', 'error' => null]]);

    $totals = acfBodyOf($history[0]);
    $paths = acfBodyOf($history[1]);
    $entry = GraphQl::stored()[ACF_EZ1];

    expect($history)->toHaveCount(2)
        ->and((string) $history[0]->getUri())->toEndWith('/graphql')
        ->and($totals['query'])->toContain('httpRequests1hGroups')->toContain('httpRequests1dGroups')
        ->and($totals['variables'])->toBe(['zone' => ACF_EZ1, 'since' => '2026-12-09T13:00:00Z', 'until' => '2026-12-10T13:00:00Z', 'dateFrom' => '2026-11-11', 'dateTo' => '2026-12-10'])
        ->and($paths['query'])->toContain('httpRequestsAdaptiveGroups')
        ->and($paths['variables']['limit'])->toBe(1000)
        ->and($entry['periods']['24h'])->toMatchArray(['requests' => 200, 'cached_requests' => 140, 'uncached_requests' => 60, 'cached_bytes' => 1600, 'threats' => 3, 'cache_ratio' => 0.7, 'bandwidth_ratio' => 0.8])
        ->and($entry['periods']['7d']['requests'])->toBe(200)
        ->and($entry['periods']['30d'])->toMatchArray(['requests' => 1200, 'cached_requests' => 640, 'threats' => 13, 'page_views' => 350])
        ->and($entry['groups']['items']['home'])->toBe(['requests' => 100, 'cached' => 90, 'ratio' => 0.9])
        ->and($entry['groups']['items']['listings'])->toBe(['requests' => 40, 'cached' => 30, 'ratio' => 0.75])
        ->and($entry['groups']['items']['documents'])->toBe(['requests' => 20, 'cached' => 5, 'ratio' => 0.25])
        ->and($entry['groups']['items']['assets'])->toEqual(['requests' => 50, 'cached' => 50, 'ratio' => 1])
        ->and($entry['groups']['items']['other']['ratio'])->toBeNull()
        ->and($entry['denied'])->toBeFalse();
});

it('marks the zone denied only when the totals query is refused', function () {
    // Refused, and the token probe's query is refused too: no Analytics.
    $graphql = acfAnGraphQl([acfGqlError('not authorized for that account'), acfGqlError('not authorized for that account')], $history);

    expect($graphql->refresh()[0]['status'])->toBe('denied')
        ->and(GraphQl::denied())->toBeTrue()
        ->and($history)->toHaveCount(2)
        ->and(acfBodyOf($history[1])['query'])->toContain('zoneTag }');

    // An authz-like refusal of a dataset while the zone is readable: an error, not a denial.
    $graphql = acfAnGraphQl([acfGqlError('not authorized to access httpRequests1hGroups'), acfGql(['viewer' => ['zones' => [['zoneTag' => ACF_EZ1]]]])]);

    expect($graphql->refresh(null, true)[0]['status'])->toBe('failed')
        ->and(GraphQl::denied())->toBeFalse();

    // A refusal of the path dataset leaves the totals and does not deny.
    $graphql = acfAnGraphQl([acfAnTotals(), acfGqlError('not authorized to access httpRequestsAdaptiveGroups')]);

    expect($graphql->refresh(null, true)[0]['status'])->toBe('ok')
        ->and(GraphQl::denied())->toBeFalse()
        ->and(GraphQl::stored()[ACF_EZ1]['groups'])->toMatchArray(['rows' => 0, 'items' => []])
        ->and(GraphQl::stored()[ACF_EZ1]['groups']['error'])->toContain('httpRequestsAdaptiveGroups');
});

it('serves fresh figures from the store and retries a failure only after a fifth of the TTL', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    $graphql = acfAnGraphQl([], $history);

    expect($graphql->stale())->toBeFalse()
        ->and($graphql->refresh()[0]['status'])->toBe('fresh')
        ->and($history)->toBe([]);

    State::put(GraphQl::STATE, ['zones' => [ACF_EZ1 => ['fetched_at' => ACF_AN_NOW - 120, 'error' => 'HTTP 502', 'denied' => false]]]);
    expect($graphql->stale())->toBeFalse();

    State::put(GraphQl::STATE, ['zones' => [ACF_EZ1 => ['fetched_at' => ACF_AN_NOW - 200, 'error' => 'HTTP 502', 'denied' => false]]]);
    expect($graphql->stale())->toBeTrue();

    State::put(GraphQl::STATE, ['zones' => [ACF_EZ1 => ['fetched_at' => ACF_AN_NOW - 200, 'error' => 'no', 'denied' => true]]]);
    expect($graphql->stale())->toBeFalse();
});

it('keeps the last good figures when a fetch fails, and shows the error', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    $graphql = acfAnGraphQl([new GuzzleHttp\Psr7\Response(502, [], 'Bad gateway')]);

    expect($graphql->refresh(null, true)[0]['status'])->toBe('failed');

    $entry = GraphQl::stored()[ACF_EZ1];
    $body = unserialize((new Widget($graphql, $this->zones, $this->tokens))->handle([]))[Widget::KEY]['body'];

    expect($entry['periods']['24h']['requests'])->toBe(200)
        ->and($entry['groups']['items']['home']['requests'])->toBe(100)
        ->and($entry['error'])->toContain('502')
        ->and($body)->toContain('200')->toContain('text-danger');

    // Nothing stored yet and the fetch fails: the empty state says so.
    State::forget(GraphQl::STATE);
    acfAnGraphQl([new GuzzleHttp\Psr7\Response(502, [], 'Bad gateway')])->refresh();

    expect(unserialize((new Widget(acfAnGraphQl([]), $this->zones, $this->tokens))->handle([]))[Widget::KEY]['body'])
        ->toContain('did not answer')->toContain('502');
});

it('classifies paths into groups', function (string $path, string $group) {
    expect((new PathGroups(['/catalog/', 'https://example.com/news'], ['css', 'webp']))->classify($path))->toBe($group);
})->with([
    ['/', 'home'],
    ['', 'home'],
    ['/?utm_source=x', 'home'],
    ['/catalog', 'listings'],
    ['/catalog/', 'listings'],
    ['/news', 'listings'],
    ['/catalog/item', 'documents'],
    ['/img/a.WEBP', 'assets'],
    ['/site.css?v=1', 'assets'],
    ['/manager/index.php', 'other'],
    ['/cdn-cgi/rum', 'other'],
]);

it('reads listing paths from published parents of published children', function () {
    Capsule::table('site_content')->insert([
        ['id' => 1, 'parent' => 0, 'alias' => 'blog', 'published' => 1],
        ['id' => 2, 'parent' => 1, 'alias' => 'post', 'published' => 1],
        ['id' => 3, 'parent' => 0, 'alias' => 'drafts', 'published' => 1],
        ['id' => 4, 'parent' => 3, 'alias' => 'draft', 'published' => 0],
    ]);
    AcfTestCore::$urls = [1 => 'https://example.com/blog/', 3 => 'https://example.com/drafts/'];

    expect(PathGroups::listingPaths())->toBe(['/blog/']);
});

it('works end to end against FakeCloudflare', function () {
    $graphql = new GraphQl(new Client('tok', new FakeCloudflare(null, [ACF_EZ1 => 'example.com'])), $this->zones, $this->tokens, new PathGroups(['/blog'], ['css', 'webp']), static fn () => ACF_AN_NOW);
    $graphql->refresh();
    $entry = GraphQl::stored()[ACF_EZ1];

    expect($entry['error'])->toBeNull()
        ->and($entry['hourly'])->toHaveCount(24)
        ->and($entry['daily'])->toHaveCount(30)
        ->and($entry['periods']['30d']['requests'])->toBeGreaterThan($entry['periods']['7d']['requests'])
        ->and($entry['groups']['items']['assets']['ratio'])->toBeGreaterThan(0.9);

    // The token probe still answers as before.
    $denied = new GraphQl(new Client('tok', new FakeCloudflare(['zone_read'], [ACF_EZ1 => 'example.com'])), $this->zones, $this->tokens, null, static fn () => ACF_AN_NOW);
    expect($denied->refresh(null, true)[0]['status'])->toBe('denied');
});

// ---------------------------------------------------------------- widget

it('keeps the core widgets and those of other plugins when adding its own', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    acfAnGraphQl([], $history);
    $events = $this->app->make('events');
    (new Widget(null, $this->zones, $this->tokens))->register($events);
    $events->listen(Widget::EVENT, static fn ($p) => serialize($p['widgets'] + ['other' => ['menuindex' => '60', 'id' => 'other', 'title' => 'x', 'body' => 'y', 'hide' => '0']]));

    $merged = acfCoreWidgets(acfCoreWidgetSet(), acfFireWelcome($events, acfCoreWidgetSet()));

    expect(array_keys($merged))->toEqualCanonicalizing(['welcome', 'onlineinfo', Widget::KEY, 'other'])
        ->and($merged['welcome'])->toBe(acfCoreWidgetSet()['welcome'])
        ->and($merged[Widget::KEY]['body'])->toContain('<table')->toContain('70%')->toContain('1.6 KB')
        ->and($merged[Widget::KEY]['title'])->toBe('Cloudflare edge traffic')
        ->and($history)->toBe([]);
});

it('gives the widget an icon the manager draws: Tabler class on 3.6, Font Awesome on 3.5', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    acfAnGraphQl([], $history);

    expect(Widget::icon(true))->toBe('evo-icon-cloud')
        ->and(Widget::icon(false))->toBe('fa fa-cloud')
        // No manager-icons.css in the test tree: a 3.5 manager.
        ->and((new Widget(null, $this->zones, $this->tokens))->widgets()[Widget::KEY]['icon'])->toBe('fa fa-cloud');
});

it('hides the widget without the acloudflare permission, leaving the core set alone', function () {
    AcfTestCore::$permissions = [];
    $events = $this->app->make('events');
    (new Widget(acfAnGraphQl([], $history), $this->zones, $this->tokens))->register($events);

    $answers = acfFireWelcome($events, acfCoreWidgetSet());

    expect($answers)->toBe([])
        ->and(acfCoreWidgets(acfCoreWidgetSet(), $answers))->toBe(acfCoreWidgetSet())
        ->and(AcfTestCore::$deferred)->toBe([])
        ->and($history)->toBe([]);
});

it('hides the widget when the token lacks Analytics', function (string $how) {
    if ($how === 'token check') {
        State::put(TokenCheck::STATE_KEY, ['ok' => true, 'fingerprint' => $this->tokens->fingerprint(), 'checked_at' => time(), 'permissions' => ['analytics' => false], 'features' => ['analytics' => false]]);
    } else {
        State::put(GraphQl::STATE, ['zones' => [ACF_EZ1 => ['fetched_at' => ACF_AN_NOW, 'error' => 'not authorized', 'denied' => true]]]);
    }

    $widget = new Widget(acfAnGraphQl([]), $this->zones, $this->tokens);

    expect($widget->visible())->toBeFalse()
        ->and($widget->handle(['widgets' => acfCoreWidgetSet()]))->toBeNull();
})->with(['token check', 'refused query']);

it('renders from the store and fetches only after the response', function () {
    $graphql = acfAnGraphQl([acfAnTotals(), acfAnPaths()], $history);
    $answer = (new Widget($graphql, $this->zones, $this->tokens))->handle(['widgets' => acfCoreWidgetSet()]);
    $ours = unserialize($answer)[Widget::KEY];

    expect($ours['body'])->toContain('No figures yet')
        ->and($history)->toBe([])
        ->and(AcfTestCore::$deferred)->toHaveCount(1);

    // A second page view while the first refresh is pending schedules nothing.
    (new Widget($graphql, $this->zones, $this->tokens))->handle(['widgets' => []]);
    expect(AcfTestCore::$deferred)->toHaveCount(1);

    AcfTestCore::runDeferred();

    expect($history)->toHaveCount(2)
        ->and(GraphQl::stored()[ACF_EZ1]['periods']['24h']['requests'])->toBe(200)
        ->and(unserialize((new Widget($graphql, $this->zones, $this->tokens))->handle([]))[Widget::KEY]['body'])->toContain('200');
});

it('escapes every value of the widget body, CMS tags included', function () {
    State::put(GraphQl::STATE, ['zones' => [ACF_EZ1 => [
        'fetched_at' => ACF_AN_NOW, 'error' => '[[Snippet]] {{chunk}} <b>x</b> `y` [!z!]', 'denied' => false,
        'periods' => ['24h' => GraphQl::sum([]), '7d' => GraphQl::sum([]), '30d' => GraphQl::sum([])],
    ]]]);

    $body = unserialize((new Widget(acfAnGraphQl([]), $this->zones, $this->tokens))->handle([]))[Widget::KEY]['body'];

    expect($body)->not->toContain('[[')->not->toContain('{{')->not->toContain('<b>')->not->toContain('`')->not->toContain('[!')
        ->toContain('&#91;&#91;Snippet&#93;&#93;')->toContain('&lt;b&gt;')
        ->and(preg_match('/[\[\]{}`]/', $body))->toBe(0)
        ->and(Widget::esc('[x]{y}<i>`'))->toBe('&#91;x&#93;&#123;y&#125;&lt;i&gt;&#96;');
});

it('registers the widget listener from the provider', function () {
    AcfTestCore::$config = [];
    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->make('events')->hasListeners(Widget::EVENT))->toBeTrue();
});

// ---------------------------------------------------------------- edgeStats

it('answers edgeStats from GraphQL in the backend, then from the cache', function () {
    $responses = [acfGql(['viewer' => ['zones' => [['rows' => [acfAnGroup([], 300, 210, 3000, 2400, 4, 90)]]]]])];
    $graphql = new GraphQl(new Client('tok', acfMockHandler($responses, $history)), $this->zones, $this->tokens, null, static fn () => ACF_AN_NOW);
    $edge = new EdgeService([], null, $this->zones, null, $graphql, true);
    $from = new DateTimeImmutable('2026-12-09 12:10:00 UTC');
    $to = new DateTimeImmutable('2026-12-10 12:20:00 UTC');

    $stats = $edge->edgeStats($from, $to, 'www.example.com');

    expect($stats)->toMatchArray(['host' => 'www.example.com', 'zones' => [ACF_EZ1], 'requests' => 300, 'cached_requests' => 210, 'page_views' => 90, 'cache_ratio' => 0.7, 'dataset' => 'hourly', 'source' => 'cloudflare'])
        ->and(acfBodyOf($history[0])['variables'])->toBe(['zone' => ACF_EZ1, 'since' => '2026-12-09T12:00:00Z', 'until' => '2026-12-10T13:00:00Z'])
        ->and(acfBodyOf($history[0])['query'])->toContain('httpRequests1hGroups');

    // Same range, front end: answered from the cache, no new call.
    $front = new EdgeService([], null, $this->zones, null, new GraphQl(new Client('tok', acfMockHandler([], $none)), $this->zones, $this->tokens, null, static fn () => ACF_AN_NOW), false);

    expect($front->edgeStats($from, $to, 'example.com')['requests'])->toBe(300)
        ->and($none)->toBe([])
        ->and($front->edgeStats($from->modify('-1 day'), $to, 'example.com'))->toBeNull();
});

it('uses daily rows for long ranges and never throws', function () {
    $responses = [acfGql(['viewer' => ['zones' => [['rows' => [acfAnGroup([], 5000, 4000), acfAnGroup([], 1000, 500)]]]]]), acfGqlError('boom', 'internal')];
    $edge = new EdgeService([], null, $this->zones, null, new GraphQl(new Client('tok', acfMockHandler($responses, $history)), $this->zones, $this->tokens, null, static fn () => ACF_AN_NOW), true);

    $stats = $edge->edgeStats(new DateTimeImmutable('2026-11-10 08:00 UTC'), new DateTimeImmutable('2026-12-10 08:00 UTC'), null);

    expect($stats)->toMatchArray(['requests' => 6000, 'cached_requests' => 4500, 'dataset' => 'daily', 'host' => null])
        ->and(acfBodyOf($history[0])['variables'])->toBe(['zone' => ACF_EZ1, 'dateFrom' => '2026-11-10', 'dateTo' => '2026-12-10'])
        ->and($edge->edgeStats(new DateTimeImmutable('2026-10-01 UTC'), new DateTimeImmutable('2026-10-20 UTC'), null))->toBeNull()
        ->and(acfBodyOf($history[1])['variables'])->toBe(['zone' => ACF_EZ1, 'dateFrom' => '2026-10-01', 'dateTo' => '2026-10-19'])
        ->and($edge->edgeStats(new DateTimeImmutable('2026-10-20 UTC'), new DateTimeImmutable('2026-10-01 UTC'), null))->toBeNull();
});

// ---------------------------------------------------------------- Analytics tab

it('builds the tab from the store with purges as annotations and humans from aAnalytics', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    Capsule::table(Purger::TABLE)->insert([
        ['host' => 'example.com', 'reason' => 'document', 'status' => 'done', 'everything' => 0, 'created_at' => '2026-11-30 10:00:00'],
        ['host' => 'example.com', 'reason' => 'layout', 'status' => 'done', 'everything' => 1, 'created_at' => '2026-11-30 11:00:00'],
        ['host' => 'example.com', 'reason' => 'document', 'status' => 'failed', 'everything' => 0, 'created_at' => '2026-12-10 10:00:00'],
    ]);
    $signals = new AcfAnalyticsSignals(30, ['lcp' => 2100]);
    $this->app->instance(Signals::BINDING, $signals);

    $data = Dashboard::analytics($this->zones, ACF_AN_NOW);

    expect($data['has_data'])->toBeTrue()
        ->and($data['periods']['30d']['requests'])->toBe(1200)
        ->and(array_column($data['daily'], 'date'))->toBe(['2026-11-30', '2026-12-10'])
        ->and($data['daily'][0]['purges'])->toBe(['count' => 2, 'everything' => true])
        ->and($data['daily'][0]['width'])->toBe(100.0)
        ->and($data['daily'][1]['purges'])->toBeNull()
        ->and($data['groups']['items']['home']['ratio'])->toBe(0.9)
        ->and($data['comparison']['24h'])->toBe(['human' => 30, 'page_views' => 50, 'requests' => 200, 'bot_share' => 0.4])
        ->and($signals->calls)->toHaveCount(3)
        // Whole local days ending today, as aAnalytics counts them (ACF_AN_NOW = 2026-12-10 12:30 UTC).
        ->and(array_column($signals->calls, 0))->toBe(['2026-12-10T00:00:00+00:00', '2026-12-04T00:00:00+00:00', '2026-11-11T00:00:00+00:00'])
        ->and(array_unique(array_column($signals->calls, 1)))->toBe(['2026-12-10T12:30:00+00:00'])
        ->and($data['rum']['vitals'])->toBeTrue();

    acfViews($this->app);
    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect($html)->toContain('data-acf-analytics-totals')
        ->toContain('data-acf-group="listings"')
        ->toContain('data-acf-analytics-humans')
        ->toContain('data-acf-one-beacon')
        ->toContain('Keep only one beacon');
});

it('shows no humans section or beacon hint without aAnalytics, and the page makes no API call', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()])->refresh();
    acfAnGraphQl([], $history);
    acfViews($this->app);

    $html = (new PageController())->index(Request::create('https://site.test/manager/modules/abc'));

    expect(Dashboard::analytics($this->zones, ACF_AN_NOW)['comparison'])->toBeNull()
        ->and($html)->toContain('data-acf-analytics-totals')
        ->not->toContain('data-acf-analytics-humans')
        ->not->toContain('data-acf-one-beacon')
        ->and($history)->toBe([]);
});

it('refreshes from the page only with acloudflare_manage', function () {
    acfAnGraphQl([acfAnTotals(), acfAnPaths()], $history);

    AcfTestCore::$permissions = ['acloudflare'];
    $refused = (new ApiController())->refreshAnalytics(acfAnPost('analytics/refresh'));

    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $ok = (new ApiController())->refreshAnalytics(acfAnPost('analytics/refresh'));

    expect($refused->getStatusCode())->toBe(403)
        ->and($ok->getStatusCode())->toBe(200)
        ->and(acfAnJson($ok)['zones'][0]['status'])->toBe('ok')
        ->and(acfAnJson($ok)['analytics']['periods']['24h']['requests'])->toBe(200)
        ->and($history)->toHaveCount(2);
});

// ---------------------------------------------------------------- Web Analytics

it('turns the Web Analytics beacon on and off for a zone', function () {
    $zone = acfCfOk(['id' => ACF_EZ1, 'account' => ['id' => 'acc1']]);
    $responses = [
        $zone, acfCfOk([]), acfCfOk(['site_tag' => 'tag1', 'auto_install' => true]),
        $zone, acfCfOk([['site_tag' => 'tag1', 'ruleset' => ['zone_tag' => ACF_EZ1]]]), acfCfOk(['site_tag' => 'tag1', 'auto_install' => false]),
    ];
    $web = new WebAnalytics(new Client('tok', acfMockHandler($responses, $history)), $this->zones, $this->tokens);

    $on = $web->toggle(ACF_EZ1, true);
    $off = $web->toggle(ACF_EZ1, false);

    expect($on)->toMatchArray(['status' => 'enabled', 'enabled' => true])
        ->and($history[2]->getMethod())->toBe('POST')
        ->and((string) $history[2]->getUri())->toEndWith('accounts/acc1/rum/site_info')
        ->and(acfBodyOf($history[2]))->toBe(['zone_tag' => ACF_EZ1, 'auto_install' => true])
        ->and($off)->toMatchArray(['status' => 'disabled', 'enabled' => false])
        ->and($history[5]->getMethod())->toBe('PUT')
        ->and((string) $history[5]->getUri())->toEndWith('accounts/acc1/rum/site_info/tag1')
        ->and(acfBodyOf($history[5]))->toBe(['zone_tag' => ACF_EZ1, 'auto_install' => false])
        ->and(WebAnalytics::stored()[ACF_EZ1])->toMatchArray(['enabled' => false, 'site_tag' => 'tag1', 'read_only' => false]);

    expect(fn () => $web->toggle(ACF_EZ2, true))->toThrow(InvalidArgumentException::class);
});

it('remembers a refused toggle as read-only, through the page endpoint', function () {
    $responses = [acfCfOk(['id' => ACF_EZ1, 'account' => ['id' => 'acc1']]), acfCfError(403, 10000, 'Authentication error')];
    $this->app->instance(WebAnalytics::class, new WebAnalytics(new Client('tok', acfMockHandler($responses)), $this->zones, $this->tokens));
    $this->app->instance(Signals::BINDING, new AcfAnalyticsSignals(null, ['lcp' => 1]));

    $bad = (new ApiController())->webAnalytics(acfAnPost('analytics/rum', ['zone' => ACF_EZ1, 'enabled' => 'maybe']));
    $response = (new ApiController())->webAnalytics(acfAnPost('analytics/rum', ['zone' => ACF_EZ1, 'enabled' => '1']));

    expect($bad->getStatusCode())->toBe(422)
        ->and(acfAnJson($response)['rum'])->toMatchArray(['status' => 'read_only', 'enabled' => null, 'vitals' => true])
        ->and(WebAnalytics::stored()[ACF_EZ1]['read_only'])->toBeTrue();

    acfViews($this->app);
    expect((new PageController())->index(Request::create('https://site.test/manager/modules/abc')))->toContain('The token may not change Web Analytics.');
});

it('toggles the beacon against FakeCloudflare', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $web = new WebAnalytics(new Client('tok', $fake), $this->zones, $this->tokens);

    expect($web->toggle(ACF_EZ1, true)['status'])->toBe('enabled')
        ->and($web->toggle(ACF_EZ1, false)['status'])->toBe('disabled')
        ->and($fake->rumSites)->toHaveCount(1)
        ->and(array_values($fake->rumSites)[0]['auto_install'])->toBeFalse();
});

// ---------------------------------------------------------------- formatting and lang

it('formats counts, shares and bytes', function () {
    expect(Format::count(1234567))->toBe('1 234 567')
        ->and(Format::percent(0.7))->toBe('70%')
        ->and(Format::percent(0.12345))->toBe('12.3%')
        ->and(Format::percent(null))->toBe('-')
        ->and(Format::bytes(512))->toBe('512 B')
        ->and(Format::bytes(1536))->toBe('1.5 KB')
        ->and(Format::bytes(3 * 1024 ** 3))->toBe('3.0 GB');
});

it('has every dynamic analytics key in English', function () {
    $english = require dirname(__DIR__, 2) . '/lang/en/global.php';
    $keys = [
        ...array_map(static fn ($p) => 'analytics_period_' . $p, array_keys(GraphQl::PERIODS)),
        ...array_map(static fn ($g) => 'analytics_group_' . $g, PathGroups::GROUPS),
        'analytics_rum_on', 'analytics_rum_off', 'analytics_rum_unknown', 'analytics_rum_enable', 'analytics_rum_disable',
        'analytics_purges_count', 'analytics_purges_everything', 'widget_loading', 'widget_failed',
    ];

    expect(array_values(array_diff($keys, array_keys($english))))->toBe([]);
});
