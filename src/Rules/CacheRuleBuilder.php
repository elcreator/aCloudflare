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

    /** Browser TTL mode for "Bypass cache" (UNVERIFIED against the API schema; docs also list bypass_by_default). */
    public const BROWSER_BYPASS = 'bypass';

    /**
     * @param list<string> $hosts the zone's hosts this site serves
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $bypass
     * @return array<string, mixed>
     */
    public function html(array $hosts, array $bypass, int $edgeTtl): array
    {
        return [
            'ref' => self::REF_HTML,
            'description' => self::DESCRIPTION_PREFIX . 'HTML cache, managed by the aCloudflare package (edits are overwritten)',
            'expression' => $this->expression($hosts, $bypass),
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
     * @param list<string> $hosts
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $bypass
     */
    public function expression(array $hosts, array $bypass): string
    {
        $parts = ['http.request.method eq "GET"', self::hostClause($hosts)];
        $carve = [];

        foreach ($bypass['paths'] ?? [] as $path) {
            $carve[] = str_ends_with($path, '*')
                ? 'starts_with(http.request.uri.path, ' . self::quote(substr($path, 0, -1)) . ')'
                : 'http.request.uri.path eq ' . self::quote($path);
        }

        foreach ($bypass['cookies'] ?? [] as $cookie) {
            $carve[] = 'http.cookie contains ' . self::quote($cookie);
        }

        foreach ($bypass['query_params'] ?? [] as $param) {
            // utm_* matches any utm_ name; a plain name is matched with its "=", so "page" does not catch "homepage=".
            $carve[] = 'http.request.uri.query contains ' . self::quote(str_ends_with($param, '*') ? substr($param, 0, -1) : $param . '=');
        }

        if ($carve !== []) {
            $parts[] = 'not (' . implode(' or ', $carve) . ')';
        }

        return '(' . implode(' and ', $parts) . ')';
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
