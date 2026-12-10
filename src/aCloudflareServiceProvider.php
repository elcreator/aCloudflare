<?php

namespace Elcreator\aCloudflare;

use Elcreator\aCloudflare\Console\JobHandler;
use Elcreator\aCloudflare\Console\PurgeCommand;
use Elcreator\aCloudflare\Console\StatusCommand;
use Elcreator\aCloudflare\Integrations\Integrations;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\PurgeJob;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Queue\STaskQueue;
use Elcreator\aCloudflare\Support\Config;
use EvolutionCMS\ServiceProvider;

class aCloudflareServiceProvider extends ServiceProvider
{
    /** The manager menu entry, and the name the route prefix is derived from. */
    public const MODULE_NAME = 'aCloudflare';

    /** Font Awesome icon of the menu entry (the manager ships FA 5 free). */
    public const MODULE_ICON = 'fa fa-cloud';

    private const REGISTRY = 'EvolutionCMS\Services\SystemTasks\SystemTaskRegistry';

    public function register(): void
    {
        // In register(), not boot(): the task registration reads it, and the task worker resolves
        // handlers before any boot method has run.
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aCloudflare.php', 'cms.settings.aCloudflare');

        $this->registerTaskType();

        // In register(): the task worker resolves jobs before any boot method has run.
        Jobs::register(Purger::JOB, PurgeJob::class);
        $this->app->singleton(PurgeCollector::class);
        $this->app->singleton(DocumentEvents::class, static fn () => new DocumentEvents());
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

        $this->commands([PurgeCommand::class, StatusCommand::class]);

        $this->registerListeners();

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
     * The manager menu entry and its routes. `registerRoutingModule()` refuses outside the
     * backend, so the routes exist only where a manager session can reach them.
     */
    protected function registerManagerModule(): void
    {
        if (!method_exists($this->app, 'registerRoutingModule')) {
            return;
        }

        $this->app->registerRoutingModule(self::MODULE_NAME, __DIR__ . '/Http/routes.php', self::MODULE_ICON);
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
        Integrations::register($events);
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
}
