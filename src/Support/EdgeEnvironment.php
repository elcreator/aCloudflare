<?php

namespace Elcreator\aCloudflare\Support;

/**
 * The real visitor IP and scheme behind Cloudflare, worked out from `$_SERVER` alone.
 *
 * Runs from `src/early.php` (Composer `autoload.files`), before `define.inc.php` fixes the scheme
 * and `EVO_SITE_URL` and before the session cookie is configured, so nothing here may touch the
 * container, config or the DB. `apply()` is pure, for tests; `boot()` is the thin global wrapper.
 *
 * Headers are believed only when the peer (`REMOTE_ADDR`) is inside Cloudflare's ranges: anyone
 * can send `CF-Connecting-IP` straight to an origin that is not firewalled. When nginx `real_ip`
 * already rewrote `REMOTE_ADDR` to the visitor, the peer is not Cloudflare and nothing changes.
 */
final class EdgeEnvironment
{
    /** Where the original peer is kept; its presence also means "already applied". */
    public const PEER = 'CF_PEER_ADDR';

    /**
     * FrankenPHP worker mode: `autoload.files` runs once per worker, not per request. Call this
     * at the start of every request instead (see AGENTS.md / README).
     */
    public static function boot(): void
    {
        if (self::isCli(PHP_SAPI)) {
            return;
        }

        try {
            $_SERVER = self::handle($_SERVER, PHP_SAPI, EdgeSettings::enabled(), static fn () => EdgeRanges::load());
        } catch (\Throwable) {
            // Never break a request over this: the headers simply stay as the server set them.
        }
    }

    /**
     * The guarded entry: nothing for CLI or when the toggle is off. Ranges are loaded lazily so a
     * switched-off site pays no file read.
     *
     * @param array<string, mixed> $server
     * @param callable(): list<string> $ranges
     * @return array<string, mixed>
     */
    public static function handle(array $server, string $sapi, bool $enabled, callable $ranges): array
    {
        if (self::isCli($sapi) || !$enabled) {
            return $server;
        }

        return self::apply($server, $ranges());
    }

    public static function isCli(string $sapi): bool
    {
        return $sapi === 'cli' || $sapi === 'phpdbg';
    }

    /**
     * @param array<string, mixed> $server
     * @param list<string> $ranges IPv4 and IPv6 CIDRs
     * @return array<string, mixed>
     */
    public static function apply(array $server, array $ranges): array
    {
        if (isset($server[self::PEER])) {
            // A second pass would take the (possibly Cloudflare-hosted, e.g. a Worker) visitor for the peer.
            return $server;
        }

        $peer = (string) ($server['REMOTE_ADDR'] ?? '');

        if (!self::inRanges($peer, $ranges)) {
            return $server;
        }

        $server[self::PEER] = $peer;
        $visitor = self::ip((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));

        // Core ClientIp::fromServer() trusts these ahead of REMOTE_ADDR, unconditionally.
        unset($server['HTTP_CLIENT_IP']);

        if ($visitor !== null) {
            $server['REMOTE_ADDR'] = $visitor;
            $server['HTTP_X_FORWARDED_FOR'] = $visitor;
        } else {
            unset($server['HTTP_X_FORWARDED_FOR']);
        }

        if (self::visitorScheme($server) === 'https') {
            $server['HTTPS'] = 'on';
            $server['SERVER_PORT'] = '443';
            $server['REQUEST_SCHEME'] = 'https';
        }

        return $server;
    }

    /**
     * The scheme the visitor used, from `CF-Visitor: {"scheme":"https"}`; null when absent.
     *
     * @param array<string, mixed> $server
     */
    public static function visitorScheme(array $server): ?string
    {
        $raw = (string) ($server['HTTP_CF_VISITOR'] ?? '');

        if ($raw === '') {
            return null;
        }

        $data = json_decode($raw, true);
        $scheme = is_array($data) ? strtolower((string) ($data['scheme'] ?? '')) : '';

        return in_array($scheme, ['http', 'https'], true) ? $scheme : null;
    }

    /** @param array<string, mixed> $server */
    public static function scheme(array $server): string
    {
        $https = strtolower((string) ($server['HTTPS'] ?? ''));

        return ($https !== '' && $https !== 'off') || strtolower((string) ($server['REQUEST_SCHEME'] ?? '')) === 'https'
            ? 'https'
            : 'http';
    }

    /**
     * FrankenPHP sets `FRANKENPHP_WORKER` for worker scripts (UNVERIFIED against a live worker).
     *
     * @param array<string, mixed> $server
     */
    public static function workerMode(array $server): bool
    {
        $env = getenv('FRANKENPHP_WORKER');

        return !empty($server['FRANKENPHP_WORKER']) || ($env !== false && $env !== '');
    }

    /** @param list<string> $ranges */
    public static function inRanges(string $ip, array $ranges): bool
    {
        $ip = self::ip($ip);

        if ($ip === null) {
            return false;
        }

        foreach ($ranges as $cidr) {
            if (self::cidrMatch($ip, (string) $cidr)) {
                return true;
            }
        }

        return false;
    }

    /** An IPv4 or IPv6 CIDR (a bare address counts as a /32 or /128); invalid ranges never match. */
    public static function cidrMatch(string $ip, string $cidr): bool
    {
        $ip = self::ip($ip);
        $parsed = self::parseCidr($cidr);

        if ($ip === null || $parsed === null) {
            return false;
        }

        [$network, $bits] = $parsed;
        $address = inet_pton($ip);

        if ($address === false || strlen($address) !== strlen($network)) {
            return false;
        }

        $bytes = intdiv($bits, 8);

        if (substr($address, 0, $bytes) !== substr($network, 0, $bytes)) {
            return false;
        }

        $rest = $bits % 8;

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($address[$bytes]) & $mask) === (ord($network[$bytes]) & $mask);
    }

    /**
     * @return array{string, int}|null packed network and prefix length
     */
    public static function parseCidr(string $cidr): ?array
    {
        $cidr = trim($cidr);
        [$address, $bits] = array_pad(explode('/', $cidr, 2), 2, null);

        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $packed = inet_pton((string) $address);
        $max = strlen((string) $packed) * 8;

        if ($bits === null) {
            return [$packed, $max];
        }

        if (!ctype_digit((string) $bits) || (int) $bits > $max) {
            return null;
        }

        return [$packed, (int) $bits];
    }

    /** A valid IP, IPv4-mapped IPv6 (`::ffff:a.b.c.d`) unwrapped to IPv4; null otherwise. */
    public static function ip(string $value): ?string
    {
        $value = trim($value);

        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        if (stripos($value, '::ffff:') === 0 && filter_var(substr($value, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return substr($value, 7);
        }

        return $value;
    }
}
