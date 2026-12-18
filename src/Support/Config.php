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

    /** @return list<string>|null what the simulator grants; null = every permission */
    public static function fakePermissions(): ?array
    {
        $granted = static::get('api.fake_permissions');

        return is_array($granted) ? array_values(array_filter($granted, 'is_string')) : null;
    }

    /**
     * Where a token saved from the manager goes. The default sits next to core/custom/.env and is
     * a dotfile like it: the CMS keeps core/ closed, and servers commonly refuse dotfiles too.
     */
    public static function tokenFile(): string
    {
        $file = trim((string) static::get('token.file', ''));

        return $file !== '' ? $file : Paths::core() . 'custom/acloudflare/.token';
    }

    public static function tokenCheckTtl(): int
    {
        return max(0, (int) static::get('token.check_ttl', 3600));
    }

    public static function turnstileEnabled(): bool
    {
        return (bool) static::get('turnstile.enabled', true);
    }

    /** Where Turnstile keys saved from the manager go; the same default folder as the token. */
    public static function turnstileKeysFile(): string
    {
        $file = trim((string) static::get('turnstile.keys_file', ''));

        return $file !== '' ? $file : Paths::core() . 'custom/acloudflare/.turnstile.json';
    }

    /** pass | fail | challenge, or '' for the real keys. */
    public static function turnstileTestKeys(): string
    {
        $mode = strtolower(trim((string) static::get('turnstile.test_keys', '')));

        return in_array($mode, ['pass', 'fail', 'challenge'], true) ? $mode : '';
    }

    public static function turnstileFailOpen(): bool
    {
        return (bool) static::get('turnstile.fail_open', true);
    }

    public static function turnstileTimeout(): float
    {
        return max(1.0, (float) static::get('turnstile.timeout', 5));
    }

    public static function turnstileTheme(): string
    {
        $theme = strtolower(trim((string) static::get('turnstile.theme', 'auto')));

        return in_array($theme, ['auto', 'light', 'dark'], true) ? $theme : 'auto';
    }

    /** Whether an opt-in form recipe (asocial, scommerce) is on. */
    public static function turnstileForm(string $form): bool
    {
        return (bool) static::get('turnstile.forms.' . $form, false);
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

    /** Whether files the file managers or plugins change are purged by URL. */
    /** Purge a changed product's categories by prefix (with every facet and page) instead of their exact URLs. */
    public static function purgePrefixes(): bool
    {
        return (bool) static::get('purge.prefixes', true);
    }

    /**
     * Purge a changed page with every query string variant of it (by prefix). `auto` follows the
     * CMS: Evo's `cache_type` 2 caches a page per set of GET parameters, so the site serves pages
     * that differ by query string; 1 caches one copy per page.
     */
    public static function purgeQueryVariants(): bool
    {
        $mode = static::get('purge.query_variants', 'auto');

        if (is_bool($mode) || in_array($mode, [0, 1, '0', '1'], true)) {
            return (bool) $mode;
        }

        try {
            return function_exists('evo') && (int) evo()->getConfig('cache_type', 1) === 2;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Requests of 100 prefixes one purge may send before it purges everything instead. */
    public static function purgePrefixRequests(): int
    {
        return max(1, (int) static::get('purge.prefix_requests', 3));
    }

    public static function purgeFiles(): bool
    {
        return (bool) static::get('purge.files', true);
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

    /** Hours "I'm Under Attack" stays on when the caller names none (1-72). */
    public static function panicHours(): int
    {
        return max(1, min(self::panicMaxHours(), (int) static::get('security.panic_hours', 6)));
    }

    /** The longest panic a caller may ask for before the automatic revert. */
    public static function panicMaxHours(): int
    {
        return max(1, min(720, (int) static::get('security.panic_max_hours', 72)));
    }

    /**
     * The login rate limiting rule. Free allows one rule with a 10 s period and a 10 s
     * mitigation timeout (as documented at implementation time): other values are refused by
     * Cloudflare, whose error is shown.
     *
     * @return array{requests: int, period: int, timeout: int}
     */
    public static function loginRate(): array
    {
        $rate = static::get('security.login_rate', []);
        $rate = is_array($rate) ? $rate : [];

        return [
            'requests' => max(1, (int) ($rate['requests'] ?? 5)),
            'period' => max(1, (int) ($rate['period'] ?? 10)),
            'timeout' => max(1, (int) ($rate['timeout'] ?? 10)),
        ];
    }

    /** Seconds the edge keeps a cached HTML page (purges remove it sooner). */
    public static function rulesEdgeTtl(): int
    {
        return max(60, (int) static::get('rules.edge_ttl', 7200));
    }

    /** Every hour, add exclusions of installed packages that a live rule lacks (see RuleSync::refresh()). */
    public static function rulesAutoRefresh(): bool
    {
        return (bool) static::get('rules.auto_refresh', true);
    }

    /** Bypass the cache for requests with utm_* / gclid, so code reading them on the origin still runs. */
    public static function rulesBypassMarketing(): bool
    {
        return (bool) static::get('rules.bypass_marketing', true);
    }

    /**
     * Pages of documents with cacheable=0 carry `X-Acf-Cache: bypass` and the zone gets a response
     * rule that keeps Cloudflare from storing them.
     */
    public static function rulesUncachedHeader(): bool
    {
        return (bool) static::get('rules.uncached_header', true);
    }

    /** Suggest excluding documents that are not text/html (and cacheable=0 when the header is off). */
    public static function rulesDocuments(): bool
    {
        return (bool) static::get('rules.documents', true);
    }

    public static function rulesDocumentsLimit(): int
    {
        return max(0, (int) static::get('rules.documents_limit', 200));
    }

    /** `auto`, `deny` or `allow` (see Rules\PathPlan). */
    public static function rulesPathMode(): string
    {
        $mode = strtolower(trim((string) static::get('rules.path_mode', 'auto')));

        return in_array($mode, ['auto', 'deny', 'allow'], true) ? $mode : 'auto';
    }

    public static function rulesPagesLimit(): int
    {
        return max(0, (int) static::get('rules.pages_limit', 1500));
    }

    public static function rulesMaxExpression(): int
    {
        return max(256, (int) static::get('rules.max_expression', 4096));
    }

    /** @return array{enabled: bool, edge_ttl: int, browser_ttl: int, extensions: list<string>} */
    public static function rulesStatic(): array
    {
        $static = static::get('rules.static', []);
        $static = is_array($static) ? $static : [];
        $extensions = self::stringList($static['extensions'] ?? []);

        return [
            'enabled' => (bool) ($static['enabled'] ?? false),
            'edge_ttl' => max(60, (int) ($static['edge_ttl'] ?? 2592000)),
            'browser_ttl' => max(60, (int) ($static['browser_ttl'] ?? 86400)),
            'extensions' => $extensions !== [] ? $extensions : ['css', 'js', 'mjs', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico', 'woff', 'woff2', 'ttf'],
        ];
    }

    /** @return list<string> a list or a comma-separated string, trimmed, empties dropped */
    private static function stringList(mixed $value): array
    {
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn ($v) => trim((string) $v), $items), static fn ($v) => $v !== ''));
    }

    /** Sync published weblink documents to the edge as redirects. */
    public static function redirectsWeblinks(): bool
    {
        return (bool) static::get('redirects.weblinks', true);
    }

    /** The core answers a weblink with a 302; the edge does the same unless told otherwise. */
    public static function redirectsWeblinkStatus(): int
    {
        $code = (int) static::get('redirects.weblink_status', 302);

        return in_array($code, [301, 302, 303, 307, 308], true) ? $code : 302;
    }

    public static function redirectsWeblinksLimit(): int
    {
        return max(0, (int) static::get('redirects.weblinks_limit', 500));
    }

    /** Log a 301 from the old URL when a document's alias or parent changes. */
    public static function redirectsLogMoves(): bool
    {
        return (bool) static::get('redirects.log_moves', true);
    }

    /** Keep the visitor's query string on the redirect target. */
    public static function redirectsPreserveQuery(): bool
    {
        return (bool) static::get('redirects.preserve_query', true);
    }

    /** Days of aAnalytics 404 hits offered as redirect suggestions. */
    public static function redirectsSuggestionDays(): int
    {
        return max(1, min(365, (int) static::get('redirects.suggestion_days', 30)));
    }

    /** Seconds stored GraphQL Analytics figures count as fresh (a failed fetch is retried after a fifth of it). */
    public static function analyticsCacheTtl(): int
    {
        return max(60, (int) static::get('analytics.cache_ttl', 900));
    }

    /** The dashboard widget on the manager home page. */
    public static function analyticsWidget(): bool
    {
        return (bool) static::get('analytics.widget', true);
    }

    /** Path/cache-status rows read for the cache hit ratio by path group (the busiest first). */
    public static function analyticsPathRows(): int
    {
        return max(10, min(10000, (int) static::get('analytics.path_rows', 1000)));
    }

    public static function zonesFile(): string
    {
        $file = trim((string) static::get('zones.file', ''));

        return $file !== '' ? $file : Paths::core() . 'custom/config/aCloudflare/zones.php';
    }

    /** auto | on | off */
    public static function imagesTransformations(): string
    {
        $mode = strtolower(trim((string) static::get('images.transformations', 'auto')));

        return in_array($mode, ['auto', 'on', 'off'], true) ? $mode : 'auto';
    }

    /** original | webp */
    public static function imagesFallback(): string
    {
        return strtolower(trim((string) static::get('images.fallback', 'original'))) === 'webp' ? 'webp' : 'original';
    }

    /** @return list<int> ascending, unique, 16..8192 */
    public static function imagesWidths(): array
    {
        $widths = static::get('images.widths', [320, 640, 960, 1280, 1920]);
        $widths = array_map('intval', self::stringList(is_array($widths) || is_string($widths) ? $widths : []));
        $widths = array_values(array_unique(array_filter($widths, static fn (int $w) => $w >= 16 && $w <= 8192)));
        sort($widths);

        return $widths;
    }

    public static function imagesQuality(): int
    {
        return max(1, min(100, (int) static::get('images.quality', 85)));
    }

    public static function imagesSizes(): string
    {
        return trim((string) static::get('images.sizes', '100vw'));
    }

    /** @return list<string> */
    public static function imagesDirs(): array
    {
        $dirs = static::get('images.dirs', ['assets/images', 'assets/galleries']);

        return self::stringList(is_array($dirs) || is_string($dirs) ? $dirs : []);
    }

    public static function imagesFreeQuota(): int
    {
        return max(1, (int) static::get('images.free_quota', 5000));
    }

    public static function originCertificateFile(): string
    {
        return trim((string) static::get('origin.certificate_file', ''));
    }

    public static function originTlsAddress(): string
    {
        $address = trim((string) static::get('origin.tls_address', ''));

        return $address !== '' ? $address : '127.0.0.1:443';
    }
}
