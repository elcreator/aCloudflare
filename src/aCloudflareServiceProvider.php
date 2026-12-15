<?php

namespace Elcreator\aCloudflare;

use Elcreator\aCloudflare\Analytics\Widget;
use Elcreator\aCloudflare\Console\DemoCommand;
use Elcreator\aCloudflare\Console\DoctorCommand;
use Elcreator\aCloudflare\Console\ExpireCommand;
use Elcreator\aCloudflare\Console\IpsCommand;
use Elcreator\aCloudflare\Console\JobHandler;
use Elcreator\aCloudflare\Console\PurgeCommand;
use Elcreator\aCloudflare\Console\RedirectsCommand;
use Elcreator\aCloudflare\Console\RulesCommand;
use Elcreator\aCloudflare\Console\ServerCommand;
use Elcreator\aCloudflare\Console\StatusCommand;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Edge\IpActionJob;
use Elcreator\aCloudflare\Edge\ThreatListener;
use Elcreator\aCloudflare\Images\CfImage;
use Elcreator\aCloudflare\Images\ImageHooks;
use Elcreator\aCloudflare\Integrations\Integrations;
use Elcreator\aCloudflare\Edge\UncachedHeader;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Listeners\FileEvents;
use Elcreator\aCloudflare\Mcp\Registration;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\PurgeJob;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Queue\STaskQueue;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Elcreator\aCloudflare\Redirects\RedirectSyncJob;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Rules\RuleSyncJob;
use Elcreator\aCloudflare\Security\Turnstile;
use Elcreator\aCloudflare\Security\TurnstileHooks;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\EdgeSettings;
use EvolutionCMS\ServiceProvider;
use Illuminate\Http\Request;

class aCloudflareServiceProvider extends ServiceProvider
{
    /** The manager menu entry, and the name the route prefix is derived from. */
    public const MODULE_NAME = 'aCloudflare';

    /**
     * Menu icons, best first: Tabler names need their SVG in the installed blade-tabler-icons, the
     * last one is Font Awesome 5 for a manager without them (3.6 no longer loads Font Awesome).
     */
    public const MODULE_ICONS = ['tabler-brand-cloudflare', 'tabler-cloud', 'fa fa-cloud'];

    private const REGISTRY = 'EvolutionCMS\Services\SystemTasks\SystemTaskRegistry';

    public function register(): void
    {
        // In register(), not boot(): the task registration reads it, and the task worker resolves
        // handlers before any boot method has run.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aCloudflare.php', 'cms.settings.aCloudflare');

        $this->registerTaskType();

        // In register(): the task worker resolves jobs before any boot method has run.
        Jobs::register(Purger::JOB, PurgeJob::class);
        Jobs::register(IpActionJob::NAME, IpActionJob::class);
        Jobs::register(RuleSync::JOB, RuleSyncJob::class);
        Jobs::register(RedirectSync::JOB, RedirectSyncJob::class);
        $this->app->singleton(PurgeCollector::class);
        $this->app->singleton(DocumentEvents::class, static fn () => new DocumentEvents());
        $this->app->singleton(FileEvents::class, static fn () => new FileEvents());

        $this->trustCloudflareProxies();
        $this->bindEdge();

        // In register(): the login runs before boot-time listeners could add anything. No IO here;
        // the pipe looks the keys up at login time and passes everything without them.
        if (Config::isEnabled() && Config::turnstileEnabled()) {
            TurnstileHooks::addPipe();
        }
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', 'aCloudflare');
        $this->loadViewsFrom(dirname(__DIR__) . '/views', 'aCloudflare');

        $this->ensureTranslationFallback();

        if (!Config::isEnabled()) {
            return;
        }

        if ($this->inBackend()) {
            // Touches the DB: console and manager only, never a cost on the front end.
            STaskQueue::ensureRegistered();
        }

        $this->commands([PurgeCommand::class, StatusCommand::class, IpsCommand::class, ExpireCommand::class, RulesCommand::class, RedirectsCommand::class, DoctorCommand::class, ServerCommand::class, DemoCommand::class]);
        $this->scheduleCommands();

        $this->registerListeners();

        // Not gated on the backend: eMCP serves its tools from its own (non-manager) endpoint.
        Registration::register($this->app);

        $this->registerManagerModule();
    }

    /**
     * Declare `acloudflare.job` to the CMS task queue.
     *
     * Unconditional and in register(): the consumer is `system:task-worker`, a CLI process with
     * no manager session; gated on the backend, queued jobs would fail with TASK_TYPE_NOT_ALLOWED.
     * `concurrent`, because a purge retry must never wait behind a site update. The label is a
     * literal: translating in register() would load the group before boot() adds our namespace.
     */
    protected function registerTaskType(): void
    {
        $registry = self::REGISTRY;

        if (!class_exists($registry) || !class_exists(JobHandler::class) || $registry::has(JobHandler::TYPE)) {
            return;
        }

        $registry::register(JobHandler::TYPE, JobHandler::class, [
            'mode' => $registry::MODE_CONCURRENT,
            'parallelism' => Config::parallelism(),
            'permissions' => ['acloudflare'],
            'label' => 'aCloudflare job',
        ]);
    }

    /**
     * So `request()->ip()` agrees with `REMOTE_ADDR` (aSocial, eMCP, sApi read the Request). Only
     * with the real-IP toggle on, merged with proxies the site trusts already. Only For and Proto:
     * Cloudflare passes client-sent X-Forwarded-Host/Port through.
     */
    protected function trustCloudflareProxies(): void
    {
        try {
            if (!Config::isEnabled() || !EdgeSettings::enabled() || !class_exists(Request::class)) {
                return;
            }

            $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO;
            $current = Request::getTrustedHeaderSet();

            Request::setTrustedProxies(
                array_values(array_unique(array_merge(Request::getTrustedProxies(), EdgeRanges::load()))),
                $current > 0 ? $current | $headers : $headers
            );
        } catch (\Throwable) {
            // The Request keeps its own idea of the client IP.
        }
    }

    /**
     * The contract binding for aAnalytics and others. Only when the package is on, so a caller's
     * `app()->bound()` check is the whole test. Constructing it does no IO.
     */
    protected function bindEdge(): void
    {
        if (!Config::isEnabled()) {
            return;
        }

        $this->app->singleton(EdgeService::BINDING, static fn () => new EdgeService());
        $this->app->alias(EdgeService::BINDING, EdgeService::class);
    }

    /**
     * Through the CMS scheduler (`schedule:run`): `cloudflare:ips` daily, `cloudflare:expire`
     * every five minutes, `cloudflare:rules --refresh` hourly (`rules.auto_refresh`). Each added once per Schedule, also when the Schedule was resolved
     * before this boot.
     */
    protected function scheduleCommands(): void
    {
        $class = 'Illuminate\Console\Scheduling\Schedule';

        if (!class_exists($class)) {
            return;
        }

        $add = static function ($schedule): void {
            $present = [];

            foreach ($schedule->events() as $event) {
                $present[(string) ($event->description ?? '')] = true;
            }

            if (!isset($present[IpsCommand::NAME])) {
                $schedule->command(IpsCommand::NAME)->dailyAt('04:17')->withoutOverlapping()->name(IpsCommand::NAME);
            }

            if (!isset($present[ExpireCommand::NAME])) {
                $schedule->command(ExpireCommand::NAME)->everyFiveMinutes()->withoutOverlapping()->name(ExpireCommand::NAME);
            }

            if (Config::rulesAutoRefresh() && !isset($present[RulesCommand::NAME])) {
                $schedule->command(RulesCommand::NAME, ['--refresh'])->hourlyAt(23)->withoutOverlapping()->name(RulesCommand::NAME);
            }
        };

        $this->app->afterResolving($class, $add);

        if ($this->app->resolved($class)) {
            $add($this->app->make($class));
        }
    }

    /**
     * The manager menu entry and its routes. `registerRoutingModule()` refuses outside the
     * backend, so the routes exist only where a manager session can reach them.
     */
    protected function registerManagerModule(): void
    {
        if (!method_exists($this->app, 'registerRoutingModule')) {
            return;
        }

        $this->app->registerRoutingModule(self::MODULE_NAME, __DIR__ . '/Http/routes.php', $this->moduleIcon());
    }

    /**
     * On every request, not only the manager: the scheduled publish sync fires OnDocPublished on
     * front-end requests too. Registration touches neither the DB nor files; that waits for an event.
     */
    protected function registerListeners(): void
    {
        try {
            $events = $this->app->make('events');
        } catch (\Throwable) {
            return;
        }

        $this->app->make(DocumentEvents::class)->register($events);
        $this->app->make(FileEvents::class)->register($events);
        Integrations::register($events);
        (new ThreatListener())->register($events);
        (new UncachedHeader())->register($events);
        (new Widget())->register($events);

        // Images: no IO until a template renders one.
        ImageHooks::register($this->app);

        if (method_exists($this->app, 'addSnippet')) {
            $this->addSnippet(CfImage::SNIPPET, CfImage::class . '::snippet');
        }

        if (Config::turnstileEnabled()) {
            TurnstileHooks::register($this->app, $events);

            if (method_exists($this->app, 'addSnippet')) {
                $this->addSnippet(TurnstileHooks::SNIPPET, Turnstile::class . '::snippet');
            }
        }
    }

    protected function inBackend(): bool
    {
        $console = method_exists($this->app, 'runningInConsole') && $this->app->runningInConsole();

        return $console || (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true);
    }

    /**
     * Give the translator a fallback when the CMS has not set one, so a manager language this
     * package ships no file for renders English instead of raw keys.
     */
    protected function ensureTranslationFallback(): void
    {
        try {
            $translator = $this->app['translator'];
        } catch (\Throwable) {
            return;
        }

        if (!is_object($translator) || !method_exists($translator, 'getFallback') || !method_exists($translator, 'setFallback')) {
            return;
        }

        if ((string) $translator->getFallback() !== '') {
            return;
        }

        $fallback = trim((string) config('app.fallback_locale', 'en'));

        $translator->setFallback($fallback !== '' ? $fallback : 'en');
    }

    /** The first of MODULE_ICONS the manager can draw: `svg()` throws on a Tabler name the installed set lacks. */
    protected function moduleIcon(): string
    {
        $dir = function_exists('svg') ? $this->tablerSvgDir() : null;
        foreach (self::MODULE_ICONS as $icon) {
            if (!str_starts_with($icon, 'tabler-')) {
                return $icon;
            }
            if ($dir !== null && is_file($dir . '/' . substr($icon, 7) . '.svg')) {
                return $icon;
            }
        }

        return 'fa fa-cube';
    }

    protected function tablerSvgDir(): ?string
    {
        $package = 'secondnetwork/blade-tabler-icons';
        if (!class_exists(\Composer\InstalledVersions::class) || !\Composer\InstalledVersions::isInstalled($package)) {
            return null;
        }
        $path = \Composer\InstalledVersions::getInstallPath($package);

        return $path === null ? null : $path . '/resources/svg';
    }
}
