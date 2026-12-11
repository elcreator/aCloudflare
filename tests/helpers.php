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
    $app->instance('events', new Illuminate\Events\Dispatcher($app));
    // No TLS handshake with a local web server from the suite; tests bind their own certificate.
    $app->instance(Elcreator\aCloudflare\Origin\CertificateCheck::SOURCE, static fn (string $host) => null);
    Elcreator\aCloudflare\Images\CfImage::reset();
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

    $schema->create('site_content', function (Blueprint $table) {
        $table->increments('id');
        $table->unsignedInteger('parent')->default(0);
        $table->string('alias', 245)->default('');
        $table->string('type', 20)->default('document');
        $table->boolean('published')->default(true);
        $table->boolean('deleted')->default(false);
        $table->string('contentType', 50)->default('text/html');
        $table->unsignedInteger('cacheable')->default(1);
        $table->unsignedInteger('template')->default(0);
        $table->string('pagetitle', 255)->default('');
        $table->text('content')->nullable();
    });

    $schema->create('site_templates', function (Blueprint $table) {
        $table->increments('id');
        $table->string('templatename')->default('');
        $table->string('templatealias')->default('');
        $table->text('content')->nullable();
    });

    $schema->create('site_htmlsnippets', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name', 100)->default('');
        $table->text('snippet')->nullable();
    });

    $schema->create('site_snippets', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name', 50)->default('');
        $table->text('snippet')->nullable();
    });

    $schema->create('system_eventnames', function (Blueprint $table) {
        $table->increments('id');
        $table->string('name', 50)->default('');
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

    foreach (['acf_purge_jobs', 'acf_ip_actions', 'acf_state', 'acf_redirects', 'system_cli_tasks', 'site_content', 'site_templates', 'site_htmlsnippets', 'site_snippets', 'system_eventnames'] as $table) {
        if (Schema::hasTable($table)) {
            Capsule::table($table)->delete();
        }
    }

    return acfFreshApp();
}

/** A fresh empty directory under the system temp dir, removed at shutdown. */
function acfTempDir(): string
{
    $dir = str_replace('\\', '/', sys_get_temp_dir()) . '/acf-test-' . bin2hex(random_bytes(6));
    mkdir($dir, 0777, true);

    register_shutdown_function(static function () use ($dir): void {
        if (!is_dir($dir)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    });

    return $dir;
}

/**
 * A Guzzle handler answering from a queue of responses and recording every request.
 *
 * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $responses
 * @param list<\Psr\Http\Message\RequestInterface> $history filled as requests are sent
 */
function acfMockHandler(array $responses, ?array &$history = null): callable
{
    $history = [];
    $mock = new \GuzzleHttp\Handler\MockHandler($responses);

    return static function (\Psr\Http\Message\RequestInterface $request, array $options) use ($mock, &$history) {
        $history[] = $request;

        return $mock($request, $options);
    };
}

/** A Cloudflare v4 JSON response. */
function acfCf(int $status, array $body, array $headers = []): \GuzzleHttp\Psr7\Response
{
    return new \GuzzleHttp\Psr7\Response($status, ['Content-Type' => 'application/json'] + $headers, (string) json_encode($body));
}

function acfCfOk(mixed $result, ?array $info = null): \GuzzleHttp\Psr7\Response
{
    $body = ['success' => true, 'errors' => [], 'messages' => [], 'result' => $result];

    if ($info !== null) {
        $body['result_info'] = $info;
    }

    return acfCf(200, $body);
}

function acfCfError(int $status, int $code, string $message, array $headers = []): \GuzzleHttp\Psr7\Response
{
    return acfCf($status, ['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'messages' => [], 'result' => null], $headers);
}

/** Edge (IP Access Rules) fixtures, shared by IpActionsTest and EdgeContractTest. */
const ACF_EZ1 = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const ACF_EZ2 = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function acfEdgeTokens(?string $token = 'tok-edge'): \Elcreator\aCloudflare\Support\TokenStore
{
    $dir = acfTempDir();

    return new \Elcreator\aCloudflare\Support\TokenStore($dir . '/none.env', '', $dir . '/www', $dir . '/www/core/', static fn () => $token);
}

function acfEdgeZones(array $zones = [ACF_EZ1]): \Elcreator\aCloudflare\Zones\ZoneMap
{
    $map = new \Elcreator\aCloudflare\Zones\ZoneMap(acfTempDir() . '/zones.php', [['key' => 'example.com', 'hosts' => ['example.com']], ['key' => 'shop', 'hosts' => ['shop.example.org']]]);
    $map->save(isset($zones[1]) ? ['shop' => $zones[1]] : [], $zones[0] ?? '');

    return $map;
}

/** A policy with no DNS: `$crawlers` lists addresses that pass as forward-confirmed Googlebot. */
function acfEdgePolicy(array $server = [], ?array $ranges = null, array $crawlers = []): \Elcreator\aCloudflare\Edge\Policy
{
    return new \Elcreator\aCloudflare\Edge\Policy(
        $server,
        $ranges ?? \Elcreator\aCloudflare\Support\EdgeRanges::load(),
        static fn (string $ip) => in_array($ip, $crawlers, true) ? 'crawl-' . str_replace('.', '-', $ip) . '.googlebot.com' : null,
        static fn (string $host) => array_values(array_filter($crawlers, static fn ($ip) => str_contains($host, str_replace('.', '-', $ip)))),
    );
}

function acfBodyOf(\Psr\Http\Message\RequestInterface $request): array
{
    return json_decode((string) $request->getBody(), true);
}

/** A Blade view factory reading the package's views, compiled into a temp dir. */
function acfViews(AcfTestApp $app): void
{
    $files = new Illuminate\Filesystem\Filesystem();
    $compiler = new Illuminate\View\Compilers\BladeCompiler($files, acfTempDir());
    $resolver = new Illuminate\View\Engines\EngineResolver();
    $resolver->register('blade', static fn () => new Illuminate\View\Engines\CompilerEngine($compiler, $files));
    $resolver->register('php', static fn () => new Illuminate\View\Engines\PhpEngine($files));
    $factory = new Illuminate\View\Factory($resolver, new Illuminate\View\FileViewFinder($files, []), $app->make('events'));
    $factory->setContainer($app);
    $factory->addNamespace('aCloudflare', dirname(__DIR__) . '/views');
    $app->instance('view', $factory);
    $app->instance(Illuminate\Contracts\View\Factory::class, $factory);
}
