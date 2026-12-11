<?php

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;

/**
 * Shared setup for the suite. Helpers are prefixed `acf` so they never collide with another
 * package's.
 *
 * The package's tables come from its **real migrations**; the core tables it touches are declared
 * here with only the columns it uses.
 */

/** The package's migration files, in run order. */
function acfMigrations(): array
{
    $files = glob(dirname(__DIR__) . '/database/migrations/*.php') ?: [];
    sort($files);

    return $files;
}

function acfBoot(): void
{
    static $booted = false;

    if ($booted) {
        return;
    }

    $booted = true;

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Illuminate\Events\Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $GLOBALS['acfCapsule'] = $capsule;

    acfFreshApp();
    acfCreateCmsTables($capsule);

    foreach (acfMigrations() as $file) {
        (require $file)->up();
    }
}

/** A new test application as the global container, sharing the one in-memory database. */
function acfFreshApp(): AcfTestApp
{
    /** @var Capsule $capsule */
    $capsule = $GLOBALS['acfCapsule'];

    $app = new AcfTestApp();
    $app->instance('db', $capsule->getDatabaseManager());
    $app->instance('db.schema', $capsule->schema());
    $app->instance('translator', new AcfTestTranslator());
    $app->bind('config', static fn () => AcfTestCore::config());
    Container::setInstance($app);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);

    return $app;
}

/** The core tables aCloudflare touches, reduced to the columns it uses. */
function acfCreateCmsTables(Capsule $capsule): void
{
    $schema = $capsule->schema();

    $schema->create('permissions_groups', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name', 100)->unique();
        $table->string('lang_key', 100)->nullable();
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });

    $schema->create('permissions', function (Blueprint $table) {
        $table->increments('id');
        $table->string('key', 100)->unique();
        $table->string('name', 100)->nullable();
        $table->string('lang_key', 100)->nullable();
        $table->unsignedInteger('group_id')->nullable();
        $table->boolean('disabled')->default(false);
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });

    $schema->create('role_permissions', function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('role_id');
        $table->string('permission', 100);
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });

    $schema->create('system_cli_tasks', function (Blueprint $table) {
        $table->increments('id');
        $table->string('uuid', 36)->unique();
        $table->string('type', 64)->default('');
        $table->string('target', 191)->default('');
        $table->string('requested_version', 191)->default('');
        $table->string('status', 32)->default('queued');
        $table->string('step', 64)->default('');
        $table->unsignedSmallInteger('progress')->default(0);
        $table->string('message', 255)->default('');
        $table->text('payload_json')->nullable();
        $table->text('result_json')->nullable();
        $table->unsignedInteger('created_by')->nullable();
        $table->string('locked_by', 191)->default('');
        $table->unsignedInteger('attempt_count')->default(0);
        $table->dateTime('lease_expires_at')->nullable();
        $table->string('worker_host', 191)->default('');
        $table->integer('worker_pid')->nullable();
        $table->string('error_code', 64)->default('');
        $table->string('catalog_snapshot_hash', 64)->default('');
        $table->text('requested_by_snapshot')->nullable();
        $table->dateTime('started_at')->nullable();
        $table->dateTime('heartbeat_at')->nullable();
        $table->dateTime('cancellation_requested_at')->nullable();
        $table->dateTime('finished_at')->nullable();
        $table->dateTime('created_at')->nullable();
        $table->dateTime('updated_at')->nullable();
    });
}

/** Put the world back between tests; returns the fresh test application. */
function acfReset(): AcfTestApp
{
    acfBoot();
    AcfTestCore::reset();

    foreach (['acf_purge_jobs', 'acf_ip_actions', 'acf_state', 'system_cli_tasks'] as $table) {
        if (Schema::hasTable($table)) {
            Capsule::table($table)->delete();
        }
    }

    return acfFreshApp();
}
