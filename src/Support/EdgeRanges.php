<?php

namespace Elcreator\aCloudflare\Support;

use Elcreator\aCloudflare\Api\Client;
use RuntimeException;

/**
 * Cloudflare's edge IP ranges: the cache file written by `cloudflare:ips` (from `GET /ips`), else
 * the copy bundled in `resources/cloudflare-ips.php`, so the early hook works before the first
 * refresh and without outgoing HTTP.
 */
final class EdgeRanges
{
    /** Narrower than these prefixes is refused: a refresh must never trust half the internet. */
    private const MIN_PREFIX = ['ipv4' => 8, 'ipv6' => 16];

    public static function bundledFile(): string
    {
        return dirname(__DIR__, 2) . '/resources/cloudflare-ips.php';
    }

    /**
     * Every CIDR, IPv4 first.
     *
     * @return list<string>
     */
    public static function load(?string $cache = null, ?string $bundled = null): array
    {
        $data = self::data($cache, $bundled);

        return array_merge($data['ipv4'], $data['ipv6']);
    }

    /** cache | bundled */
    public static function source(?string $cache = null): string
    {
        return self::valid(EdgeSettings::read($cache ?? EdgeSettings::rangesFile())) !== null ? 'cache' : 'bundled';
    }

    /**
     * @return array{ipv4: list<string>, ipv6: list<string>, updated: string}
     */
    public static function data(?string $cache = null, ?string $bundled = null): array
    {
        return self::valid(EdgeSettings::read($cache ?? EdgeSettings::rangesFile()))
            ?? self::valid(EdgeSettings::read($bundled ?? self::bundledFile()))
            ?? ['ipv4' => [], 'ipv6' => [], 'updated' => ''];
    }

    /**
     * Fetch `GET /ips` (no auth) and write the cache file. On any doubt the old file stays.
     *
     * @return array{ipv4: list<string>, ipv6: list<string>, updated: string}
     * @throws RuntimeException|\Elcreator\aCloudflare\Api\ApiException
     */
    public static function refresh(?Client $client = null, ?string $cache = null): array
    {
        $client ??= new Client('', Client::handler());
        $result = $client->get('ips')->result;
        $result = is_array($result) ? $result : [];

        $data = self::valid([
            'ipv4' => $result['ipv4_cidrs'] ?? null,
            'ipv6' => $result['ipv6_cidrs'] ?? null,
            'updated' => gmdate(DATE_ATOM),
        ], true);

        if ($data === null) {
            throw new RuntimeException('Cloudflare returned no usable IP ranges');
        }

        EdgeSettings::write($cache ?? EdgeSettings::rangesFile(), $data, 'Cloudflare edge IP ranges from GET /ips.');

        return $data;
    }

    /**
     * The normalised data, or null when either family is missing, empty or (strict) holds a bad entry.
     *
     * @return array{ipv4: list<string>, ipv6: list<string>, updated: string}|null
     */
    private static function valid(mixed $data, bool $strict = false): ?array
    {
        if (!is_array($data)) {
            return null;
        }

        $out = ['ipv4' => [], 'ipv6' => [], 'updated' => (string) ($data['updated'] ?? '')];

        foreach (['ipv4' => 4, 'ipv6' => 16] as $family => $bytes) {
            if (!is_array($data[$family] ?? null) || $data[$family] === []) {
                return null;
            }

            foreach ($data[$family] as $cidr) {
                $parsed = is_string($cidr) && str_contains($cidr, '/') ? EdgeEnvironment::parseCidr($cidr) : null;

                if ($parsed === null || strlen($parsed[0]) !== $bytes || $parsed[1] < self::MIN_PREFIX[$family]) {
                    if ($strict) {
                        return null;
                    }

                    continue;
                }

                $out[$family][] = trim($cidr);
            }

            if ($out[$family] === []) {
                return null;
            }
        }

        return $out;
    }
}
