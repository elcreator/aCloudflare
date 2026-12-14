<?php

use Elcreator\aCloudflare\Console\JobHandler;
use Elcreator\aCloudflare\aCloudflareServiceProvider;
use EvolutionCMS\Services\SystemTasks\SystemTaskRegistry;

beforeEach(function () {
    $this->app = acfReset();
    SystemTaskRegistry::forget(JobHandler::TYPE);
});

afterEach(function () {
    SystemTaskRegistry::forget(JobHandler::TYPE);
});

it('merges its configuration under cms.settings.aCloudflare, keeping what the site overrode', function () {
    config(['cms.settings.aCloudflare' => ['limits' => ['parallelism' => 4]]]);

    (new aCloudflareServiceProvider($this->app))->register();

    expect(config('cms.settings.aCloudflare.limits.parallelism'))->toBe(4)
        ->and(config('cms.settings.aCloudflare.enable'))->toBeTrue()
        ->and(config('cms.settings.aCloudflare.queue.driver'))->toBe('auto');
});

it('registers the job task type as concurrent, gated by the acloudflare permission', function () {
    (new aCloudflareServiceProvider($this->app))->register();

    expect(SystemTaskRegistry::has(JobHandler::TYPE))->toBeTrue()
        ->and(SystemTaskRegistry::mode(JobHandler::TYPE))->toBe(SystemTaskRegistry::MODE_CONCURRENT)
        ->and(SystemTaskRegistry::parallelism(JobHandler::TYPE))->toBe(2)
        ->and(SystemTaskRegistry::permissions(JobHandler::TYPE))->toBe(['acloudflare'])
        ->and(SystemTaskRegistry::label(JobHandler::TYPE))->toBe('aCloudflare job');
});

it('does not register the task type twice', function () {
    (new aCloudflareServiceProvider($this->app))->register();
    $first = SystemTaskRegistry::definition(JobHandler::TYPE);

    (new aCloudflareServiceProvider($this->app))->register();

    expect(SystemTaskRegistry::definition(JobHandler::TYPE))->toBe($first);
});

it('boots: translations, a translator fallback and the manager module', function () {
    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $translator = $this->app->make('translator');

    expect($translator->namespaces)->toHaveKey('aCloudflare')
        ->and($translator->fallback)->toBe('en')
        ->and($this->app->modules)->toHaveCount(1)
        ->and($this->app->modules[0][0])->toBe('aCloudflare')
        ->and($this->app->modules[0][2])->toBeIn(aCloudflareServiceProvider::MODULE_ICONS)
        ->and(is_file($this->app->modules[0][1]))->toBeTrue();
});

it('registers no module when switched off', function () {
    config(['cms.settings.aCloudflare' => ['enable' => false]]);

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->modules)->toBe([]);
});

it('boots in the console too, where it would register the sTask worker', function () {
    $this->app->console = true;

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->modules)->toHaveCount(1);
});

it('loads without sMultisite and eMCP, with or without sTask', function () {
    // A full CMS build (ci/) may carry sTask in core/vendor; the suite's own core does not.
    $sTask = class_exists('Seiger\sTask\Workers\BaseWorker');

    expect(class_exists('Seiger\sMultisite\sMultisiteServiceProvider'))->toBeFalse()
        ->and(interface_exists('EvolutionCMS\eMCP\Contracts\ToolProvider'))->toBeFalse()
        // The sTask worker is file-guarded: without sTask the class simply does not exist.
        ->and(class_exists('Elcreator\aCloudflare\Workers\JobWorker'))->toBe($sTask);

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect(SystemTaskRegistry::has(JobHandler::TYPE))->toBeTrue();
});

it('requires nothing but PHP and the CMS', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($composer['require']))->toBe(['php', 'evolution-cms/evolution'])
        ->and($composer['type'])->toBe('evolutioncms-plugin')
        ->and($composer['license'])->toBe('GPL-3.0-or-later')
        ->and($composer['autoload']['psr-4'])->toBe(['Elcreator\\aCloudflare\\' => 'src/'])
        ->and($composer['extra']['laravel']['providers'])->toBe([aCloudflareServiceProvider::class])
        ->and($composer['suggest'])->toHaveKeys(['seiger/smultisite', 'seiger/stask', 'evolution-cms/emcp']);

    foreach ($composer['autoload']['files'] as $file) {
        expect(is_file(dirname(__DIR__, 2) . '/' . $file))->toBeTrue();
    }
});

it('loads its early file once and without the CMS', function () {
    expect(defined('ACLOUDFLARE_EARLY_LOADED'))->toBeTrue();

    $result = require dirname(__DIR__, 2) . '/src/early.php';

    expect($result)->toBeNull();
});

it('registers the purge job, the per-request collector and the CLI commands', function () {
    \Illuminate\Console\Application::forgetBootstrappers();
    \Elcreator\aCloudflare\Queue\Jobs::forget(\Elcreator\aCloudflare\Purge\Purger::JOB);
    \Elcreator\aCloudflare\Queue\Jobs::forget('ip_action');
    \Elcreator\aCloudflare\Queue\Jobs::forget('rules_sync');

    $provider = new aCloudflareServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    $bootstrappers = (new ReflectionProperty(\Illuminate\Console\Application::class, 'bootstrappers'))->getValue();
    $artisan = new class {
        public array $resolved = [];

        public function resolveCommands($commands): void
        {
            $this->resolved = array_merge($this->resolved, (array) $commands);
        }
    };

    foreach ($bootstrappers as $bootstrapper) {
        $bootstrapper($artisan);
    }

    $collector = $this->app->make(\Elcreator\aCloudflare\Purge\PurgeCollector::class);

    expect(\Elcreator\aCloudflare\Queue\Jobs::has('purge'))->toBeTrue()
        ->and(\Elcreator\aCloudflare\Queue\Jobs::has('redirects_sync'))->toBeTrue()
        ->and($this->app->make(\Elcreator\aCloudflare\Purge\PurgeCollector::class))->toBe($collector)
        ->and($artisan->resolved)->toBe([
            \Elcreator\aCloudflare\Console\PurgeCommand::class,
            \Elcreator\aCloudflare\Console\StatusCommand::class,
            \Elcreator\aCloudflare\Console\IpsCommand::class,
            \Elcreator\aCloudflare\Console\ExpireCommand::class,
            \Elcreator\aCloudflare\Console\RulesCommand::class,
            \Elcreator\aCloudflare\Console\RedirectsCommand::class,
            \Elcreator\aCloudflare\Console\DoctorCommand::class,
            \Elcreator\aCloudflare\Console\ServerCommand::class,
            \Elcreator\aCloudflare\Console\DemoCommand::class,
        ])
        ->and(\Elcreator\aCloudflare\Queue\Jobs::has('rules_sync'))->toBeTrue()
        ->and(\Elcreator\aCloudflare\Queue\Jobs::has('ip_action'))->toBeTrue()
        ->and($this->app->make('events')->hasListeners('aAnalytics.ThreatDetected'))->toBeTrue()
        ->and($this->app->make('events')->hasListeners('aAnalytics.ThreatCleared'))->toBeTrue();

    \Illuminate\Console\Application::forgetBootstrappers();
});

it('picks the menu icon the installed Tabler set has, else Font Awesome', function (array $svgs, string $icon) {
    $dir = sys_get_temp_dir() . '/acloudflare-tabler-' . bin2hex(random_bytes(4));
    mkdir($dir);
    foreach ($svgs as $svg) {
        file_put_contents($dir . '/' . $svg . '.svg', '<svg/>');
    }
    $provider = new class(new Illuminate\Container\Container(), $dir) extends aCloudflareServiceProvider {
        public function __construct($app, private string $dir)
        {
            parent::__construct($app);
        }

        public function icon(): string
        {
            return $this->moduleIcon();
        }

        protected function tablerSvgDir(): ?string
        {
            return $this->dir;
        }
    };

    try {
        expect($provider->icon())->toBe($icon);
    } finally {
        array_map('unlink', glob($dir . '/*.svg') ?: []);
        rmdir($dir);
    }
})->with([
    'current Tabler set' => [['brand-cloudflare', 'cloud'], 'tabler-brand-cloudflare'],
    'older Tabler set' => [['cloud'], 'tabler-cloud'],
    'no Tabler SVG' => [[], 'fa fa-cloud'],
]);

it('prefers a Tabler icon the installed set has', function () {
    $package = 'secondnetwork/blade-tabler-icons';
    if (!class_exists(Composer\InstalledVersions::class) || !Composer\InstalledVersions::isInstalled($package)) {
        $this->markTestSkipped('blade-tabler-icons is not installed.');
    }

    $svg = Composer\InstalledVersions::getInstallPath($package) . '/resources/svg/' . substr(aCloudflareServiceProvider::MODULE_ICONS[0], 7) . '.svg';

    expect(is_file($svg))->toBeTrue();
});
