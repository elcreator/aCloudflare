<?php

namespace Elcreator\aCloudflare\Rules;

/**
 * Builds the cache rules of the `http_request_cache_settings` phase. Pure: no IO, so the preview
 * and the request body come from the same call.
 *
 * The HTML rule makes anonymous `GET` requests on the zone's own hosts eligible for cache, with an
 * edge TTL that overrides the origin (the core sends `Cache-Control: private, must-revalidate` on
 * every page) and the browser TTL bypassed, so a purge reaches visitors at once. Everything in the
 * bypass registry is carved out with `not (...)`: a request the rule does not match is simply not
 * cached, which is Cloudflare's default for HTML.
 *
 * Only Free-plan operators are used (`eq`, `in`, `contains`, `starts_with`): no regex `matches`.
 * Cloudflare field names live here and nowhere else.
 */
final class CacheRuleBuilder
{
    public const PHASE = 'http_request_cache_settings';

    public const ACTION = 'set_cache_settings';

    /** Fixed refs: how the package recognises its own rules and never touches anyone else's. */
    public const REF_HTML = 'acloudflare_html';

    public const REF_STATIC = 'acloudflare_static';

    public const REFS = [self::REF_HTML, self::REF_STATIC];

    public const DESCRIPTION_PREFIX = '[aCloudflare] ';

    /** Rules on the origin response, before Cloudflare stores it (Cache Response Rules). */
    public const RESPONSE_PHASE = 'http_response_cache_settings';

    public const REF_UNCACHED = 'acloudflare_uncached';

    public const RESPONSE_REFS = [self::REF_UNCACHED];

    /** Sent by {@see \Elcreator\aCloudflare\Edge\UncachedHeader} on pages of documents Evo does not cache. */
    public const UNCACHED_HEADER = 'X-Acf-Cache';

    public const UNCACHED_VALUE = 'bypass';

    /** Cloudflare's documented maximum length of a rule expression (rules language, every plan). */
    public const MAX_EXPRESSION = 4096;

    /** Browser TTL mode for "Bypass cache" (UNVERIFIED against the API schema; docs also list bypass_by_default). */
    public const BROWSER_BYPASS = 'bypass';

    /**
     * The response rule: a response marked with {@see UNCACHED_HEADER} is not stored at the edge
     * (`no-store` for Cloudflare only: visitors get the origin's own headers, `Set-Cookie` included).
     * Checked on the zone: Cloudflare matches the lowercased name, whatever case the origin sends.
     *
     * @return array<string, mixed>
     */
    public function uncached(): array
    {
        return [
            'ref' => self::REF_UNCACHED,
            'description' => self::DESCRIPTION_PREFIX . 'pages of documents Evo does not cache (' . self::UNCACHED_HEADER . ' header), managed by the aCloudflare package (edits are overwritten)',
            'expression' => 'http.response.headers["' . strtolower(self::UNCACHED_HEADER) . '"][0] eq "' . self::UNCACHED_VALUE . '"',
            'action' => 'set_cache_control',
            'action_parameters' => ['no-store' => ['operation' => 'set', 'cloudflare_only' => true]],
            'enabled' => true,
        ];
    }

    /**
     * @param list<string> $hosts the zone's hosts this site serves
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $bypass
     * @param string|null $expression one already built (see {@see PathPlan}); default: the excluding shape
     * @return array<string, mixed>
     */
    public function html(array $hosts, array $bypass, int $edgeTtl, ?string $expression = null): array
    {
        return [
            'ref' => self::REF_HTML,
            'description' => self::DESCRIPTION_PREFIX . 'HTML cache, managed by the aCloudflare package (edits are overwritten)',
            'expression' => $expression ?? $this->expression($hosts, $bypass),
            'action' => self::ACTION,
            'action_parameters' => [
                'cache' => true,
                'edge_ttl' => ['mode' => 'override_origin', 'default' => max(1, $edgeTtl)],
                'browser_ttl' => ['mode' => self::BROWSER_BYPASS],
            ],
            'enabled' => true,
        ];
    }

    /**
     * Static files for origins that send no `Cache-Control`.
     *
     * @param list<string> $hosts
     * @param list<string> $extensions
     * @return array<string, mixed>
     */
    public function staticFiles(array $hosts, array $extensions, int $edgeTtl, int $browserTtl): array
    {
        $extensions = array_values(array_unique(array_filter(
            array_map(static fn ($e) => strtolower(ltrim(trim((string) $e), '.')), $extensions),
            static fn ($e) => preg_match('/^[a-z0-9]{1,10}$/', $e) === 1
        )));
        sort($extensions);

        return [
            'ref' => self::REF_STATIC,
            'description' => self::DESCRIPTION_PREFIX . 'static file TTL, managed by the aCloudflare package (edits are overwritten)',
            'expression' => '(' . self::hostClause($hosts) . ' and http.request.uri.path.extension in ' . self::set($extensions) . ')',
            'action' => self::ACTION,
            'action_parameters' => [
                'cache' => true,
                'edge_ttl' => ['mode' => 'override_origin', 'default' => max(1, $edgeTtl)],
                'browser_ttl' => ['mode' => 'override_origin', 'default' => max(1, $browserTtl)],
            ],
            'enabled' => true,
        ];
    }

    /**
     * Two shapes for the path part, the rest is the same. Without `$allow` the rule lists what is
     * not cached: `not (excluded paths or cookies or query parameters)`, and `$keep` (exact paths a
     * person wants cached) escapes the excluded prefixes. With `$allow` it lists the only paths that
     * are cached, and only cookies and query parameters are carved out.
     *
     * @param list<string> $hosts
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $bypass
     * @param list<string>|null $allow exact paths, or prefixes ending in `*`
     * @param list<string> $keep exact paths
     */
    public function expression(array $hosts, array $bypass, ?array $allow = null, array $keep = []): string
    {
        // A URL purge is evaluated against the rule as a PURGE request: a GET-only rule evicts nothing.
        $parts = ['http.request.method in {"GET" "PURGE"}', self::hostClause($hosts)];
        $visitor = [];

        foreach ($bypass['cookies'] ?? [] as $cookie) {
            $visitor[] = self::clause('cookies', $cookie);
        }

        foreach ($bypass['query_params'] ?? [] as $param) {
            $visitor[] = self::clause('query_params', $param);
        }

        $paths = $allow !== null ? [] : self::pathClauses($bypass['paths'] ?? []);

        if ($allow !== null) {
            $parts[] = self::group(self::pathClauses($allow));
        } elseif ($keep !== [] && $paths !== []) {
            $parts[] = '(' . self::group(self::pathClauses($keep)) . ' or not ' . self::group($paths, true) . ')';
            $paths = [];
        }

        $carve = [...$paths, ...$visitor];

        if ($carve !== []) {
            $parts[] = 'not (' . implode(' or ', $carve) . ')';
        }

        return '(' . implode(' and ', $parts) . ')';
    }

    /**
     * Exact paths in one `in {...}` set (one `eq` when alone), prefixes as `starts_with`.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function pathClauses(array $paths): array
    {
        $exact = [];
        $clauses = [];

        foreach ($paths as $path) {
            if (str_ends_with($path, '*')) {
                $clauses[] = self::clause('paths', $path);
            } else {
                $exact[] = $path;
            }
        }

        if (count($exact) === 1) {
            array_unshift($clauses, 'http.request.uri.path eq ' . self::quote($exact[0]));
        } elseif ($exact !== []) {
            array_unshift($clauses, 'http.request.uri.path in ' . self::set($exact));
        }

        return $clauses;
    }

    /** One exclusion as it appears in the expression; an exact path is a member of the path set. */
    public static function clause(string $kind, string $value): string
    {
        $prefix = str_ends_with($value, '*');

        return match ($kind) {
            'cookies' => 'http.cookie contains ' . self::quote($value),
            // utm_* matches any utm_ name; a plain name is matched with its "=", so "page" does not catch "homepage=".
            'query_params' => 'http.request.uri.query contains ' . self::quote($prefix ? substr($value, 0, -1) : $value . '='),
            default => $prefix ? 'starts_with(http.request.uri.path, ' . self::quote(substr($value, 0, -1)) . ')' : self::quote($value),
        };
    }

    /** Whether a path is covered by an entry (exact, or a prefix ending in `*`). */
    public static function covers(string $entry, string $path): bool
    {
        return str_ends_with($entry, '*') ? str_starts_with($path, substr($entry, 0, -1)) : $entry === $path;
    }

    /** @param list<string> $clauses */
    private static function group(array $clauses, bool $always = false): string
    {
        if ($clauses === []) {
            // Never true: every request path starts with a slash.
            return 'http.request.uri.path eq ""';
        }

        return count($clauses) === 1 && !$always ? $clauses[0] : '(' . implode(' or ', $clauses) . ')';
    }

    /** Whether a rule from Cloudflare is one this package made. */
    public static function isOurs(mixed $rule): bool
    {
        return is_array($rule) && in_array((string) ($rule['ref'] ?? ''), self::REFS, true);
    }

    /** A rules-language string literal. */
    public static function quote(string $value): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
    }

    /**
     * The fields that define a rule, key-sorted, so a rule read back from Cloudflare compares
     * equal to the one built here when nothing changed.
     *
     * @return array<string, mixed>
     */
    public static function comparable(array $rule): array
    {
        $keep = array_intersect_key($rule, array_flip(['ref', 'description', 'expression', 'action', 'action_parameters', 'enabled']));
        $keep['enabled'] = (bool) ($keep['enabled'] ?? true);

        return self::sortKeys($keep);
    }

    /** @param list<string> $hosts */
    private static function hostClause(array $hosts): string
    {
        return count($hosts) === 1 ? 'http.host eq ' . self::quote($hosts[0]) : 'http.host in ' . self::set($hosts);
    }

    /** @param list<string> $values */
    private static function set(array $values): string
    {
        return '{' . implode(' ', array_map(self::quote(...), $values)) . '}';
    }

    private static function sortKeys(array $value): array
    {
        ksort($value);

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sortKeys($item);
            }
        }

        return $value;
    }
}
