<?php

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\FakeCloudflare;
use Elcreator\aCloudflare\Console\RulesCommand;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Http\Controllers\ApiController;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Mcp\Operations;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Rules\Adapters;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Rules\Languages;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Rules\RuleSyncJob;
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
});

afterEach(function () {
    $_SESSION = [];
});

// ---------------------------------------------------------------- registry + builder

it('builds the expression from the core, marketing, adapters, listeners, documents and the user list', function () {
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
        ->and($expression)->toStartWith('(http.request.method eq "GET" and http.host in {"example.com" "shop.example.org" "www.example.com" "www.shop.example.org"} and not (')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/manager")')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/install")')
        ->and($expression)->toContain('http.cookie contains "evo_session"')
        ->and($expression)->toContain('http.cookie contains "modx_remember_manager"')
        ->and($expression)->toContain('http.request.uri.query contains "utm_"')
        ->and($expression)->toContain('http.request.uri.query contains "gclid="')
        ->and($expression)->toContain('http.request.uri.path eq "/_ms-sso"')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/afina/webhooks/")')
        ->and($expression)->toContain('http.request.uri.path eq "/ads.txt"')
        ->and($expression)->toContain('starts_with(http.request.uri.path, "/account/")')
        ->and($expression)->toContain('http.cookie contains "shop_cart"')
        ->and($expression)->toContain('http.request.uri.query contains "ref="')
        ->and($plan['length'])->toBe(strlen($expression))
        ->and(array_keys($plan['sources']))->toBe(['core', 'marketing', 'sMultisite', 'event:aFina', 'documents', 'user'])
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

    expect($merged['sources']['event:0'])->toBe(['paths' => ['/ok'], 'cookies' => ['good_cookie'], 'query_params' => ['fine', 'pre_*']])
        ->and(BypassRegistry::normalize('paths', 'https://example.com/hook/x'))->toBe('/hook/x')
        ->and(BypassRegistry::normalize('paths', 'asocialauth/*'))->toBe('/asocialauth/*')
        ->and(CacheRuleBuilder::quote('a"b\\c'))->toBe('"a\\"b\\\\c"');
});

it('finds documents that are not text/html or not cacheable', function () {
    Capsule::table('site_content')->insert([
        ['id' => 1, 'parent' => 0, 'alias' => 'index', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 1],
        ['id' => 2, 'parent' => 0, 'alias' => 'ads.txt', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/plain', 'cacheable' => 1],
        ['id' => 3, 'parent' => 0, 'alias' => 'form', 'published' => 1, 'deleted' => 0, 'contentType' => 'text/html', 'cacheable' => 0],
        ['id' => 4, 'parent' => 0, 'alias' => 'feed', 'published' => 0, 'deleted' => 0, 'contentType' => 'application/json', 'cacheable' => 1],
    ]);
    AcfTestCore::$urls = [1 => 'https://example.com/', 2 => 'https://example.com/ads.txt', 3 => 'https://example.com/form/'];

    $merged = (new BypassRegistry(new Adapters(static fn () => false)))->collect();

    expect($merged['sources']['documents']['paths'])->toBe(['/ads.txt', '/form/']);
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

it('excludes the language twins of documents and the person\'s list, but not package routes', function () {
    BypassRegistry::saveUser(['paths' => ['/thank-you/'], 'cookies' => [], 'query_params' => []]);
    $this->app->make('events')->listen(BypassRegistry::EVENT, fn () => ['source' => 'aFina', 'paths' => ['/afina/webhooks/*']]);
    $languages = new Languages(['sk' => 'sk', 'en' => 'en'], 'sk', false);
    $registry = new BypassRegistry(new Adapters(static fn ($c) => $c === 'Seiger\sCommerce\sCommerce'), static fn () => ['/cart/', '/checkout/'], null, $languages);
    $merged = $registry->collect();
    $expression = (new CacheRuleBuilder())->expression(['example.com'], $merged);

    expect($merged['sources']['documents']['paths'])->toBe(['/cart/', '/checkout/', '/en/cart/', '/en/checkout/'])
        ->and($merged['sources']['user']['paths'])->toBe(['/en/thank-you/', '/thank-you/'])
        ->and($merged['sources']['core']['paths'])->toBe(['/install*', '/manager*'])
        ->and($merged['sources']['sCommerce']['paths'])->toBe(['/scommerce/*'])
        ->and($merged['sources']['event:aFina']['paths'])->toBe(['/afina/webhooks/*'])
        ->and(BypassRegistry::user()['paths'])->toBe(['/thank-you/'])
        ->and($expression)->toContain('http.request.uri.path eq "/en/cart/"')
        ->and($expression)->toContain('http.request.uri.path eq "/en/thank-you/"')
        ->and($expression)->not->toContain('/en/manager')
        ->and($expression)->not->toContain('/en/scommerce/');

    $plain = (new BypassRegistry(new Adapters(static fn () => false), static fn () => ['/cart/']))->collect();

    expect($plain['sources']['documents']['paths'])->toBe(['/cart/'])
        ->and($plain['sources']['user']['paths'])->toBe(['/thank-you/']);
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
        ->and($html)->toContain('>/cart</textarea>');
});
