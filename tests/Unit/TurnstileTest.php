<?php

use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Security\FormListerRule;
use Elcreator\aCloudflare\Security\LatteExtension;
use Elcreator\aCloudflare\Security\Turnstile;
use Elcreator\aCloudflare\Security\TurnstileHooks;
use Elcreator\aCloudflare\Security\TurnstilePipe;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\TurnstileKeys;
use Elcreator\aCloudflare\aCloudflareServiceProvider;
use EvolutionCMS\Auth\LoginAttempt;
use EvolutionCMS\Auth\LoginPipeline;
use EvolutionCMS\Exceptions\ServiceActionException;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;
use Elcreator\aCloudflare\Console\JobHandler;

const ACF_TS_SITE = '0x4AAAAAAAsitekey000';
const ACF_TS_SECRET = '0x4AAAAAAAsecret-key-000000';

/** A key store reading nothing but the given pair (no env, no .env, no file). */
function acfTsKeys(?string $site = ACF_TS_SITE, ?string $secret = ACF_TS_SECRET, string $file = '', string $test = ''): TurnstileKeys
{
    $env = static fn (string $name): ?string => match ($name) {
        TurnstileKeys::SITE_ENV => $site,
        TurnstileKeys::SECRET_ENV => $secret,
        default => null,
    };

    return new TurnstileKeys('', $file, '/nonexistent-web', '/nonexistent-web/core', $env, $test);
}

function acfTsOk(bool $success = true, array $codes = []): \GuzzleHttp\Psr7\Response
{
    return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['success' => $success, 'error-codes' => $codes]));
}

function acfTsProvider(AcfTestApp $app): aCloudflareServiceProvider
{
    $provider = new aCloudflareServiceProvider($app);
    $provider->register();

    return $provider;
}

/** Run the manager login through the core pipeline with what register() configured. */
function acfTsLogin(AcfTestApp $app, array $data, ?bool &$reached = null): mixed
{
    $reached = false;
    $attempt = new LoginAttempt(LoginPipeline::STAGE_LOGIN, $data, new stdClass());

    return (new LoginPipeline($app))->run($attempt, static function () use (&$reached) {
        $reached = true;

        return 'user';
    });
}

beforeEach(function () {
    $this->app = acfReset();
    $this->dir = acfTempDir();
    EdgeSettings::useDir($this->dir . '/edge');
    SystemTaskRegistry::forget(JobHandler::TYPE);
    Turnstile::reset();
    $_POST = [];
});

afterEach(function () {
    Turnstile::reset();
    SystemTaskRegistry::forget(JobHandler::TYPE);
    $_POST = [];
});

it('is off without keys, and a half pair counts as none', function () {
    expect(acfTsKeys(null, null)->has())->toBeFalse()
        ->and(acfTsKeys(ACF_TS_SITE, null)->has())->toBeFalse()
        ->and(acfTsKeys(null, ACF_TS_SECRET)->source())->toBeNull()
        ->and((new Turnstile(acfTsKeys(null, null)))->enabled())->toBeFalse()
        ->and((new Turnstile(acfTsKeys(null, null)))->widget())->toBe('')
        ->and((new Turnstile(acfTsKeys(null, null), acfMockHandler([], $history)))->verify(null))->toBeTrue()
        ->and($history)->toBe([]);
});

it('reads keys from the environment, core/custom/.env, a JSON file, or the test keys', function () {
    $env = $this->dir . '/.env';
    file_put_contents($env, "CLOUDFLARE_TURNSTILE_SITE_KEY=\"site-from-dotenv\"\nCLOUDFLARE_TURNSTILE_SECRET_KEY=secret-from-dotenv # c\n");
    $none = static fn () => null;
    $dotenv = new TurnstileKeys($env, '', '/x', '/x/core', $none, '');

    $file = $this->dir . '/private/turnstile.json';
    mkdir(dirname($file));
    file_put_contents($file, json_encode(['site_key' => 'site-from-file', 'secret_key' => 'secret-from-file']));
    $fromFile = new TurnstileKeys('', $file, '/x', '/x/core', $none, '');

    expect(acfTsKeys()->source())->toBe('env')
        ->and($dotenv->siteKey())->toBe('site-from-dotenv')
        ->and($dotenv->secret())->toBe('secret-from-dotenv')
        ->and($fromFile->source())->toBe('file')
        ->and($fromFile->secret())->toBe('secret-from-file')
        ->and(acfTsKeys(null, null, '', 'pass')->siteKey())->toBe('1x00000000000000000000AA')
        ->and(acfTsKeys(null, null, '', 'pass')->secret())->toBe('1x0000000000000000000000000000000AA')
        ->and(acfTsKeys(null, null, '', 'fail')->secret())->toBe('2x0000000000000000000000000000000AA')
        ->and(acfTsKeys(null, null, '', 'pass')->source())->toBe('test');
});

it('saves the keys as JSON outside the web root and refuses public paths and bad keys', function () {
    $web = $this->dir . '/public';
    mkdir($web . '/core/custom', 0777, true);
    $none = static fn () => null;
    $file = $this->dir . '/private/turnstile.json';
    $keys = new TurnstileKeys('', $file, $web, $web . '/core', $none, '');

    $keys->save(' ' . ACF_TS_SITE . ' ', ACF_TS_SECRET);

    expect(json_decode((string) file_get_contents($file), true))->toBe(['site_key' => ACF_TS_SITE, 'secret_key' => ACF_TS_SECRET])
        ->and($keys->source())->toBe('file')
        ->and(glob($this->dir . '/private/.acf-secret-*'))->toBe([]);

    if (PHP_OS_FAMILY !== 'Windows') {
        expect(fileperms($file) & 0777)->toBe(0600);
    }

    expect(fn () => (new TurnstileKeys('', $web . '/assets/t.json', $web, $web . '/core', $none, ''))->save(ACF_TS_SITE, ACF_TS_SECRET))
        ->toThrow(RuntimeException::class, Lang::get('turnstile_keys_file_public'))
        ->and(fn () => (new TurnstileKeys('', '', $web, $web . '/core', $none, ''))->save(ACF_TS_SITE, ACF_TS_SECRET))
        ->toThrow(RuntimeException::class, Lang::get('turnstile_keys_file_missing'))
        ->and(fn () => $keys->save('has space', ACF_TS_SECRET))
        ->toThrow(RuntimeException::class, Lang::get('turnstile_keys_invalid'));
});

it('verifies a token with siteverify: secret, response and visitor IP as a form', function () {
    $turnstile = new Turnstile(acfTsKeys(), acfMockHandler([acfTsOk()], $history));

    expect($turnstile->verify('token-1', '198.51.100.7'))->toBeTrue()
        ->and($history)->toHaveCount(1)
        ->and((string) $history[0]->getUri())->toBe(Turnstile::VERIFY_URL)
        ->and($history[0]->getMethod())->toBe('POST');

    parse_str((string) $history[0]->getBody(), $form);

    expect($form)->toBe(['secret' => ACF_TS_SECRET, 'response' => 'token-1', 'remoteip' => '198.51.100.7']);
});

it('refuses a token siteverify refuses, and remembers the answer for the request', function () {
    $turnstile = new Turnstile(acfTsKeys(), acfMockHandler([acfTsOk(false, ['invalid-input-response'])], $history));

    expect($turnstile->verify('bad-token'))->toBeFalse()
        ->and($turnstile->verify('bad-token'))->toBeFalse()
        ->and($history)->toHaveCount(1)
        ->and(AcfTestCore::$events)->toBe([]);
});

it('refuses an empty or missing token without calling siteverify', function () {
    $turnstile = new Turnstile(acfTsKeys(), acfMockHandler([], $history));

    expect($turnstile->verify(null))->toBeFalse()
        ->and($turnstile->verify(''))->toBeFalse()
        ->and($turnstile->verify(['x']))->toBeFalse()
        ->and($history)->toBe([]);
});

it('lets a login through when siteverify is down (fail_open), with a log line, and refuses when told to', function () {
    $open = new Turnstile(acfTsKeys(), acfMockHandler([new \GuzzleHttp\Psr7\Response(503, [], 'down')]));

    expect($open->verify('token-a'))->toBeTrue()
        ->and(AcfTestCore::$events)->toHaveCount(1)
        ->and(AcfTestCore::$events[0][2])->toContain('HTTP 503')
        ->and(AcfTestCore::$events[0][2])->not->toContain('token-a')
        ->and(AcfTestCore::$events[0][2])->not->toContain(ACF_TS_SECRET);

    config(['cms.settings.aCloudflare.turnstile' => ['fail_open' => false]]);
    $closed = new Turnstile(acfTsKeys(), acfMockHandler([new \GuzzleHttp\Exception\ConnectException('no route', new \GuzzleHttp\Psr7\Request('POST', Turnstile::VERIFY_URL))]));

    expect($closed->verify('token-b'))->toBeFalse();
});

it('logs a refused secret key, which is the site owner\'s mistake', function () {
    $turnstile = new Turnstile(acfTsKeys(), acfMockHandler([acfTsOk(false, ['invalid-input-secret'])]));

    expect($turnstile->verify('token'))->toBeFalse()
        ->and(AcfTestCore::$events[0][2])->toContain('invalid-input-secret')
        ->and(AcfTestCore::$events[0][2])->not->toContain(ACF_TS_SECRET);
});

it('answers locally under api.fake_api: the pass keys pass, the fail keys fail', function () {
    config(['cms.settings.aCloudflare.api' => ['fake_api' => true]]);

    expect((new Turnstile(acfTsKeys(null, null, '', 'pass')))->verify(TurnstileKeys::DUMMY_TOKEN))->toBeTrue()
        ->and((new Turnstile(acfTsKeys(null, null, '', 'fail')))->verify(TurnstileKeys::DUMMY_TOKEN))->toBeFalse();
});

it('renders the widget once with the script, an optional action and nothing a CMS parser would touch', function () {
    $turnstile = new Turnstile(acfTsKeys());
    $first = $turnstile->widget('login');
    $second = $turnstile->widget('bad action!');

    expect($first)->toContain('class="cf-turnstile"')
        ->and($first)->toContain('data-sitekey="' . ACF_TS_SITE . '"')
        ->and($first)->toContain('data-action="login"')
        ->and($first)->toContain(Turnstile::SCRIPT_URL)
        ->and($second)->not->toContain('data-action')
        ->and($second)->not->toContain(Turnstile::SCRIPT_URL);

    foreach (['[+', '[[', '[!', '{{', ACF_TS_SECRET] as $needle) {
        expect($first)->not->toContain($needle);
    }
});

it('adds the pipe to cms.auth.pipeline.login once, keeping a flat list under *', function () {
    config(['cms.auth.pipeline' => ['App\Pipes\First']]);

    acfTsProvider($this->app);
    acfTsProvider($this->app);

    expect(config('cms.auth.pipeline'))->toBe(['*' => ['App\Pipes\First'], 'login' => [TurnstilePipe::class]])
        ->and((new LoginPipeline($this->app))->pipesFor('login'))->toBe(['App\Pipes\First', TurnstilePipe::class])
        ->and((new LoginPipeline($this->app))->pipesFor('loginById'))->toBe(['App\Pipes\First']);
});

it('keeps keyed pipelines and adds nothing when Turnstile is switched off', function () {
    config(['cms.auth.pipeline' => ['login' => ['App\Pipes\Sso']]]);
    acfTsProvider($this->app);

    expect(config('cms.auth.pipeline.login'))->toBe(['App\Pipes\Sso', TurnstilePipe::class]);

    $this->app = acfReset();
    config(['cms.auth.pipeline' => [], 'cms.settings.aCloudflare' => ['turnstile' => ['enabled' => false]]]);
    acfTsProvider($this->app);

    expect(config('cms.auth.pipeline'))->toBe([]);
});

it('logs in as before when no keys are configured', function () {
    Turnstile::$managerRequest = true;
    acfTsProvider($this->app);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([], $history));

    $user = acfTsLogin($this->app, ['username' => 'admin', 'password' => 'secret-pass'], $reached);

    expect($user)->toBe('user')->and($reached)->toBeTrue()->and($history)->toBe([]);
});

it('lets a manager login with a genuine token through and refuses one without', function () {
    Turnstile::$managerRequest = true;
    acfTsProvider($this->app);
    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([acfTsOk(), acfTsOk(false, ['invalid-input-response'])], $history));

    expect(acfTsLogin($this->app, ['username' => 'admin', 'password' => 'pw-1', Turnstile::FIELD => 'good'], $reached))->toBe('user')
        ->and($reached)->toBeTrue();

    $refused = null;

    try {
        acfTsLogin($this->app, ['username' => 'admin', 'password' => 'pw-2', Turnstile::FIELD => 'bad'], $reached);
    } catch (ServiceActionException $e) {
        $refused = $e->getMessage();
    }

    expect($refused)->toBe(Lang::get('turnstile_failed'))->and($reached)->toBeFalse();

    try {
        acfTsLogin($this->app, ['username' => 'admin', 'password' => 'pw-3'], $reached);
    } catch (ServiceActionException) {
    }

    expect($reached)->toBeFalse()->and($history)->toHaveCount(2);

    // The attempt carries the password: it must never reach the log.
    foreach (AcfTestCore::$events as $event) {
        expect($event[2])->not->toContain('pw-');
    }
});

it('leaves social callbacks, front-end and programmatic logins alone; aSocial forms only when opted in', function () {
    acfTsProvider($this->app);
    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([acfTsOk(false)], $history));

    Turnstile::$managerRequest = false;
    expect(acfTsLogin($this->app, ['social' => true, 'username' => 'u']))->toBe('user')
        ->and(acfTsLogin($this->app, ['username' => 'u', 'password' => 'p']))->toBe('user')
        ->and(acfTsLogin($this->app, ['username' => 'u', 'password' => 'p', 'social' => false]))->toBe('user')
        ->and($history)->toBe([]);

    config(['cms.settings.aCloudflare.turnstile.forms' => ['asocial' => true]]);
    $_POST[Turnstile::FIELD] = 'posted-token';

    expect(fn () => acfTsLogin($this->app, ['username' => 'u', 'password' => 'p', 'social' => false]))
        ->toThrow(ServiceActionException::class);

    parse_str((string) $history[0]->getBody(), $form);
    expect($form['response'])->toBe('posted-token');
});

it('checks a manager login even when the POST claims to be a social callback', function () {
    Turnstile::$managerRequest = true;
    acfTsProvider($this->app);
    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([], $history));

    foreach (['1', true] as $social) {
        expect(fn () => acfTsLogin($this->app, ['username' => 'admin', 'password' => 'p', 'social' => $social]))
            ->toThrow(ServiceActionException::class);
    }

    expect($history)->toBe([]);
});

it('renders the widget and the login POST patch on OnManagerLoginFormRender only with keys', function () {
    $provider = acfTsProvider($this->app);
    $provider->boot();
    $events = $this->app->make('events');

    expect(array_filter((array) $events->dispatch('evolution.OnManagerLoginFormRender', [[]])))->toBe([]);

    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    $html = implode('', array_filter((array) $events->dispatch('evolution.OnManagerLoginFormRender', [[]])));

    expect($html)->toContain('data-sitekey="1x00000000000000000000AA"')
        ->and($html)->toContain('data-action="login"')
        ->and($html)->toContain("body.indexOf('ajax=1&username=') === 0")
        ->and($html)->toContain('cf-turnstile-response')
        ->and($html)->toContain('window.turnstile.reset()');

    foreach (['[+', '[[', '[!', '{{'] as $needle) {
        expect($html)->not->toContain($needle);
    }
});

it('adds a checkout rule through sCommerce.CheckoutValidationRules only when opted in, by reference', function () {
    $provider = acfTsProvider($this->app);
    $provider->boot();
    $events = $this->app->make('events');
    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);

    $rules = ['products' => ['array']];
    $events->dispatch(TurnstileHooks::SCOMMERCE_RULES, [['data' => [], 'rules' => &$rules, 'context' => 'quick']]);
    expect($rules)->toBe(['products' => ['array']]);

    config(['cms.settings.aCloudflare.turnstile.forms' => ['scommerce' => true]]);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([acfTsOk(false)]));
    $events->dispatch(TurnstileHooks::SCOMMERCE_RULES, [['data' => [], 'rules' => &$rules, 'context' => 'checkout']]);

    expect($rules)->toHaveKey(Turnstile::FIELD)
        ->and($rules[Turnstile::FIELD][0])->toBe('required');

    $failed = null;
    $rules[Turnstile::FIELD][2](Turnstile::FIELD, 'bad', function ($message) use (&$failed) {
        $failed = $message;
    });

    expect($failed)->toBe(Lang::get('turnstile_failed'));
});

it('boots without aSocial, sCommerce or Latte installed and never loads the Latte extension', function () {
    $provider = acfTsProvider($this->app);
    $provider->boot();
    $this->app->bind(TurnstileHooks::LATTE_ENGINE, static fn () => new class {
        public array $added = [];

        public function addExtension($extension): void
        {
            $this->added[] = $extension;
        }
    });

    $engine = $this->app->make(TurnstileHooks::LATTE_ENGINE);

    expect($engine->added)->toBe([])
        ->and(class_exists('Latte\Extension'))->toBeFalse()
        ->and(class_exists(LatteExtension::class))->toBeFalse()
        ->and(class_exists('Elcreator\aSocial\Support\Credentials'))->toBeFalse()
        ->and(class_exists('Seiger\sCommerce\sCommerce'))->toBeFalse();
});

it('compiles @turnstile in Blade and serves the cfTurnstile snippet', function () {
    $compiler = new Illuminate\View\Compilers\BladeCompiler(new Illuminate\Filesystem\Filesystem(), acfTempDir());
    $this->app->instance('blade.compiler', $compiler);
    TurnstileHooks::register($this->app, $this->app->make('events'));

    expect($compiler->compileString('@turnstile'))->toBe('<?php echo \\' . Turnstile::class . '::render(); ?>')
        ->and($compiler->compileString("@turnstile('checkout')"))->toBe('<?php echo \\' . Turnstile::class . "::render('checkout'); ?>")
        ->and(Turnstile::snippet(['action' => 'contact']))->toBe('');

    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);

    expect(Turnstile::snippet(['action' => 'contact']))->toContain('data-action="contact"')
        ->and(is_callable(Turnstile::class . '::snippet'))->toBeTrue();
});

it('validates FormLister fields: passes while off, refuses a bad token when on', function () {
    expect(FormListerRule::validate(null, ''))->toBeTrue();

    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    $this->app->instance(Turnstile::HANDLER, acfMockHandler([acfTsOk(false), acfTsOk()]));

    expect(FormListerRule::validate(null, 'bad'))->toBeFalse()
        ->and(FormListerRule::validate(new stdClass(), 'good'))->toBeTrue();
});

it('the doctor recommends turning the core captcha off once Turnstile is on', function () {
    $items = static fn () => collect((new OriginCheck(['REMOTE_ADDR' => '203.0.113.9'], null, null, false))->local())->keyBy('key');

    expect($items()->has('turnstile'))->toBeFalse();

    config(['cms.settings.aCloudflare.turnstile.test_keys' => 'pass']);
    AcfTestCore::$config['use_captcha'] = '1';
    expect($items()['turnstile']['status'])->toBe('warn')
        ->and($items()['turnstile']['text'])->toBe(Lang::get('origin_turnstile_captcha'));

    AcfTestCore::$config['use_captcha'] = '0';
    expect($items()['turnstile']['status'])->toBe('ok');
});

it('saves keys from the manager only with acloudflare_manage', function () {
    $web = $this->dir . '/public';
    mkdir($web . '/core/custom', 0777, true);
    $keys = new TurnstileKeys('', $this->dir . '/keys/t.json', $web, $web . '/core', static fn () => null, '');
    $actions = new Actions(acfEdgeTokens(), acfEdgeZones());

    AcfTestCore::$permissions = ['acloudflare'];
    expect(fn () => $actions->saveTurnstileKeys(ACF_TS_SITE, ACF_TS_SECRET, $keys))->toThrow(ActionException::class);

    AcfTestCore::$permissions = ['acloudflare', 'acloudflare_manage'];
    expect(fn () => $actions->saveTurnstileKeys(ACF_TS_SITE, '', $keys))->toThrow(ActionException::class);

    $state = $actions->saveTurnstileKeys(ACF_TS_SITE, ACF_TS_SECRET, $keys);

    expect($state['source'])->toBe('file')
        ->and($state['site_key'])->toBe(ACF_TS_SITE)
        ->and($state)->not->toHaveKey('secret_key')
        ->and(json_encode($state))->not->toContain(ACF_TS_SECRET);
});
