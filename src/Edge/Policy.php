<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;

/**
 * What may never be blocked or challenged at the edge, whoever asks: Cloudflare's own ranges,
 * private and reserved addresses, the server's own addresses, the allowlist and verified good
 * bots. Only single addresses are accepted, so no range can overlap any of those.
 *
 * Fails closed: with no Cloudflare ranges loaded nothing is allowed.
 */
class Policy
{
    /** Reverse DNS suffixes of crawlers that publish forward-confirmed reverse DNS. */
    public const BOT_SUFFIXES = [
        'googlebot.com', 'google.com', 'search.msn.com', 'applebot.apple.com', 'crawl.yahoo.net',
        'yandex.ru', 'yandex.net', 'yandex.com', 'crawl.baidu.com', 'crawl.baidu.jp',
    ];

    /** @var callable(string): ?string */
    private $reverse;

    /** @var callable(string): list<string> */
    private $forward;

    /**
     * @param array<string, mixed>|null $server the request's server array; null reads $_SERVER
     * @param list<string>|null $ranges Cloudflare ranges; null loads them lazily
     * @param callable(string): ?string|null $reverse PTR lookup (null: gethostbyaddr)
     * @param callable(string): list<string>|null $forward A/AAAA lookup (null: dns_get_record)
     */
    public function __construct(
        private ?array $server = null,
        private ?array $ranges = null,
        ?callable $reverse = null,
        ?callable $forward = null,
    ) {
        $this->reverse = $reverse ?? static function (string $ip): ?string {
            $host = @gethostbyaddr($ip);

            return is_string($host) && $host !== $ip ? $host : null;
        };
        $this->forward = $forward ?? static function (string $host): array {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);

            return array_values(array_filter(array_map(
                static fn ($r) => (string) ($r['ip'] ?? $r['ipv6'] ?? ''),
                is_array($records) ? $records : []
            )));
        };
    }

    /**
     * Why the address may not be acted on (a lang key suffix), or null when it may.
     *
     * @param bool $dns also ask DNS whether it is a verified crawler (never on a front-end request)
     */
    public function refusal(string $ip, bool $dns = true): ?string
    {
        $ip = EdgeEnvironment::ip($ip);

        if ($ip === null) {
            return 'invalid';
        }

        $ranges = $this->ranges();

        if ($ranges === []) {
            return 'no_ranges';
        }

        if (EdgeEnvironment::inRanges($ip, $ranges)) {
            return 'cloudflare';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return 'private';
        }

        if (EdgeEnvironment::inRanges($ip, $this->serverIps($dns))) {
            return 'server';
        }

        if (EdgeEnvironment::inRanges($ip, Config::allowlist())) {
            return 'allowlist';
        }

        if (Signals::isVerifiedBot($ip) || ($dns && Config::verifyBots() && $this->verifiedCrawler($ip))) {
            return 'good_bot';
        }

        return null;
    }

    /** Forward-confirmed reverse DNS under a known crawler domain. */
    public function verifiedCrawler(string $ip): bool
    {
        try {
            $host = strtolower(rtrim((string) ($this->reverse)($ip), '.'));

            if ($host === '' || !$this->crawlerHost($host)) {
                return false;
            }

            $addresses = array_map(static fn ($a) => EdgeEnvironment::ip((string) $a), ($this->forward)($host));

            return in_array($ip, $addresses, true);
        } catch (\Throwable) {
            return false;
        }
    }

    private function crawlerHost(string $host): bool
    {
        foreach (self::BOT_SUFFIXES as $suffix) {
            if (str_ends_with($host, '.' . $suffix)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private function ranges(): array
    {
        try {
            return $this->ranges ??= EdgeRanges::load();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Configured server addresses, the addresses the web server listens on, and (with DNS allowed)
     * the host name's.
     *
     * @return list<string>
     */
    private function serverIps(bool $dns): array
    {
        $server = $this->server ?? $_SERVER;
        $ips = Config::serverIps();

        foreach (['SERVER_ADDR', 'LOCAL_ADDR'] as $key) {
            if (!empty($server[$key])) {
                $ips[] = (string) $server[$key];
            }
        }

        if (!$dns) {
            return $ips;
        }

        try {
            $hostname = gethostname();
            $own = is_string($hostname) && $hostname !== '' ? @gethostbynamel($hostname) : false;

            if (is_array($own)) {
                array_push($ips, ...$own);
            }
        } catch (\Throwable) {
            // No host name addresses: the others still count.
        }

        return $ips;
    }
}
