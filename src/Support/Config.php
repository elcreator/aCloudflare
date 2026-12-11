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

    public static function apiBaseUrl(): string
    {
        $url = rtrim(trim((string) static::get('api.base_url', '')), '/');

        return $url !== '' ? $url : 'https://api.cloudflare.com/client/v4';
    }

    public static function connectTimeout(): float
    {
        return max(1.0, (float) static::get('api.connect_timeout', 5));
    }

    public static function timeout(): float
    {
        return max(1.0, (float) static::get('api.timeout', 20));
    }

    public static function fakeApi(): bool
    {
        return (bool) static::get('api.fake_api', false);
    }

    public static function tokenFile(): string
    {
        return trim((string) static::get('token.file', ''));
    }

    public static function tokenCheckTtl(): int
    {
        return max(0, (int) static::get('token.check_ttl', 3600));
    }

    public static function purgeSiteUrl(): string
    {
        return trim((string) static::get('purge.site_url', ''));
    }

    public static function purgeWindow(): int
    {
        return max(0, (int) static::get('purge.window', 3));
    }

    public static function purgeBatchSize(): int
    {
        return max(1, (int) static::get('purge.batch_size', 30));
    }

    public static function purgeMaxBatches(): int
    {
        return max(1, (int) static::get('purge.max_batches', 10));
    }

    public static function purgeMaxAttempts(): int
    {
        return max(1, (int) static::get('purge.max_attempts', 5));
    }

    /** What a chunk/template/snippet/plugin/TV/module save does: purge (everything), ask (record for the manager), off. */
    public static function layoutChange(): string
    {
        $mode = strtolower(trim((string) static::get('purge.layout_change', 'purge')));

        return in_array($mode, ['purge', 'ask', 'off'], true) ? $mode : 'purge';
    }

    /** off | challenge | block: the strongest edge action taken without a person (true = block). */
    public static function autoRespond(): string
    {
        $value = static::get('security.auto_respond', 'off');

        if ($value === true) {
            return 'block';
        }

        $value = strtolower(trim((string) $value));

        return in_array($value, ['challenge', 'block'], true) ? $value : 'off';
    }

    public static function maxTtl(): int
    {
        return max(60, (int) static::get('security.max_ttl', 604800));
    }

    public static function defaultTtl(): int
    {
        return min(static::maxTtl(), max(60, (int) static::get('security.default_ttl', 86400)));
    }

    /** @return list<string> */
    public static function allowlist(): array
    {
        return self::stringList(static::get('security.allowlist', []));
    }

    /** @return list<string> */
    public static function serverIps(): array
    {
        return self::stringList(static::get('security.server_ips', []));
    }

    public static function verifyBots(): bool
    {
        return (bool) static::get('security.verify_bots', true);
    }

    /** @return list<string> a list or a comma-separated string, trimmed, empties dropped */
    private static function stringList(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $items), static fn ($v) => $v !== ''));
    }

    public static function zonesFile(): string
    {
        $file = trim((string) static::get('zones.file', ''));

        return $file !== '' ? $file : Paths::core() . 'custom/config/aCloudflare/zones.php';
    }
}
