<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\RulesCommand;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Manager\Dashboard;
use Elcreator\aCloudflare\Mcp\Operations;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Rules\Adapters;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Rules\Languages;
use Elcreator\aCloudflare\Rules\Overrides;
use Elcreator\aCloudflare\Rules\PathPlan;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Rules\RuleSyncJob;
use Elcreator\aCloudflare\Security\WafTemplates;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Http\Request;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** A RuleSync on mock responses with no package installed and no documents, bound in the container. */
function acfRuleSync(array $responses, ?array &$history = null, array $zones = [ACF_EZ1], ?Closure $docs = null, ?Closure $exists = null, ?callable $handler = null): RuleSync
{
    $client = new Client('tok-rules', $handler ?? acfMockHandler($responses, $history));
    $sync = new RuleSync(
        $client,
        acfEdgeZones($zones),
        new BypassRegistry(new Adapters($exists ?? static fn () => false), $docs ?? static fn () => []),
        null,
        acfEdgeTokens(),
    );
    \Illuminate\Container\Container::getInstance()->instance(RuleSync::class, $sync);

    return $sync;
}

function acfRulesPost(string $path, array $data = []): Request
{
    return Request::create('https://site.test/manager/modules/abc/' . $path, 'POST', $data, [], [], ['HTTP_X_CSRF_TOKEN' => 'csrf-rules']);
}

function acfRuleset(array $rules, string $id = 'rs1'): array
{
    return ['id' => $id, 'phase' => CacheRuleBuilder::PHASE, 'kind' => 'zone', 'rules' => $rules];
}

/** A person's rule in the same phase: must never appear in a request. */
const ACF_HUMAN_RULE = ['id' => 'human1', 'ref' => 'human1', 'description' => 'my rule', 'expression' => '(http.request.uri.path eq "/x")', 'action' => 'set_cache_settings', 'action_parameters' => ['cache' => false], 'enabled' => true];

beforeEach(function () {
    $this->app = acfReset();
    Jobs::register(RuleSync::JOB, RuleSyncJob::class);
    $_SESSION = ['_token' => 'csrf-rules'];
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    // The request rule alone; the response rule for cacheable=0 pages has its own tests.
    config(['cms.settings.aCloudflare.rules.uncached_header' => false]);
});

afterEach(function () {
    $_SESSION = [];
});

// ---------------------------------------------------------------- registry + builder

it('builds the expression from the core, marketing, adapters, listeners and the user list, not from Evo\'s cacheable flag', function () {
    BypassRegistry::saveUser(['paths' => ['/account/*'], 'cookies' => ['shop_cart'], 'query_params' => ['ref']]);
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn ($payload) => [
        'source' => 'aFina',
        'paths' => ['afina/webhooks/*'],
        'cookies' => [],
        'query_params' => [],
        'zone' => $payload['zone'],
    ]);

    $sync = acfRuleSync([], $history, [ACF_EZ1], static fn () => ['/ads.txt', '/api/form.json'], static fn ($class) => $class === ZoneMap::SMULTISITE);
    $plan = $sync->preview()[0];
    $expression = $plan['expression'];

    expect($plan['zone'])->toBe(ACF_EZ1)
        ->and($plan['hosts'])->toBe(['example.com', 'shop.example.org', 'www.example.com', 'www.shop.example.org'])
        ->and($expression)->toStartWith('(http.request.method in {"GET" "PURGE"} and http.host in {"example.com" "shop.example.org" "www.example.com" "www.shop.example.org"} and not (')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/manager/")')->toContain('"/manager"')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/install/")')
        ->and($expression)->toContain('http.cookie contains "evo_session"')
        ->and($expression)->toContain('http.cookie contains "modx_remember_manager"')
        ->and($expression)->toContain('http.request.uri.query contains "utm_"')
        ->and($expression)->toContain('http.request.uri.query contains "gclid="')
        ->and($expression)->toContain('http.request.uri.path in {"/_ms-run" "/_ms-run-logout" "/_ms-run-logout/" "/_ms-run/" "/_ms-sso" "/_ms-sso-logout" "/_ms-sso-logout/" "/_ms-sso/" "/install" "/manager"}')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/afina/webhooks/")')
        ->and($expression)->not->toContain('/ads.txt')
        ->and($expression)->not->toContain('/api/form.json')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/account/")')
        ->and($expression)->toContain('http.cookie contains "shop_cart"')
        ->and($expression)->toContain('http.request.uri.query contains "ref="')
        ->and($plan['length'])->toBe(strlen($expression))
        ->and(array_keys($plan['sources']))->toBe(['core', 'marketing', 'sMultisite', 'event:aFina', 'user'])
        ->and($plan['mode'])->toBe('deny')
        ->and($plan['too_long'])->toBeFalse()
        ->and(array_column($sync->registry()->suggestions(), 'path'))->toBe(['/ads.txt', '/api/form.json'])
        ->and($history)->toBe([]);

    $rule = $plan['rules'][0];

    expect($rule['ref'])->toBe(CacheRuleBuilder::REF_HTML)
        ->and($rule['action'])->toBe('set_cache_settings')
        ->and($rule['action_parameters'])->toBe([
            'cache' => true,
            'edge_ttl' => ['mode' => 'override_origin', 'default' => 7200],
            'browser_ttl' => ['mode' => CacheRuleBuilder::BROWSER_BYPASS],
        ])
        ->and(count($plan['rules']))->toBe(1);
});

it('drops entries that could break out of the expression or are not valid for their kind', function () {
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => [
        'paths' => ['/ok', '/bad") or (true', "/new\nline", '/mid*dle', '/', 42],
        'cookies' => ['good_cookie', 'bad cookie', 'quote"d'],
        'query_params' => ['fine', 'x=1', 'pre_*'],
    ]);

    $merged = (new BypassRegistry(new Adapters(static fn () => false), static fn () => []))->collect();

    expect($merged['sources']['event:0'])->toBe(['paths' => ['/ok', '/ok/'], 'cookies' => ['good_cookie'], 'query_params' => ['fine', 'pre_*']])
        ->and(BypassRegistry::normalize('paths', 'https://example.com/hook/x'))->toBe('/hook/x')
        ->and(BypassRegistry::normalize('paths', 'asocialauth/*'))->toBe('/asocialauth/*')
        ->and(CacheRuleBuilder::quote('a"b\\c'))->toBe('"a\\"b\\\\c"');
});

it('excludes a package endpoint with and without a trailing slash, but not files, covered paths, the person\'s list or a path kept cached', function () {
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => [
        'source' => 'pkg',
        'paths' => ['/pkg/callback', '/pkg/done/', '/pkg/e.js', '/hook', '/hook/*', '/kept'],
    ]);
    BypassRegistry::saveUser(['paths' => ['/cart'], 'cookies' => [], 'query_params' => []]);
    Overrides::put(['cache' => ['/kept'], 'cookies' => [], 'query_params' => []]);

    $collected = (new BypassRegistry(new Adapters(static fn () => false), static fn () => []))->collect();

    expect($collected['sources']['event:pkg']['paths'])->toBe(['/hook', '/hook/*', '/kept', '/pkg/callback', '/pkg/callback/', '/pkg/done/', '/pkg/e.js'])
        ->and($collected['paths'])->toContain('/pkg/callback/')->toContain('/cart')
        ->and($collected['paths'])->not->toContain('/cart/')
        ->and($collected['paths'])->not->toContain('/manager/')
        ->and($collected['paths'])->not->toContain('/kept');
});

it('suggests documents that are not text/html or not cacheable, and lists published pages without weblinks', function () {
    Capsule::table('site_content')->insert([
        ['id' => 1, 'parent' => 0, 'alias' => 'index', 'pagetitle' => 'Home', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 1, 'type' => 'document'],
        ['id' => 2, 'parent' => 0, 'alias' => 'ads.txt', 'pagetitle' => 'Ads', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/plain', 'cacheable' => 1, 'type' => 'document'],
        ['id' => 3, 'parent' => 0, 'alias' => 'form', 'pagetitle' => 'Form', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 0, 'type' => 'document'],
        ['id' => 4, 'parent' => 0, 'alias' => 'feed', 'pagetitle' => 'Feed', 'published' => 0, 'deleted' => 0, 'contentType' => 'application/json', 'cacheable' => 1, 'type' => 'document'],
        ['id' => 5, 'parent' => 0, 'alias' => 'out', 'pagetitle' => 'Out', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 1, 'type' => 'reference'],
    ]);
    AcfTestCore::$urls = [1 => 'https://example.com/', 2 => 'https://example.com/ads.txt', 3 => 'https://example.com/form/', 5 => 'https://example.com/out/'];

    $registry = new BypassRegistry(new Adapters(static fn () => false));
    $merged = $registry->collect();

    expect($merged['sources'])->not->toHaveKey('documents')
        ->and($merged['paths'])->toBe(['/install', '/install/*', '/manager', '/manager/*'])
        ->and($registry->suggestions())->toBe([
            ['path' => '/ads.txt', 'id' => 2, 'title' => 'Ads', 'reason' => 'not_html'],
            ['path' => '/form/', 'id' => 3, 'title' => 'Form', 'reason' => 'evo_uncached'],
        ])
        ->and($registry->pageCount())->toBe(3)
        ->and($registry->pagePaths(10))->toBe(['/', '/ads.txt', '/form/'])
        ->and((new BypassRegistry(new Adapters(static fn () => false)))->pagePaths(2))->toBe([]);
});

/** A stand-in for the sLang service: only the methods the reader calls. */
function acfFakeSLang(string $front, string $default, bool $inUrl, array $map = []): object
{
    return new class ($front, $default, $inUrl, $map) {
        public function __construct(private string $front, private string $default, private bool $inUrl, private array $map)
        {
        }

        public function langFront(): array
        {
            return explode(',', $this->front);
        }

        public function langDefault(): string
        {
            return $this->default;
        }

        public function defaultInUrl(): bool
        {
            return $this->inUrl;
        }

        public function langSegment(string $locale): string
        {
            return $this->map[$locale] ?? $locale;
        }
    };
}

it('lists page paths under every sLang language, following the default-language URL mode', function () {
    $bare = Languages::detect(null, static fn () => acfFakeSLang('sk, en', 'sk', false));
    $shown = Languages::detect(null, static fn () => acfFakeSLang('sk,en', 'sk', true));
    $mapped = new Languages(['sk' => 'sk', 'en' => 'english', 'uk' => 'ua'], 'sk', false);
    $subdir = new Languages(['sk' => 'sk', 'en' => 'en'], 'sk', false, '/shop');

    expect($bare->expand(['/cart/', '/checkout/', '/scommerce/*']))->toBe(['/cart/', '/en/cart/', '/checkout/', '/en/checkout/', '/scommerce/*', '/en/scommerce/*'])
        // A path already under a language is stripped first: never /en/en/.
        ->and($bare->variants('/en/cart/'))->toBe(['/en/cart/', '/cart/'])
        // Without the default in URLs, /sk/ is not a language prefix but a page alias.
        ->and($bare->variants('/sk/page/'))->toBe(['/sk/page/', '/en/sk/page/'])
        ->and($shown->variants('/sk/cart/'))->toBe(['/sk/cart/', '/en/cart/'])
        ->and($shown->variants('/cart'))->toBe(['/cart', '/sk/cart', '/en/cart'])
        ->and($mapped->variants('/english/account/*'))->toBe(['/english/account/*', '/account/*', '/ua/account/*'])
        // A language home stays alone, so one excluded home does not exclude the others.
        ->and($bare->variants('/en/'))->toBe(['/en/'])
        ->and($bare->variants('/en/*'))->toBe(['/en/*'])
        ->and($shown->variants('/sk/*'))->toBe(['/sk/*'])
        ->and($subdir->variants('/shop/cart/'))->toBe(['/shop/cart/', '/shop/en/cart/'])
        ->and($subdir->variants('/elsewhere/'))->toBe(['/elsewhere/']);
});

it('finds no languages without sLang or with a single unprefixed language', function () {
    expect(Languages::detect())->toBeNull()
        ->and(Languages::detect('Acf\Missing\sLang'))->toBeNull()
        ->and(Languages::detect(null, static fn () => acfFakeSLang('sk', 'sk', false)))->toBeNull()
        ->and(Languages::detect(null, static fn () => throw new RuntimeException('broken')))->toBeNull()
        ->and(Languages::detect(null, static fn () => acfFakeSLang('sk', 'sk', true))?->variants('/cart/'))->toBe(['/cart/', '/sk/cart/']);
});

it('excludes the language twins of the person\'s list, but not package routes, and lists pages under every language', function () {
    BypassRegistry::saveUser(['paths' => ['/thank-you/'], 'cookies' => [], 'query_params' => []]);
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => ['source' => 'aFina', 'paths' => ['/afina/webhooks/*']]);
    $languages = new Languages(['sk' => 'sk', 'en' => 'en'], 'sk', false);
    $registry = new BypassRegistry(new Adapters(static fn ($c) => $c === 'Seiger\sCommerce\sCommerce'), static fn () => [], null, $languages, static fn () => ['/', '/shop/']);
    $merged = $registry->collect();
    $expression = (new CacheRuleBuilder())->expression(['example.com'], $merged);

    expect($merged['sources']['user']['paths'])->toBe(['/en/thank-you/', '/thank-you/'])
        ->and($merged['sources']['core']['paths'])->toBe(['/install', '/install/*', '/manager', '/manager/*'])
        ->and($merged['sources']['sCommerce']['paths'])->toBe(['/scommerce/*'])
        ->and($merged['sources']['event:aFina']['paths'])->toBe(['/afina/webhooks/*'])
        ->and(BypassRegistry::user()['paths'])->toBe(['/thank-you/'])
        ->and($expression)->toContain('http.request.uri.path in {"/en/thank-you/" "/install" "/manager" "/thank-you/"}')
        ->and($expression)->not->toContain('/en/manager')
        ->and($expression)->not->toContain('/en/scommerce/')
        ->and($registry->pagePaths(10))->toBe(['/', '/en/', '/en/shop/', '/shop/']);

    $plain = (new BypassRegistry(new Adapters(static fn () => false), static fn () => [], null, false))->collect();

    expect($plain['sources']['user']['paths'])->toBe(['/thank-you/']);
});

it('adds an adapter only when its package is installed, and stops bypassing marketing when told', function () {
    config(['cms.settings.aCloudflare.rules' => ['bypass_marketing' => false, 'documents' => false]]);

    $without = (new BypassRegistry(new Adapters(static fn () => false)))->collect();
    $with = (new BypassRegistry(new Adapters(static fn ($c) => in_array($c, ['Seiger\sCommerce\sCommerce', 'Elcreator\aVoucher\aVoucherServiceProvider'], true))))->collect();

    expect(array_keys($without['sources']))->toBe(['core'])
        ->and(array_keys($with['sources']))->toBe(['core', 'sCommerce', 'aVoucher'])
        ->and($with['paths'])->toContain('/scommerce/*')
        ->and($with['paths'])->toContain('/avoucher/*')
        ->and($with['query_params'])->toBe([]);
});

it('adds the static file rule when configured', function () {
    config(['cms.settings.aCloudflare.rules' => ['static' => ['enabled' => true, 'extensions' => ['.CSS', 'js', 'bad ext']]]]);

    $plan = acfRuleSync([])->preview()[0];

    expect(array_column($plan['rules'], 'ref'))->toBe([CacheRuleBuilder::REF_HTML, CacheRuleBuilder::REF_STATIC])
        ->and($plan['rules'][1]['expression'])->toContain('http.request.uri.path.extension in {"css" "js"}')
        ->and($plan['rules'][1]['action_parameters']['browser_ttl'])->toBe(['mode' => 'override_origin', 'default' => 86400]);
});

// ---------------------------------------------------------------- sync

it('sends exactly the previewed rules when the zone has no entrypoint yet, then reports the rule live', function () {
    $sync = acfRuleSync([
        acfCfError(404, 10003, 'Could not find entrypoint ruleset in the given phase'),
        acfCfOk(acfRuleset([['id' => 'r-html', 'ref' => CacheRuleBuilder::REF_HTML]])),
    ], $history);
    $preview = $sync->preview()[0];
    $edge = new EdgeService([], null, acfEdgeZones([ACF_EZ1]));
    $before = $edge->htmlEdgeCached('example.com');

    $results = $sync->apply();

    expect($results)->toBe([['zone' => ACF_EZ1, 'status' => 'changed', 'changes' => [CacheRuleBuilder::REF_HTML => 'created']]])
        ->and(count($history))->toBe(2)
        ->and($history[0]->getMethod())->toBe('GET')
        ->and((string) $history[0]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/phases/http_request_cache_settings/entrypoint')
        ->and($history[1]->getMethod())->toBe('PUT')
        ->and(acfBodyOf($history[1]))->toBe(['rules' => $preview['rules']])
        ->and($before)->toBeFalse()
        ->and($edge->htmlEdgeCached('example.com'))->toBeTrue()
        ->and($edge->htmlEdgeCached())->toBeTrue()
        ->and(RuleSync::state()[ACF_EZ1])->toMatchArray(['active' => true, 'rule_id' => 'r-html', 'ruleset_id' => 'rs1', 'hash' => $preview['hash']])
        // A 404 on the entrypoint is the expected answer, not an error to log.
        ->and(AcfTestCore::$events)->toBe([]);
});

it('updates only its own rule and never sends a rule a person made', function () {
    $ours = ['id' => 'r-ours', 'ref' => CacheRuleBuilder::REF_HTML, 'expression' => '(old)', 'action' => 'set_cache_settings', 'enabled' => true];
    $sync = acfRuleSync([
        acfCfOk(acfRuleset([ACF_HUMAN_RULE, $ours])),
        acfCfOk(acfRuleset([ACF_HUMAN_RULE, ['id' => 'r-ours', 'ref' => CacheRuleBuilder::REF_HTML]])),
    ], $history);
    $preview = $sync->preview()[0];

    $results = $sync->apply();

    expect($results[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'updated'])
        ->and(count($history))->toBe(2)
        ->and($history[1]->getMethod())->toBe('PATCH')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/rs1/rules/r-ours')
        ->and(acfBodyOf($history[1]))->toBe($preview['rules'][0]);

    foreach ($history as $request) {
        expect((string) $request->getUri())->not->toContain('human1')
            ->and((string) $request->getBody())->not->toContain('human1');
    }
});

it('adds its rule first to an existing ruleset and leaves the rest alone', function () {
    $sync = acfRuleSync([
        acfCfOk(acfRuleset([ACF_HUMAN_RULE])),
        acfCfOk(acfRuleset([['id' => 'new', 'ref' => CacheRuleBuilder::REF_HTML], ACF_HUMAN_RULE])),
    ], $history);
    $preview = $sync->preview()[0];

    $sync->apply();

    expect($history[1]->getMethod())->toBe('POST')
        ->and((string) $history[1]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/rs1/rules')
        ->and(acfBodyOf($history[1]))->toBe($preview['rules'][0] + ['position' => ['before' => '']])
        ->and(RuleSync::state()[ACF_EZ1]['rule_id'])->toBe('new');
});

it('adds the response rule for cacheable=0 pages next to the request rule, and removes both', function () {
    config(['cms.settings.aCloudflare.rules.uncached_header' => true]);
    $missing = static fn () => acfCfError(404, 10003, 'Could not find entrypoint ruleset in the given phase');
    $sync = acfRuleSync([
        $missing(),
        acfCfOk(acfRuleset([['id' => 'r-html', 'ref' => CacheRuleBuilder::REF_HTML]])),
        $missing(),
        acfCfOk(['id' => 'rs2', 'phase' => CacheRuleBuilder::RESPONSE_PHASE, 'rules' => [['id' => 'r-unc', 'ref' => CacheRuleBuilder::REF_UNCACHED]]]),
    ], $history);
    $preview = $sync->preview()[0];

    $results = $sync->apply();

    expect($preview['response_rules'])->toBe([[
        'ref' => 'acloudflare_uncached',
        'description' => '[aCloudflare] pages of documents Evo does not cache (X-Acf-Cache header), managed by the aCloudflare package (edits are overwritten)',
        'expression' => 'http.response.headers["x-acf-cache"][0] eq "bypass"',
        'action' => 'set_cache_control',
        'action_parameters' => ['no-store' => ['operation' => 'set', 'cloudflare_only' => true]],
        'enabled' => true,
    ]])
        ->and($results)->toBe([['zone' => ACF_EZ1, 'status' => 'changed', 'changes' => [CacheRuleBuilder::REF_HTML => 'created', CacheRuleBuilder::REF_UNCACHED => 'created']]])
        ->and((string) $history[2]->getUri())->toEndWith('/zones/' . ACF_EZ1 . '/rulesets/phases/http_response_cache_settings/entrypoint')
        ->and($history[3]->getMethod())->toBe('PUT')
        ->and(acfBodyOf($history[3]))->toBe(['rules' => $preview['response_rules']])
        ->and(RuleSync::state()[ACF_EZ1])->toMatchArray(['active' => true, 'uncached' => true, 'hash' => $preview['hash']]);

    $live = ['id' => 'r-unc', 'version' => '1'] + $preview['response_rules'][0];
    $sync = acfRuleSync([
        acfCfOk(acfRuleset([ACF_HUMAN_RULE, ['id' => 'r-html'] + $preview['rules'][0]])),
        acfCfOk(acfRuleset([ACF_HUMAN_RULE])),
        acfCfOk(['id' => 'rs2', 'rules' => [$live]]),
        acfCfOk(['id' => 'rs2', 'rules' => []]),
    ], $removed);

    expect($sync->remove()[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'deleted', CacheRuleBuilder::REF_UNCACHED => 'deleted'])
        ->and($removed[3]->getMethod())->toBe('DELETE')
        ->and((string) $removed[3]->getUri())->toEndWith('/rulesets/rs2/rules/r-unc')
        ->and(RuleSync::state()[ACF_EZ1]['uncached'])->toBeFalse();
});

it('keeps the request rule when the response rule is refused, and leaves the zone out of date', function () {
    config(['cms.settings.aCloudflare.rules.uncached_header' => true]);
    $sync = acfRuleSync([
        acfCfError(404, 10003, 'Could not find entrypoint ruleset in the given phase'),
        acfCfOk(acfRuleset([['id' => 'r-html', 'ref' => CacheRuleBuilder::REF_HTML]])),
        acfCfError(403, 10000, 'Authentication error'),
    ], $history);

    $result = $sync->apply()[0];

    expect($result['status'])->toBe('failed')
        ->and($result['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'created'])
        ->and($result['error'])->toContain('Authentication error')->toContain('Cache Rules > Edit')
        ->and(RuleSync::state()[ACF_EZ1])->toMatchArray(['active' => true, 'uncached' => false, 'hash' => null]);
});

it('sends nothing when its rule is already current', function () {
    $preview = acfRuleSync([])->preview()[0];
    $live = ['id' => 'r-ours', 'version' => '3', 'last_updated' => '2026-12-01T00:00:00Z'] + $preview['rules'][0];
    $sync = acfRuleSync([acfCfOk(acfRuleset([ACF_HUMAN_RULE, $live]))], $history);

    $results = $sync->apply();

    expect($results[0])->toBe(['zone' => ACF_EZ1, 'status' => 'unchanged', 'changes' => []])
        ->and(count($history))->toBe(1)
        ->and(RuleSync::state()[ACF_EZ1]['active'])->toBeTrue();
});

it('deletes its static rule when that is switched off, and removes only its own rules', function () {
    $static = ['id' => 'r-static', 'ref' => CacheRuleBuilder::REF_STATIC, 'expression' => '(x)', 'action' => 'set_cache_settings'];
    $html = ['id' => 'r-html', 'ref' => CacheRuleBuilder::REF_HTML, 'expression' => '(x)', 'action' => 'set_cache_settings'];
    $sync = acfRuleSync([
        acfCfOk(acfRuleset([$html, ACF_HUMAN_RULE, $static])),
        acfCfOk(acfRuleset([$html, ACF_HUMAN_RULE])),
        acfCfOk(acfRuleset([ACF_HUMAN_RULE])),
    ], $history);

    $removed = $sync->remove();
    $edge = new EdgeService([], null, acfEdgeZones([ACF_EZ1]));

    expect($removed[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'deleted', CacheRuleBuilder::REF_STATIC => 'deleted'])
        ->and(array_map(static fn ($r) => $r->getMethod() . ' ' . basename((string) $r->getUri()), $history))->toBe(['GET entrypoint', 'DELETE r-html', 'DELETE r-static'])
        ->and(RuleSync::state()[ACF_EZ1]['active'])->toBeFalse()
        ->and($edge->htmlEdgeCached('example.com'))->toBeFalse();
});

it('reports a refused zone as failed, logs it and keeps the recorded state', function () {
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true]]]);
    $sync = acfRuleSync([acfCfError(403, 10000, 'Authentication error')], $history);

    $results = $sync->apply();

    expect($results[0]['status'])->toBe('failed')
        ->and($results[0]['error'])->toContain('10000')
        ->and(RuleSync::state()[ACF_EZ1])->toBe(['active' => true])
        ->and(AcfTestCore::$events[0][2] ?? '')->toContain('Cloudflare error 10000');
});

it('keeps a separate rule per zone, scoped to that zone\'s hosts', function () {
    $sync = acfRuleSync([], $history, [ACF_EZ1, ACF_EZ2]);

    $plans = $sync->preview();

    expect(array_column($plans, 'zone'))->toBe([ACF_EZ1, ACF_EZ2])
        ->and($plans[0]['hosts'])->toBe(['example.com', 'www.example.com'])
        ->and($plans[1]['hosts'])->toBe(['shop.example.org', 'www.shop.example.org'])
        ->and($sync->preview(ACF_EZ2)[0]['zone'])->toBe(ACF_EZ2);
});

it('round-trips against the fake API, leaving a person\'s rule in place', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);
    $fake->cacheRulesets[ACF_EZ1] = acfRuleset([ACF_HUMAN_RULE]);

    $first = $sync->apply();
    $second = $sync->apply();
    BypassRegistry::saveUser(['paths' => ['/cart'], 'cookies' => [], 'query_params' => []]);
    $third = $sync->apply();
    $rules = $fake->cacheRulesets[ACF_EZ1]['rules'];

    expect($first[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'created'])
        ->and($second[0]['status'])->toBe('unchanged')
        ->and($third[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'updated'])
        ->and(array_column($rules, 'ref'))->toBe([CacheRuleBuilder::REF_HTML, 'human1'])
        ->and($rules[1])->toBe(ACF_HUMAN_RULE)
        ->and($rules[0]['expression'])->toContain('"/cart"');
});

it('round-trips the response rule against the fake API', function () {
    config(['cms.settings.aCloudflare.rules.uncached_header' => true]);
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);

    $first = $sync->apply();
    $second = $sync->apply();

    expect($first[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'created', CacheRuleBuilder::REF_UNCACHED => 'created'])
        ->and($second[0]['status'])->toBe('unchanged')
        ->and($sync->preview()[0]['hash'])->toBe(RuleSync::state()[ACF_EZ1]['hash']);
});

// ---------------------------------------------------------------- refresh

/** A package that starts asking for exclusions after the rule was applied. */
function acfNewPackage(array $answer): void
{
    \Illuminate\Container\Container::getInstance()->make('events')->listen(BypassRegistry::EVENT, static fn () => ['source' => 'later'] + $answer);
}

it('refreshes a live rule with the exclusions a new package asks for, and then has nothing to do', function () {
    config(['cms.settings.aCloudflare.rules.uncached_header' => true]);
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $fake->cacheRulesets[ACF_EZ1] = acfRuleset([ACF_HUMAN_RULE]);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);
    $sync->apply();
    $idle = $sync->refresh();
    acfNewPackage(['paths' => ['/later/callback', '/later/hooks/*'], 'cookies' => ['later_sid'], 'query_params' => ['later']]);

    $refreshed = $sync->refresh();
    $rules = $fake->cacheRulesets[ACF_EZ1]['rules'];

    expect($idle)->toBe([])
        ->and($refreshed[0]['status'])->toBe('changed')
        ->and($refreshed[0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'updated'])
        ->and($rules[0]['expression'])->toBe($sync->preview()[0]['expression'])
        ->and($rules[0]['expression'])->toContain('"/later/callback" "/later/callback/"')->toContain('"/later/hooks/"')->toContain('"later_sid"')->toContain('"later="')
        ->and($rules[1])->toBe(ACF_HUMAN_RULE)
        ->and($sync->refresh())->toBe([]);
});

it('refreshes a rule that keeps a path cached under an excluded prefix', function () {
    $this->app->make('events')->listen(BypassRegistry::EVENT, static fn () => ['source' => 'pkg', 'paths' => ['/pkg/*']]);
    Overrides::put(['cache' => ['/pkg/page'], 'cookies' => [], 'query_params' => []]);
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);
    $sync->apply();
    acfNewPackage(['paths' => ['/later/callback']]);

    expect($sync->refresh()[0]['status'])->toBe('changed')
        ->and($fake->cacheRulesets[ACF_EZ1]['rules'][0]['expression'])->toContain('"/pkg/page"')->toContain('"/later/callback/"');
});

it('leaves any other difference to a person: an exclusion gone, a setting, a rule edited, removed or listing pages', function (Closure $change) {
    $answer = ['paths' => ['/pkg/callback']];
    $this->app->make('events')->listen(BypassRegistry::EVENT, static function () use (&$answer) {
        return ['source' => 'pkg'] + $answer;
    });
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);
    $sync->apply();
    acfNewPackage(['paths' => ['/later/callback']]);
    $change($fake, $answer);
    $before = $fake->cacheRulesets[ACF_EZ1];
    $state = RuleSync::state();

    expect($sync->refresh())->toBe([['zone' => ACF_EZ1, 'status' => 'manual', 'changes' => []]])
        ->and($fake->cacheRulesets[ACF_EZ1])->toBe($before)
        ->and(RuleSync::state())->toBe($state);
})->with([
    'exclusion gone' => [function ($fake, &$answer) { $answer = []; }],
    'edge ttl' => [function () { config(['cms.settings.aCloudflare.rules.edge_ttl' => 600]); }],
    'static rule switched on' => [function () { config(['cms.settings.aCloudflare.rules.static.enabled' => true]); }],
    'response rule not applied yet' => [function () { config(['cms.settings.aCloudflare.rules.uncached_header' => true]); }],
    'rule edited' => [function ($fake) { $fake->cacheRulesets[ACF_EZ1]['rules'][0]['expression'] = '(http.host eq "example.com")'; }],
    'rule disabled' => [function ($fake) { $fake->cacheRulesets[ACF_EZ1]['rules'][0]['enabled'] = false; }],
    'rule removed' => [function ($fake) { $fake->cacheRulesets[ACF_EZ1]['rules'] = []; }],
    'too long' => [function () { config(['cms.settings.aCloudflare.rules.max_expression' => 256]); }],
]);

it('never creates a rule where none is live, and calls nothing then', function () {
    $sync = acfRuleSync([], $history);

    expect($sync->refresh())->toBe([]);

    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => false, 'hash' => null]]]);

    expect($sync->refresh())->toBe([])
        ->and($history)->toBe([]);
});

it('reports a zone it cannot read as failed and keeps the recorded state', function () {
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true, 'hash' => 'old']]]);
    $sync = acfRuleSync([acfCfError(403, 10000, 'Authentication error')], $history);

    expect($sync->refresh()[0]['status'])->toBe('failed')
        ->and(RuleSync::state()[ACF_EZ1])->toBe(['active' => true, 'hash' => 'old'])
        ->and(count($history))->toBe(1);
});

it('refreshes from cloudflare:rules --refresh', function () {
    $fake = new FakeCloudflare(null, [ACF_EZ1 => 'example.com']);
    $sync = acfRuleSync([], $history, [ACF_EZ1], null, null, $fake);
    $run = function (): array {
        $command = new RulesCommand();
        $command->setLaravel($this->app);

        return [$command->run(new ArrayInput(['--refresh' => true]), $out = new BufferedOutput()), $out->fetch()];
    };

    [$code, $text] = $run();
    expect($code)->toBe(0)->and($text)->toContain('No live rule is out of date.')->and($fake->cacheRulesets[ACF_EZ1]['rules'] ?? [])->toBe([]);

    $sync->apply();
    acfNewPackage(['paths' => ['/later/callback']]);
    [$code, $text] = $run();
    expect($code)->toBe(0)->and($text)->toContain(ACF_EZ1 . ': changed (acloudflare_html updated)');
});

// ---------------------------------------------------------------- job, command

it('runs the queued sync job and fails the task when Cloudflare refuses', function () {
    acfRuleSync([acfCfError(404, 10003, 'none'), acfCfOk(acfRuleset([])), acfCfError(403, 10000, 'Authentication error')]);

    $ok = Jobs::run(RuleSync::JOB, []);

    expect($ok['message'])->toBe('1 zone(s) in sync')
        ->and(fn () => Jobs::run(RuleSync::JOB, ['zone' => ACF_EZ1]))->toThrow(RuntimeException::class);
});

it('previews by default and applies with --apply from cloudflare:rules', function () {
    acfRuleSync([acfCfError(404, 10003, 'none'), acfCfOk(acfRuleset([['id' => 'r', 'ref' => CacheRuleBuilder::REF_HTML]]))], $history);

    $preview = new RulesCommand();
    $preview->setLaravel($this->app);
    $previewCode = $preview->run(new ArrayInput([]), $previewOut = new BufferedOutput());

    $apply = new RulesCommand();
    $apply->setLaravel($this->app);
    $applyCode = $apply->run(new ArrayInput(['--apply' => true]), $applyOut = new BufferedOutput());

    expect($previewCode)->toBe(0)
        ->and($previewOut->fetch())->toContain('applied: never')->toContain('http.cookie contains "evo_session"')
        ->and($applyCode)->toBe(0)
        ->and($applyOut->fetch())->toContain(ACF_EZ1 . ': changed (acloudflare_html created)')
        ->and(count($history))->toBe(2);
});

// ---------------------------------------------------------------- manager + agent

it('applies and removes from the page behind the manage permission and a confirmation', function () {
    acfRuleSync([acfCfError(404, 10003, 'none'), acfCfOk(acfRuleset([['id' => 'r', 'ref' => CacheRuleBuilder::REF_HTML]]))], $history);
    $controller = new ApiController();

    AcfTestCore::$permissions = ['acloudflare'];
    $forbidden = $controller->applyRules(acfRulesPost('rules/apply'));
    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $badZone = $controller->applyRules(acfRulesPost('rules/apply', ['zone' => 'nope']));
    $applied = $controller->applyRules(acfRulesPost('rules/apply'));
    $unconfirmed = $controller->removeRules(acfRulesPost('rules/remove'));

    expect($forbidden->getStatusCode())->toBe(403)
        ->and($badZone->getStatusCode())->toBe(422)
        ->and($applied->getStatusCode())->toBe(200)
        ->and(acfJson($applied)['zones'][0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'created'])
        ->and(acfJson($applied)['failed'])->toBe(0)
        ->and($unconfirmed->getStatusCode())->toBe(422)
        ->and(count($history))->toBe(2);
});

it('saves the person\'s exclusions, refuses bad ones and queues a re-sync once a rule is live', function () {
    acfRuleSync([]);
    $controller = new ApiController();

    $bad = $controller->saveBypass(acfRulesPost('rules/bypass', ['paths' => "/ok\n/bad\"path", 'cookies' => '', 'query_params' => '']));
    $first = $controller->saveBypass(acfRulesPost('rules/bypass', ['paths' => "/cart\n\n/account/*\n/cart", 'cookies' => 'shop_cart', 'query_params' => 'ref, utm_*']));
    $queuedBefore = Capsule::table('system_cli_tasks')->count();

    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true]]]);
    $second = $controller->saveBypass(acfRulesPost('rules/bypass', ['paths' => '/cart', 'cookies' => '', 'query_params' => '']));

    expect($bad->getStatusCode())->toBe(422)
        ->and(acfJson($bad)['errors'])->toHaveKey('paths')
        ->and(acfJson($first)['user'])->toBe(['paths' => ['/account/*', '/cart'], 'cookies' => ['shop_cart'], 'query_params' => ['ref', 'utm_*']])
        ->and(acfJson($first)['queued'])->toBeFalse()
        ->and($queuedBefore)->toBe(0)
        ->and(acfJson($second)['queued'])->toBeTrue()
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(1)
        ->and(BypassRegistry::user()['paths'])->toBe(['/cart']);
});

it('gives agents a preview without a write, and applies only with apply and the manage permission', function () {
    acfRuleSync([acfCfError(404, 10003, 'none'), acfCfOk(acfRuleset([['id' => 'r', 'ref' => CacheRuleBuilder::REF_HTML]]))], $history);

    AcfTestCore::$permissions = ['acloudflare'];
    $preview = Operations::rulesSync([]);

    try {
        Operations::rulesSync(['apply' => true]);
        $refused = null;
    } catch (ActionException $e) {
        $refused = $e->error;
    }

    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    $applied = Operations::rulesSync(['apply' => true]);

    expect($preview['applied'])->toBeFalse()
        ->and($preview['zones'][0]['zone'])->toBe(ACF_EZ1)
        ->and($preview['zones'][0]['expression'])->toContain('evo_session')
        ->and($refused)->toBe('forbidden')
        ->and($applied['zones'][0]['changes'])->toBe([CacheRuleBuilder::REF_HTML => 'created'])
        ->and(count($history))->toBe(2);
});

it('shows the rule, its state and the exclusions on the Rules tab', function () {
    $dir = acfTempDir();
    $tokens = new TokenStore($dir . '/none.env', '', $dir . '/www', $dir . '/www/core/', static fn () => null);
    $zones = acfEdgeZones([ACF_EZ1]);
    $this->app->instance(TokenStore::class, $tokens);
    $this->app->instance(ZoneMap::class, $zones);
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true, 'hash' => 'stale', 'applied_at' => '2026-12-10T10:00:00+00:00']]]);
    BypassRegistry::saveUser(['paths' => ['/cart'], 'cookies' => [], 'query_params' => []]);

    acfViews($this->app);
    $html = (string) (new \Elcreator\aCloudflare\Http\Controllers\PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect($html)->toContain('data-acf-panel="rules"')
        ->and($html)->toContain('data-acf-rule-zone="' . ACF_EZ1 . '"')
        ->and($html)->toContain('http.cookie contains &quot;evo_session&quot;')
        ->and($html)->toContain('Differs from the preview')
        ->and($html)->toContain('data-acf-post="rules/apply"')
        ->and($html)->toContain('>/cart</textarea>')
        // Placeholders show one example per line.
        ->and($html)->toContain("placeholder=\"/cart\n/checkout\n/account/*\"")
        ->and($html)->toContain("placeholder=\"preview\nsearch\nfilter_*\"");
});

// ---------------------------------------------------------------- shape, overrides, one-click parts

it('groups exact paths in one set, keeps prefixes as starts_with and can list the cached paths instead', function () {
    $builder = new CacheRuleBuilder();
    $bypass = ['paths' => ['/a/', '/b/', '/api/*'], 'cookies' => ['evo_session'], 'query_params' => ['utm_*']];

    expect($builder->expression(['example.com'], $bypass))
        ->toBe('(http.request.method in {"GET" "PURGE"} and http.host eq "example.com" and not (http.request.uri.path in {"/a/" "/b/"} or starts_with(http.request.uri.path, "/api/") or http.cookie contains "evo_session" or http.request.uri.query contains "utm_"))')
        ->and($builder->expression(['example.com'], $bypass, null, ['/api/open']))
        ->toBe('(http.request.method in {"GET" "PURGE"} and http.host eq "example.com" and (http.request.uri.path eq "/api/open" or not (http.request.uri.path in {"/a/" "/b/"} or starts_with(http.request.uri.path, "/api/"))) and not (http.cookie contains "evo_session" or http.request.uri.query contains "utm_"))')
        ->and($builder->expression(['example.com'], $bypass, ['/', '/shop/']))
        ->toBe('(http.request.method in {"GET" "PURGE"} and http.host eq "example.com" and http.request.uri.path in {"/" "/shop/"} and not (http.cookie contains "evo_session" or http.request.uri.query contains "utm_"))')
        ->and(CacheRuleBuilder::covers('/api/*', '/api/x'))->toBeTrue()
        ->and(CacheRuleBuilder::covers('/api/', '/api/x'))->toBeFalse();
});

it('sends whichever shape is shorter, never builds the page list when it cannot win, and honours a forced mode', function () {
    $builder = new CacheRuleBuilder();
    $many = ['paths' => array_map(static fn ($i) => '/uncached-page-' . $i . '/', range(1, 40)), 'cookies' => ['evo_session'], 'query_params' => []];
    $pages = ['/', '/shop/', '/uncached-page-1/'];
    $built = 0;
    $paths = function () use ($pages, &$built) {
        $built++;

        return $pages;
    };

    $auto = PathPlan::choose($builder, ['example.com'], $many, static fn () => 3, $paths, 'auto', 100);
    $few = PathPlan::choose($builder, ['example.com'], ['paths' => ['/cart/'], 'cookies' => [], 'query_params' => []], static fn () => 10_000, $paths, 'auto', 100_000);
    $tooMany = PathPlan::choose($builder, ['example.com'], $many, static fn () => 3, $paths, 'allow', 2);
    $forced = PathPlan::choose($builder, ['example.com'], $many, static fn () => 3, $paths, 'deny', 100);

    expect($auto['mode'])->toBe('allow')
        // An excluded page stays off the list.
        ->and($auto['allow'])->toBe(['/', '/shop/'])
        ->and($auto['length'])->toBeLessThan($auto['alternative']['length'])
        ->and($auto['expression'])->toContain('http.request.uri.path in {"/" "/shop/"}')
        ->and($few['mode'])->toBe('deny')
        ->and($few['alternative']['note'])->toBe('longer')
        ->and($built)->toBe(1)
        ->and($tooMany['mode'])->toBe('deny')
        ->and($tooMany['alternative']['note'])->toBe('too_many')
        ->and($forced['mode'])->toBe('deny')
        ->and($forced['alternative']['note'])->toBe('forced');

    $plan = $auto + ['bypass' => $many, 'keep' => []];

    expect(PathPlan::status($plan, '/shop/'))->toBe(['cached' => true, 'reason' => 'listed', 'entry' => '/shop/'])
        ->and(PathPlan::status($plan, '/uncached-page-1/'))->toBe(['cached' => false, 'reason' => 'excluded', 'entry' => '/uncached-page-1/'])
        ->and(PathPlan::status($plan, '/scommerce/x'))->toBe(['cached' => false, 'reason' => 'not_listed', 'entry' => null]);
});

it('takes out the parts a person overrode, whichever source added them', function () {
    Overrides::put(['cache' => ['/scommerce/*', '/api/open'], 'cookies' => ['sc_cart'], 'query_params' => ['gclid']]);
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => ['source' => 'aShop', 'cookies' => ['sc_cart']]);
    $registry = new BypassRegistry(new Adapters(static fn ($c) => in_array($c, ['Seiger\sCommerce\sCommerce', 'Seiger\sApi\sApi'], true)), static fn () => [], null, false);
    $merged = $registry->collect();
    $expression = (new CacheRuleBuilder())->expression(['example.com'], $merged, null, $merged['keep']);

    expect($merged['paths'])->not->toContain('/scommerce/*')
        ->and($merged['paths'])->toContain('/api/*')
        ->and($merged['cookies'])->not->toContain('sc_cart')->toContain('modx_remember_manager')
        ->and($merged['query_params'])->toBe(['utm_*'])
        ->and($merged['removed'])->toBe(['paths' => ['/scommerce/*'], 'cookies' => ['sc_cart'], 'query_params' => ['gclid']])
        ->and($merged['keep'])->toBe(['/api/open'])
        ->and($merged['sources']['sCommerce']['paths'])->toBe(['/scommerce/*'])
        ->and($expression)->toContain('(http.request.uri.path eq "/api/open" or not (')
        ->and($expression)->not->toContain('/scommerce/');
});

it('refuses to send an expression longer than Cloudflare takes and leaves the live rule alone', function () {
    config(['cms.settings.aCloudflare.rules' => ['max_expression' => 300, 'path_mode' => 'deny']]);
    BypassRegistry::saveUser(['paths' => array_map(static fn ($i) => '/page-' . $i . '/', range(1, 30)), 'cookies' => [], 'query_params' => []]);

    $sync = acfRuleSync([], $history);
    $plan = $sync->preview()[0];
    $results = $sync->apply();

    expect($plan['too_long'])->toBeTrue()
        ->and($plan['max_length'])->toBe(300)
        ->and($results[0]['status'])->toBe('failed')
        ->and($results[0]['error'])->toContain('at most 300')
        ->and($history)->toBe([])
        ->and(RuleSync::state())->toBe([]);
});

it('copies the old automatic document exclusions into the person\'s list once, and only for a live rule', function () {
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true]]]);
    $sync = acfRuleSync([], $history, [ACF_EZ1], static fn () => ['/cart/', '/ads.txt']);

    $first = $sync->preview()[0];
    BypassRegistry::saveUser(['paths' => ['/ads.txt'], 'cookies' => [], 'query_params' => []]);
    $sync->preview();

    expect($first['bypass']['paths'])->toContain('/cart/')
        ->and(State::get(BypassRegistry::STATE_DOCUMENTS_MIGRATED))->not->toBeNull()
        ->and(BypassRegistry::user()['paths'])->toBe(['/ads.txt']);

    State::forget(BypassRegistry::STATE_DOCUMENTS_MIGRATED);
    State::put(RuleSync::STATE, ['zones' => []]);
    BypassRegistry::saveUser(['paths' => [], 'cookies' => [], 'query_params' => []]);
    acfRuleSync([], $history, [ACF_EZ1], static fn () => ['/cart/'])->preview();

    expect(BypassRegistry::user()['paths'])->toBe([]);
});

it('keeps the copy of the old document exclusions for the next run when the scan fails', function () {
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true]]]);
    $fail = true;
    $docs = static function () use (&$fail) {
        if ($fail) {
            throw new RuntimeException('database gone');
        }

        return ['/cart/', '/checkout/'];
    };

    acfRuleSync([], $history, [ACF_EZ1], $docs)->preview();

    expect(State::get(BypassRegistry::STATE_DOCUMENTS_MIGRATED))->toBeNull()
        ->and(BypassRegistry::user()['paths'])->toBe([]);

    $fail = false;
    $plan = acfRuleSync([], $history, [ACF_EZ1], $docs)->preview()[0];

    expect(State::get(BypassRegistry::STATE_DOCUMENTS_MIGRATED))->not->toBeNull()
        ->and(BypassRegistry::user()['paths'])->toBe(['/cart/', '/checkout/'])
        ->and($plan['bypass']['paths'])->toContain('/cart/')->toContain('/checkout/');
});

it('never lists pages in auto while a package serves pages that are not documents, and warns when forced', function () {
    $builder = new CacheRuleBuilder();
    $many = ['paths' => array_map(static fn ($i) => '/uncached-page-' . $i . '/', range(1, 40)), 'cookies' => [], 'query_params' => []];
    $pages = static fn () => ['/', '/shop/'];

    $auto = PathPlan::choose($builder, ['example.com'], $many, static fn () => 2, $pages, 'auto', 100, ['sCommerce']);
    $forced = PathPlan::choose($builder, ['example.com'], $many, static fn () => 2, $pages, 'allow', 100, ['sCommerce']);

    expect($auto['mode'])->toBe('deny')
        ->and($auto['alternative']['note'])->toBe('package_pages')
        ->and($forced['mode'])->toBe('allow');

    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => ['source' => 'aShop', 'paths' => [], 'pages' => true]);
    $plan = acfRuleSync([], $history, [ACF_EZ1], null, static fn ($class) => $class === 'Seiger\sCommerce\sCommerce')->preview()[0];

    expect($plan['page_owners'])->toBe(['sCommerce', 'event:aShop'])
        ->and($plan['mode'])->toBe('deny');

    config(['cms.settings.aCloudflare.rules' => ['path_mode' => 'allow']]);
    $sync = new RuleSync(
        new Client('tok-rules', acfMockHandler([], $history)),
        acfEdgeZones([ACF_EZ1]),
        new BypassRegistry(new Adapters(static fn ($class) => $class === 'Seiger\sCommerce\sCommerce'), static fn () => [], null, false, static fn () => ['/', '/shop/']),
        null,
        acfEdgeTokens(),
    );
    \Illuminate\Container\Container::getInstance()->instance(RuleSync::class, $sync);

    expect($sync->preview()[0]['mode'])->toBe('allow');

    $command = new RulesCommand();
    $command->setLaravel($this->app);
    $command->run(new ArrayInput([]), $out = new BufferedOutput());

    expect($out->fetch())->toContain('sCommerce, event:aShop serve pages that are not documents');
});

it('never lets the manager, the installer or a session cookie be cached, whatever was overridden', function () {
    Overrides::put(['cache' => ['/manager/*', '/manager/', '/install/index.php', '/blog/'], 'cookies' => ['evo_session', 'shop_cart'], 'query_params' => []]);
    $merged = (new BypassRegistry(new Adapters(static fn () => false), static fn () => []))->collect();

    expect($merged['paths'])->toContain('/manager/*')->toContain('/install/*')->toContain('/manager')
        ->and($merged['cookies'])->toContain('evo_session')
        ->and($merged['removed']['paths'])->toBe([])
        ->and($merged['removed']['cookies'])->toBe([])
        ->and($merged['keep'])->toBe(['/blog/'])
        ->and(BypassRegistry::locked('paths', '/manager/index.php'))->toBeTrue()
        ->and(BypassRegistry::locked('paths', '/managers-club/'))->toBeFalse()
        ->and(BypassRegistry::locked('paths', '/installation-kit/'))->toBeFalse()
        ->and(BypassRegistry::locked('paths', '/manager'))->toBeTrue()
        ->and(BypassRegistry::locked('paths', '/blog/'))->toBeFalse()
        ->and(BypassRegistry::locked('cookies', 'modx_remember_manager'))->toBeTrue();

    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    acfRuleSync([]);

    expect(fn () => (new Actions())->toggleRulePart('cache', 'paths', '/manager/'))->toThrow(ActionException::class)
        ->and(fn () => (new Actions())->toggleRulePart('cache', 'cookies', 'evo_session'))->toThrow(ActionException::class);

    $parts = Dashboard::ruleParts(acfRuleSync([])->preview()[0], []);
    $manager = array_values(array_filter($parts['not_cached'], static fn ($r) => $r['value'] === '/manager/*'))[0];

    expect($manager['locked'])->toBeTrue();
});

it('takes the manager folder from MGR_DIR, never a literal /manager', function () {
    putenv('MGR_DIR=admin-x');

    try {
        $merged = (new BypassRegistry(new Adapters(static fn () => false), static fn () => []))->collect();

        expect($merged['sources']['core']['paths'])->toBe(['/admin-x', '/admin-x/*', '/install', '/install/*'])
            ->and(BypassRegistry::locked('paths', '/admin-x/'))->toBeTrue()
            ->and(BypassRegistry::locked('paths', '/manager/'))->toBeFalse()
            ->and(WafTemplates::loginPath())->toBe('/admin-x/')
            ->and(WafTemplates::managerClause())->toBe('(http.request.uri.path eq "/admin-x" or starts_with(http.request.uri.path, "/admin-x/"))');

        putenv('MGR_DIR=bad" dir');

        expect(Paths::managerUri())->toBe('/manager');
    } finally {
        putenv('MGR_DIR');
    }
});

it('names the suggested pages the rule still caches in the console preview', function () {
    acfRuleSync([], $history, [ACF_EZ1], static fn () => ['/cart/', '/login/']);
    BypassRegistry::saveUser(['paths' => ['/login/'], 'cookies' => [], 'query_params' => []]);

    $command = new RulesCommand();
    $command->setLaravel($this->app);
    $command->run(new ArrayInput([]), $out = new BufferedOutput());

    expect($out->fetch())->toContain('cached, worth a look')->toContain(': /cart/')->not->toContain('/cart/ /login/');
});

it('flips a part with one click: (X) caches what was excluded, (+) excludes what was cached, and both undo', function () {
    acfRuleSync([], $history, [ACF_EZ1], static fn () => [], static fn ($c) => $c === 'Seiger\sCommerce\sCommerce');
    BypassRegistry::saveUser(['paths' => ['/cart/'], 'cookies' => [], 'query_params' => []]);
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => ['source' => 'aShop', 'cookies' => ['sc_cart']]);
    $controller = new ApiController();
    $part = static fn (string $op, string $kind, string $value) => acfJson($controller->toggleRulePart(acfRulesPost('rules/part', ['op' => $op, 'kind' => $kind, 'value' => $value])));

    // The person's own line simply goes; a package's line is overridden.
    $part('cache', 'paths', '/cart/');
    $part('cache', 'paths', '/scommerce/*');
    $part('cache', 'cookies', 'sc_cart');

    expect(BypassRegistry::user()['paths'])->toBe([])
        ->and(Overrides::get())->toBe(['cache' => ['/scommerce/*'], 'cookies' => ['sc_cart'], 'query_params' => []]);

    // Undo the override, and exclude a page nobody listed (it lands in the person's list).
    $part('exclude', 'paths', '/scommerce/*');
    $part('exclude', 'cookies', 'sc_cart');
    $result = $part('exclude', 'paths', '/checkout/');

    expect(Overrides::get())->toBe(['cache' => [], 'cookies' => [], 'query_params' => []])
        ->and(BypassRegistry::user()['paths'])->toBe(['/checkout/'])
        ->and($result['status'])->toBe('not_cached')
        ->and($result['queued'])->toBeFalse();

    // A page under an excluded prefix is kept cached with an exact override.
    $part('cache', 'paths', '/scommerce/feed.xml');

    expect(Overrides::get()['cache'])->toBe(['/scommerce/feed.xml']);

    $bad = $controller->toggleRulePart(acfRulesPost('rules/part', ['op' => 'drop', 'kind' => 'paths', 'value' => '/x']));
    AcfTestCore::$permissions = ['acloudflare'];
    $denied = $controller->toggleRulePart(acfRulesPost('rules/part', ['op' => 'cache', 'kind' => 'paths', 'value' => '/x']));

    expect($bad->getStatusCode())->toBe(422)
        ->and($denied->getStatusCode())->toBe(403);
});

it('tells whether a URL is cached by Cloudflare and which line decides', function () {
    acfRuleSync([]);
    BypassRegistry::saveUser(['paths' => ['/cart/'], 'cookies' => [], 'query_params' => []]);
    $controller = new ApiController();

    $cart = acfJson($controller->checkRulePath(acfRulesPost('rules/check', ['path' => 'https://example.com/cart/'])))['check'];
    $page = acfJson($controller->checkRulePath(acfRulesPost('rules/check', ['path' => 'catalog/item/'])))['check'];
    $manager = acfJson($controller->checkRulePath(acfRulesPost('rules/check', ['path' => '/manager/index.php'])))['check'];

    expect($cart['path'])->toBe('/cart/')
        ->and($cart['zones'][0])->toBe(['zone' => ACF_EZ1, 'mode' => 'deny', 'cached' => false, 'reason' => 'excluded', 'entry' => '/cart/'])
        ->and($page['path'])->toBe('/catalog/item/')
        ->and($page['zones'][0]['cached'])->toBeTrue()
        ->and($page['zones'][0]['reason'])->toBe('default')
        ->and($manager['zones'][0]['entry'])->toBe('/manager/*');
});

it('queues a re-sync for a page change only when a live rule lists the cached pages', function () {
    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true, 'mode' => 'deny']]]);
    RuleSync::queueForPages();
    $deny = Capsule::table('system_cli_tasks')->count();

    State::put(RuleSync::STATE, ['zones' => [ACF_EZ1 => ['active' => true, 'mode' => 'allow']]]);
    RuleSync::queueForPages();
    RuleSync::queueForPages();

    expect($deny)->toBe(0)
        ->and(Capsule::table('system_cli_tasks')->count())->toBe(1);
});

it('records the shape it applied', function () {
    acfRuleSync([acfCfError(404, 10003, 'none'), acfCfOk(acfRuleset([['id' => 'r', 'ref' => CacheRuleBuilder::REF_HTML]]))])->apply();

    expect(RuleSync::state()[ACF_EZ1]['mode'])->toBe('deny');
});

it('shows what is cached by CF and what is not, with a one-click button per part and the suggestions', function () {
    $dir = acfTempDir();
    $this->app->instance(TokenStore::class, new TokenStore($dir . '/none.env', '', $dir . '/www', $dir . '/www/core/', static fn () => null));
    $this->app->instance(ZoneMap::class, acfEdgeZones([ACF_EZ1]));
    Capsule::table('site_content')->insert([
        ['id' => 7, 'parent' => 0, 'alias' => 'water-filters', 'pagetitle' => 'Filters', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 0],
    ]);
    AcfTestCore::$urls = [7 => 'https://example.com/water-filters/'];
    BypassRegistry::saveUser(['paths' => ['/cart/'], 'cookies' => [], 'query_params' => []]);
    Overrides::put(['cache' => [], 'cookies' => [], 'query_params' => ['gclid']]);

    acfViews($this->app);
    $html = (string) (new \Elcreator\aCloudflare\Http\Controllers\PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect($html)->toContain('Cached by CF')
        ->and($html)->toContain('Not cached by CF')
        ->and($html)->toContain('data-acf-post="rules/part"')
        ->and($html)->toContain(e(json_encode(['op' => 'cache', 'kind' => 'paths', 'value' => '/cart/'])))
        ->and($html)->toContain(e(json_encode(['op' => 'exclude', 'kind' => 'paths', 'value' => '/water-filters/'])))
        ->and($html)->toContain(e(json_encode(['op' => 'exclude', 'kind' => 'query_params', 'value' => 'gclid'])))
        ->and($html)->toContain('Pages Cloudflare caches, worth a look')
        ->and($html)->toContain('Evo: not cacheable')
        ->and($html)->toContain('Taken out by you')
        ->and($html)->toContain('data-acf-check');

    // With the header on, a cacheable=0 page is listed as kept out by the response rule, not offered.
    config(['cms.settings.aCloudflare.rules.uncached_header' => true]);
    $html = (string) (new \Elcreator\aCloudflare\Http\Controllers\PageController())->index(Request::create('https://site.test/manager/modules/abc/'));

    expect($html)->toContain('Pages Evo does not cache (1)')
        ->and($html)->toContain('The response rule is not on the zone yet')
        ->and($html)->toContain('<li><code>/water-filters/</code>')
        // not also under "Cached by CF", though the rule lists it
        ->and($html)->not->toContain(e(json_encode(['op' => 'exclude', 'kind' => 'paths', 'value' => '/water-filters/'])))
        ->and($html)->not->toContain('Pages Cloudflare caches, worth a look');
});
