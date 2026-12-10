<?php

namespace Elcreator\aCloudflare\Edge;

use DateTimeInterface;
use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * The `acloudflare.edge` binding, aCloudflare's side of the soft contract with aAnalytics (and
 * anyone else): callers check `app()->bound('acloudflare.edge')` and `contractVersion()`.
 *
 * Construction does no IO. No method throws. `blockIp` / `unblockIp` call Cloudflare; `edgeStats`
 * does only on a cache miss in a console or manager request (else null); the rest answer from the
 * request and local state, so they are safe on a front-end request.
 * A caller of the binding is automatic by definition: `blockIp` obeys `security.auto_respond`.
 */
class EdgeService
{
    public const BINDING = 'acloudflare.edge';

    public const CONTRACT_VERSION = 1;

    /** acf_state key C08 keeps current: `{zones: {<zone id>: {active: bool}}}` for the HTML cache rule. */
    public const CACHE_RULE_STATE = 'html_cache_rule';

    public const SOURCE = 'contract';

    /** @param array<string, mixed>|null $server null reads $_SERVER at call time */
    public function __construct(
        private ?array $server = null,
        private ?IpActions $actions = null,
        private ?ZoneMap $zones = null,
        private ?TokenCheck $tokenCheck = null,
        private ?GraphQl $graphql = null,
        private ?bool $live = null,
    ) {
    }

    public function contractVersion(): int
    {
        return self::CONTRACT_VERSION;
    }

    /**
     * The request came through Cloudflare: the early hook applied (it checked the peer), or the
     * peer itself is a Cloudflare address. A header alone proves nothing.
     */
    public function isProxiedRequest(): bool
    {
        try {
            $server = $this->server();

            if (!empty($server[EdgeEnvironment::PEER])) {
                return true;
            }

            return EdgeEnvironment::inRanges((string) ($server['REMOTE_ADDR'] ?? ''), EdgeRanges::load());
        } catch (\Throwable) {
            return false;
        }
    }

    /** Whether the HTML cache rule is live for the host's zone (any zone when null). */
    public function htmlEdgeCached(?string $host = null): bool
    {
        try {
            $state = State::get(self::CACHE_RULE_STATE);
            $zones = is_array($state['zones'] ?? null) ? $state['zones'] : [];

            if ($host === null || trim($host) === '') {
                foreach ($zones as $zone) {
                    if (($zone['active'] ?? false) === true) {
                        return true;
                    }
                }

                return false;
            }

            $zone = $this->zones()->zoneForHost($host);

            return $zone !== null && (($zones[$zone]['active'] ?? false) === true);
        } catch (\Throwable) {
            return false;
        }
    }

    /** `CF-IPCountry` as an ISO code (`T1` = Tor), only on a proxied request; null for `XX` or none. */
    public function visitorCountry(): ?string
    {
        if (!$this->isProxiedRequest()) {
            return null;
        }

        $country = strtoupper(trim((string) ($this->server()['HTTP_CF_IPCOUNTRY'] ?? '')));

        return preg_match('/^[A-Z][A-Z0-9]$/', $country) && $country !== 'XX' ? $country : null;
    }

    /**
     * blockIp could succeed: auto-respond on, a token, a zone, ranges to guard with, and no cached
     * token check saying IP Access Rules are not allowed. Never calls Cloudflare.
     */
    public function canBlock(): bool
    {
        try {
            if (Config::autoRespond() === 'off' || !$this->actions()->configured() || EdgeRanges::load() === []) {
                return false;
            }

            $cached = ($this->tokenCheck ??= new TokenCheck(null, $this->zones()))->cached();

            return ($cached['features']['ip_actions'] ?? true) !== false;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Block or challenge one address on every mapped zone, with an expiry (the default when null,
     * capped at `security.max_ttl`). With auto-respond `challenge`, a block becomes a challenge;
     * with it off nothing is placed and the request is kept as a suggestion.
     */
    public function blockIp(string $ip, string $mode, string $note, ?int $ttlSeconds): bool
    {
        try {
            $mode = strtolower(trim($mode));

            if (!isset(IpActions::MODES[$mode])) {
                return false;
            }

            $auto = Config::autoRespond();

            if ($auto === 'off') {
                $address = EdgeEnvironment::ip($ip);

                if ($address !== null && $this->actions()->policy()->refusal($address, false) === null) {
                    Suggestions::add(['ip' => $address, 'mode' => $mode, 'score' => null, 'kinds' => [], 'ttl' => $ttlSeconds, 'note' => $note], time());
                }

                return false;
            }

            if ($auto === 'challenge') {
                $mode = 'challenge';
            }

            return $this->actions()->place($ip, $mode, $note, $ttlSeconds, self::SOURCE)['ok'];
        } catch (\Throwable) {
            return false;
        }
    }

    /** Lift the automatic rules for an address; a person's rule stays. True when none is left. */
    public function unblockIp(string $ip): bool
    {
        try {
            return $this->actions()->lift($ip, IpActions::AUTOMATIC, self::SOURCE);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Edge traffic for a range from GraphQL Analytics: `{from, to, host, zones, requests,
     * cached_requests, uncached_requests, bytes, cached_bytes, threats, page_views, cache_ratio,
     * bandwidth_ratio, dataset hourly|daily, source}`. Figures are zone-wide (`$host` picks its
     * zone; null sums every mapped zone). `page_views` is what compares with human pageviews:
     * `requests` include assets. Ranges up to 72 h use hourly rows (rounded to hours), longer ones
     * daily rows (whole UTC days). Null when unknown: no zone, a refusal, or a cache miss outside
     * a console/manager request.
     *
     * @return array<string, mixed>|null
     */
    public function edgeStats(DateTimeInterface $from, DateTimeInterface $to, ?string $host): ?array
    {
        try {
            if ($host === null || trim($host) === '') {
                $zones = $this->zones()->zoneIds();
                $host = null;
            } else {
                $zone = $this->zones()->zoneForHost($host);
                $zones = $zone !== null ? [$zone] : [];
            }

            $stats = ($this->graphql ??= new GraphQl(null, $this->zones()))->range($from, $to, $zones, $this->live ?? self::backend());

            if ($stats === null) {
                return null;
            }

            return [
                'from' => $from->format(DATE_ATOM),
                'to' => $to->format(DATE_ATOM),
                'host' => $host,
                'zones' => $zones,
            ] + $stats + ['source' => 'cloudflare'];
        } catch (\Throwable) {
            return null;
        }
    }

    /** A console or manager request: one that may wait on Cloudflare. */
    private static function backend(): bool
    {
        if (defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true) {
            return true;
        }

        try {
            $app = \Illuminate\Container\Container::getInstance();

            return method_exists($app, 'runningInConsole') && $app->runningInConsole();
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function server(): array
    {
        return $this->server ?? $_SERVER;
    }

    private function actions(): IpActions
    {
        return $this->actions ??= IpActions::make();
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }
}
