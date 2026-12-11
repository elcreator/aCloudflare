<?php

namespace Elcreator\aCloudflare\Origin;

use Closure;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * The certificate the origin presents: Cloudflare Origin CA, public or self-signed, its expiry,
 * whether it covers the host, and whether it suits the zone's SSL mode (from the stored settings
 * doctor report, no API call).
 *
 * Asking the public name would return Cloudflare's edge certificate, so the default source talks
 * to the local web server directly (`origin.tls_address`, SNI = the host, no verification) or
 * reads `origin.certificate_file`. The source is a seam: `fn(string $host): string|array|null`
 * returning a PEM or an `openssl_x509_parse()` array.
 */
final class CertificateCheck
{
    /** Container binding for the source (tests bind a closure). */
    public const SOURCE = 'aCloudflare.origin.certificate';

    private const SOON_DAYS = 21;

    /** @var Closure(string): (string|array|null) */
    private Closure $source;

    public function __construct(?Closure $source = null, private ?int $now = null)
    {
        $this->source = $source ?? self::boundSource() ?? static fn (string $host) => self::fetch($host);
    }

    /**
     * @return list<array{key: string, status: string, text: string, snippet?: string}>
     */
    public function check(string $host, ?string $sslMode = null): array
    {
        $sslMode ??= self::sslMode($host);

        try {
            $raw = ($this->source)($host);
            $cert = is_string($raw) && function_exists('openssl_x509_parse') ? @openssl_x509_parse($raw) : $raw;
        } catch (\Throwable) {
            $cert = null;
        }

        if (!is_array($cert) || !isset($cert['validTo_time_t'])) {
            return [self::item('cert', 'unknown', 'origin_cert_unknown', ['address' => Config::originCertificateFile() ?: Config::originTlsAddress()])];
        }

        $type = self::type($cert);
        $days = (int) floor(((int) $cert['validTo_time_t'] - ($this->now ?? time())) / 86400);
        $expires = date('Y-m-d', (int) $cert['validTo_time_t']);
        $issuer = (string) ($cert['issuer']['O'] ?? $cert['issuer']['CN'] ?? '?');
        $covers = $host === '' || self::covers($cert, $host);

        $items = [self::item('cert', $covers ? 'ok' : 'warn', $covers ? 'origin_cert_type_' . $type : 'origin_cert_name', [
            'issuer' => $issuer, 'expires' => $expires, 'host' => $host,
        ])];

        $items[] = match (true) {
            $days < 0 => self::item('cert_expiry', 'bad', 'origin_cert_expired', ['expires' => $expires]),
            $days < self::SOON_DAYS => self::item('cert_expiry', 'warn', 'origin_cert_expires_soon', ['days' => $days, 'expires' => $expires]),
            default => self::item('cert_expiry', 'ok', 'origin_cert_valid', ['days' => $days, 'expires' => $expires]),
        };

        $trusted = $type !== 'self_signed' && $covers && $days >= 0;

        $items[] = match (true) {
            $sslMode === null => self::item('cert_mode', 'unknown', 'origin_cert_mode_unknown'),
            in_array($sslMode, ['strict', 'origin_pull'], true) => $trusted
                ? self::item('cert_mode', 'ok', 'origin_cert_mode_ok', ['mode' => $sslMode], 'aop')
                : self::item('cert_mode', 'bad', 'origin_cert_mode_526', ['mode' => $sslMode]),
            $sslMode === 'full' => $trusted
                ? self::item('cert_mode', 'warn', 'origin_cert_mode_can_strict', ['mode' => $sslMode])
                : self::item('cert_mode', 'warn', 'origin_cert_mode_needs_cert', ['mode' => $sslMode]),
            default => self::item('cert_mode', 'warn', 'origin_cert_mode_unused', ['mode' => $sslMode]),
        };

        return $items;
    }

    /** origin_ca | self_signed | public */
    public static function type(array $cert): string
    {
        $issuer = is_array($cert['issuer'] ?? null) ? $cert['issuer'] : [];
        $text = strtolower(implode(' ', array_map(static fn ($v) => is_array($v) ? implode(' ', $v) : (string) $v, $issuer)));

        if (str_contains($text, 'cloudflare') && str_contains($text, 'origin')) {
            return 'origin_ca';
        }

        if (($cert['issuer'] ?? null) == ($cert['subject'] ?? null)) {
            return 'self_signed';
        }

        return 'public';
    }

    /** Subject alternative names (or the CN) match the host; a wildcard covers one label. */
    public static function covers(array $cert, string $host): bool
    {
        $host = strtolower($host);
        $names = [];

        foreach (explode(',', (string) ($cert['extensions']['subjectAltName'] ?? '')) as $entry) {
            $entry = trim($entry);

            if (stripos($entry, 'DNS:') === 0) {
                $names[] = strtolower(trim(substr($entry, 4)));
            }
        }

        if ($names === [] && is_string($cert['subject']['CN'] ?? null)) {
            $names[] = strtolower($cert['subject']['CN']);
        }

        foreach ($names as $name) {
            if ($name === $host) {
                return true;
            }

            if (str_starts_with($name, '*.') && substr_count($host, '.') >= 2 && substr($host, strpos($host, '.')) === substr($name, 1)) {
                return true;
            }
        }

        return false;
    }

    /** The zone's SSL mode as the settings doctor last read it, or null. */
    public static function sslMode(string $host): ?string
    {
        try {
            $zone = ZoneMap::make()->zoneForHost($host);
            $value = $zone !== null ? (ZoneDoctor::state()[$zone]['items']['ssl']['value'] ?? null) : null;

            return is_string($value) ? $value : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** PEM from `origin.certificate_file`, else from a TLS handshake with the local server. */
    public static function fetch(string $host): ?string
    {
        $file = Config::originCertificateFile();

        if ($file !== '') {
            $pem = is_readable($file) ? @file_get_contents($file) : false;

            return is_string($pem) && $pem !== '' ? $pem : null;
        }

        if (!function_exists('openssl_x509_export') || $host === '') {
            return null;
        }

        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]]);

        $socket = @stream_socket_client('ssl://' . Config::originTlsAddress(), $errno, $error, 3, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return null;
        }

        $params = stream_context_get_params($socket);
        fclose($socket);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;

        return $cert !== null && openssl_x509_export($cert, $pem) ? $pem : null;
    }

    private static function boundSource(): ?Closure
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(self::SOURCE)) {
                $source = $container->make(self::SOURCE);

                return $source instanceof Closure ? $source : null;
            }
        } catch (\Throwable) {
        }

        return null;
    }

    private static function item(string $key, string $status, string $text, array $replace = [], ?string $snippet = null): array
    {
        $item = ['key' => $key, 'status' => $status, 'text' => Lang::get($text, $replace)];

        return $snippet !== null ? $item + ['snippet' => $snippet] : $item;
    }
}
