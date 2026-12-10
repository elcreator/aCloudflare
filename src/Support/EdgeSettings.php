<?php

namespace Elcreator\aCloudflare\Support;

use Composer\Autoload\ClassLoader;
use RuntimeException;

/**
 * Files the early hook reads: the real-IP toggle and the cached Cloudflare ranges, both in
 * `core/custom/config/aCloudflare/`. Files, not config or DB rows: at `autoload.files` time
 * neither the config repository nor the database exists, and `EVO_CORE_PATH` is not defined yet.
 */
final class EdgeSettings
{
    private static ?string $dir = null;

    /** Tests point this elsewhere; null restores the default. */
    public static function useDir(?string $dir): void
    {
        self::$dir = $dir === null ? null : Paths::slash($dir);
    }

    public static function dir(): string
    {
        return self::$dir ?? self::core() . 'custom/config/aCloudflare/';
    }

    public static function toggleFile(): string
    {
        return self::dir() . 'realip.php';
    }

    public static function rangesFile(): string
    {
        return self::dir() . 'ips.php';
    }

    /** Off until the file says otherwise (the settings page or doctor writes it). */
    public static function enabled(): bool
    {
        $file = self::toggleFile();

        if (!is_file($file)) {
            return false;
        }

        $value = self::read($file);

        return $value === true || (is_array($value) && ($value['enabled'] ?? false) === true);
    }

    /** @throws RuntimeException when the file cannot be written */
    public static function setEnabled(bool $enabled): void
    {
        self::write(self::toggleFile(), ['enabled' => $enabled], 'aCloudflare real visitor IP from CF-Connecting-IP (only from Cloudflare peers).');
    }

    /** `require` a PHP file returning a value; null when it is missing or broken. */
    public static function read(string $file): mixed
    {
        if (!is_file($file)) {
            return null;
        }

        try {
            return (static fn () => require $file)();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Atomic write of `<?php return [...];`, then an opcache reset of the file so the next request sees it.
     *
     * @throws RuntimeException
     */
    public static function write(string $file, array $data, string $comment): void
    {
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create ' . $dir);
        }

        $php = "<?php\n\n// " . $comment . " Written by the package.\nreturn " . var_export($data, true) . ";\n";
        $temp = $dir . '/.' . pathinfo($file, PATHINFO_FILENAME) . '-' . bin2hex(random_bytes(6)) . '.php';

        if (@file_put_contents($temp, $php, LOCK_EX) === false || !@rename($temp, $file)) {
            @unlink($temp);
            throw new RuntimeException('Cannot write ' . $file);
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }

    /**
     * `EVO_CORE_PATH` when defined; early on, the parent of Composer's vendor dir (sturdier than
     * counting directories up from this file, which breaks on a symlinked path-repository install).
     */
    private static function core(): string
    {
        if (defined('EVO_CORE_PATH')) {
            return Paths::core();
        }

        if (class_exists(ClassLoader::class, false) && method_exists(ClassLoader::class, 'getRegisteredLoaders')) {
            foreach (array_keys(ClassLoader::getRegisteredLoaders()) as $vendor) {
                $core = dirname((string) $vendor);

                if (is_dir($core . '/custom') || is_file($core . '/bootstrap.php')) {
                    return Paths::slash($core);
                }
            }
        }

        return Paths::core();
    }
}
