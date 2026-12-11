<?php

/**
 * Test bootstrap: stubs what the CMS would define at boot instead of booting it. The database is
 * in-memory SQLite with the few core tables the package touches, plus the package's real
 * migrations (see tests/acf-helpers.php).
 */

require __DIR__ . '/autoload.php';

if (!defined('IN_MANAGER_MODE')) {
    define('IN_MANAGER_MODE', false);
    define('IN_INSTALL_MODE', false);
    define('EVO_API_MODE', false);
}

/** A translator that knows nothing: every lookup echoes the key, as in an unbooted worker. */
final class AcfTestTranslator
{
    /** @var array<string, string> */
    public array $namespaces = [];

    public string $fallback = '';

    public function get($key, array $replace = [], $locale = null)
    {
        return (string) $key;
    }

    public function addNamespace($namespace, $hint): void
    {
        $this->namespaces[$namespace] = $hint;
    }

    public function getFallback(): string
    {
        return $this->fallback;
    }

    public function setFallback($fallback): void
    {
        $this->fallback = (string) $fallback;
    }
}

/**
 * Stands in for `EvolutionCMS\Core` so `evo()` resolves (`EVO_CLASS` is the documented seam).
 * `app()` is this class too, so container questions are passed to the test container.
 */
final class AcfTestCore
{
    public static ?AcfTestCore $instance = null;

    public static ?\Illuminate\Config\Repository $repository = null;

    /** @var array<string, mixed> */
    public static array $config = [];

    /** @var list<string> */
    public static array $permissions = [];

    /** @var list<array{int, int, string, string}> */
    public static array $events = [];

    /** @var list<callable> callbacks handed to deferAfterResponse(), recorded and not run */
    public static array $deferred = [];

    /** @var array<int, string> document id => what makeUrl() answers */
    public static array $urls = [];

    public function getInstance(): self
    {
        return self::$instance ??= new self();
    }

    public function bound(string $abstract): bool
    {
        return \Illuminate\Container\Container::getInstance()->bound($abstract);
    }

    public function make(string $abstract, array $parameters = [])
    {
        return \Illuminate\Container\Container::getInstance()->make($abstract, $parameters);
    }

    public function getConfig($key, $default = null)
    {
        return self::$config[$key] ?? $default;
    }

    public function hasPermission($permission): bool
    {
        return in_array((string) $permission, self::$permissions, true);
    }

    public function logEvent($evtid, $type, $msg, $source = 'Parser')
    {
        self::$events[] = [(int) $evtid, (int) $type, (string) $msg, (string) $source];
    }

    public function deferAfterResponse(callable $callback): void
    {
        self::$deferred[] = $callback;
    }

    /** Run what deferAfterResponse() recorded, as the CMS does after the response. */
    public static function runDeferred(): void
    {
        $callbacks = self::$deferred;
        self::$deferred = [];

        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public function getVersionData($data = null)
    {
        $version = ['version' => '3.5.12'];

        return $data !== null ? ($version[$data] ?? null) : $version;
    }

    public function makeUrl($id, $alias = '', $args = '', $scheme = '')
    {
        return self::$urls[(int) $id] ?? '';
    }

    public static function config(): \Illuminate\Config\Repository
    {
        return self::$repository ??= new \Illuminate\Config\Repository([
            'app' => ['fallback_locale' => 'en'],
        ]);
    }

    public static function reset(): void
    {
        self::$config = [];
        self::$permissions = [];
        self::$events = [];
        self::$deferred = [];
        self::$urls = [];
        self::$repository = null;
    }
}

define('EVO_CLASS', AcfTestCore::class);

/**
 * The test application: a container with the two `EvolutionCMS\Core` methods the provider calls.
 * `registerRoutingModule()` only records, as the real one refuses outside the backend anyway.
 */
final class AcfTestApp extends \Illuminate\Container\Container
{
    /** @var list<array{string, string, string}> */
    public array $modules = [];

    public bool $console = false;

    public function runningInConsole(): bool
    {
        return $this->console;
    }

    public function runningUnitTests(): bool
    {
        return true;
    }

    public function registerRoutingModule($name, $file, $icon = 'fa fa-cube', $hidden = false)
    {
        $this->modules[] = [(string) $name, (string) $file, (string) $icon];

        return count($this->modules);
    }
}

// Loaded from here rather than a `Pest.php`: Pest's root is the borrowed core, which would never
// discover one living in this package.
require __DIR__ . '/acf-helpers.php';
