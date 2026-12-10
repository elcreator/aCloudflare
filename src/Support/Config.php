<?php

namespace Elcreator\aCloudflare\Support;

/**
 * Typed access to `cms.settings.aCloudflare`.
 *
 * Defaults live here as well as in `config/aCloudflare.php`: the core's config merge replaces
 * whole top-level keys, so a site override of `limits` may lack keys the package relies on.
 */
final class Config
{
    public const KEY = 'cms.settings.aCloudflare';

    public static function get(string $key, $default = null)
    {
        try {
            return config(self::KEY . '.' . $key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    public static function isEnabled(): bool
    {
        return (bool) static::get('enable', true);
    }

    public static function limit(string $key, $default = 0)
    {
        return static::get('limits.' . $key, $default);
    }

    public static function queueDriver(): string
    {
        $driver = strtolower(trim((string) static::get('queue.driver', 'auto')));

        return in_array($driver, ['auto', 'system', 'stask'], true) ? $driver : 'auto';
    }

    public static function parallelism(): int
    {
        return max(1, (int) static::limit('parallelism', 2));
    }

    public static function staleAfter(): int
    {
        return max(60, (int) static::limit('stale_after', 900));
    }

    public static function mcpEnabled(): bool
    {
        return (bool) static::get('mcp.enabled', true);
    }
}
