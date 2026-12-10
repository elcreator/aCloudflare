<?php

namespace Elcreator\aCloudflare\Analytics;

use DateTimeInterface;
use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * Edge traffic from the GraphQL Analytics API, with the datasets a Free zone has: hourly and daily
 * request groups (requests, cached requests, bytes, cached bytes, threats, page views) and the
 * adaptive request groups for the cache status per path.
 *
 * Answers are stored in acf_state and served from there: the manager home page and the module
 * page never wait on Cloudflare; a stale store is refreshed after the response (`refreshLater`).
 * Only the totals query decides that the token lacks Analytics (`denied`): the path query uses
 * another dataset, so any refusal of it only makes the groups unavailable.
 *
 * UNVERIFIED against a live Free zone: dataset and field names, Free retention / query range of
 * the hourly and adaptive datasets, and the cache status values. They live in the constants below.
 */
final class GraphQl
{
    public const STATE = 'analytics';

    /** Cached answers of `range()` (edgeStats), newest kept. */
    public const RANGES_STATE = 'analytics_ranges';

    public const RANGES_KEPT = 30;

    /** Period => days of daily rows it sums (24h comes from the hourly rows). */
    public const PERIODS = ['24h' => 1, '7d' => 7, '30d' => 30];

    /** A range up to this long is answered from hourly rows, longer ones from daily rows. */
    public const HOURLY_MAX = 72 * 3600;

    /** A refresh started less than this long ago is not started again by another request. */
    public const REFRESH_LOCK = 120;

    public const SUM_FIELDS = 'sum { requests cachedRequests bytes cachedBytes threats pageViews }';

    public const TOTALS_QUERY = 'query($zone: String!, $since: Time!, $until: Time!, $dateFrom: Date!, $dateTo: Date!) { viewer { zones(filter: {zoneTag: $zone}) { '
        . 'hours: httpRequests1hGroups(limit: 48, filter: {datetime_geq: $since, datetime_lt: $until}, orderBy: [datetime_ASC]) { dimensions { datetime } ' . self::SUM_FIELDS . ' } '
        . 'days: httpRequests1dGroups(limit: 31, filter: {date_geq: $dateFrom, date_leq: $dateTo}, orderBy: [date_ASC]) { dimensions { date } ' . self::SUM_FIELDS . ' } '
        . '} } }';

    public const HOURLY_QUERY = 'query($zone: String!, $since: Time!, $until: Time!) { viewer { zones(filter: {zoneTag: $zone}) { '
        . 'rows: httpRequests1hGroups(limit: 100, filter: {datetime_geq: $since, datetime_lt: $until}) { ' . self::SUM_FIELDS . ' } } } }';

    public const DAILY_QUERY = 'query($zone: String!, $dateFrom: Date!, $dateTo: Date!) { viewer { zones(filter: {zoneTag: $zone}) { '
        . 'rows: httpRequests1dGroups(limit: 400, filter: {date_geq: $dateFrom, date_leq: $dateTo}) { ' . self::SUM_FIELDS . ' } } } }';

    public const PATHS_QUERY = 'query($zone: String!, $since: Time!, $until: Time!, $limit: Int!) { viewer { zones(filter: {zoneTag: $zone}) { '
        . 'paths: httpRequestsAdaptiveGroups(limit: $limit, filter: {datetime_geq: $since, datetime_lt: $until}, orderBy: [count_DESC]) { count dimensions { clientRequestPath cacheStatus } } '
        . '} } }';

    /** @var \Closure(): int */
    private \Closure $now;

    private ?Client $client;

    public function __construct(
        ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?TokenStore $tokens = null,
        private ?PathGroups $groups = null,
        ?\Closure $now = null,
    ) {
        $this->client = $client;
        $this->now = $now ?? static fn (): int => time();
    }

    /** The container's instance (test seam), else one with the stored token and zone map. */
    public static function make(): self
    {
        try {
            $container = \Illuminate\Container\Container::getInstance();

            if ($container->bound(self::class)) {
                return $container->make(self::class);
            }
        } catch (\Throwable) {
        }

        return new self();
    }

    /**
     * Fetch the figures of every mapped zone (or one) whose store is stale, or all with `$force`.
     *
     * @return list<array{zone: string, status: string, error: ?string}> status ok|denied|failed|fresh
     */
    public function refresh(?string $zone = null, bool $force = false): array
    {
        $zones = $this->zoneMap()->zoneIds();

        if ($zone !== null) {
            $zones = in_array($zone, $zones, true) ? [$zone] : [];
        }

        $stored = self::stored();
        $results = [];

        foreach ($zones as $id) {
            if (!$force && $this->fresh($stored[$id] ?? null)) {
                $results[] = ['zone' => $id, 'status' => 'fresh', 'error' => null];
                continue;
            }

            $entry = $this->fetchZone($id, is_array($stored[$id] ?? null) ? $stored[$id] : null);
            $stored[$id] = $entry;
            $results[] = ['zone' => $id, 'status' => $entry['denied'] ? 'denied' : ($entry['error'] !== null ? 'failed' : 'ok'), 'error' => $entry['error']];
        }

        // Zones no longer mapped are dropped.
        $state = ['zones' => array_intersect_key($stored, array_flip($this->zoneMap()->zoneIds())), 'refreshing_at' => 0];

        try {
            State::put(self::STATE, $state);
        } catch (\Throwable) {
            // Not migrated yet: the answer is still returned.
        }

        return $results;
    }

    /** Some mapped zone has no figures, or older ones than the cache TTL allows. */
    public function stale(): bool
    {
        $stored = self::stored();

        foreach ($this->zoneMap()->zoneIds() as $zone) {
            if (!$this->fresh($stored[$zone] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Refresh after the response when the store is stale and no other request is at it. True when
     * a refresh was scheduled. Never calls Cloudflare itself.
     */
    public function refreshLater(): bool
    {
        try {
            if (!function_exists('evo') || !(($this->tokens ??= new TokenStore())->has() || Config::fakeApi()) || !$this->stale()) {
                return false;
            }

            $state = State::get(self::STATE, []);
            $state = is_array($state) ? $state : [];

            if (($this->now)() - (int) ($state['refreshing_at'] ?? 0) < self::REFRESH_LOCK) {
                return false;
            }

            $state['refreshing_at'] = ($this->now)();
            State::put(self::STATE, $state);

            evo()->deferAfterResponse(function (): void {
                try {
                    $this->refresh();
                } catch (\Throwable) {
                    // A failed background refresh shows as stale figures, never as a broken page.
                }
            });

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, array<string, mixed>> zone id => stored figures */
    public static function stored(): array
    {
        $state = State::get(self::STATE);

        return is_array($state) && is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /** The last totals query of some zone was refused for lack of the Analytics permission. */
    public static function denied(): bool
    {
        foreach (self::stored() as $entry) {
            if (($entry['denied'] ?? false) === true) {
                return true;
            }
        }

        return false;
    }

    /**
     * Totals for a time range over the given zones, summed. Answered from the range cache; on a
     * miss Cloudflare is asked only when `$live`. Null when a zone cannot be answered.
     *
     * @param list<string> $zones
     * @return array<string, mixed>|null
     */
    public function range(DateTimeInterface $from, DateTimeInterface $to, array $zones, bool $live): ?array
    {
        $start = $from->getTimestamp();
        $end = $to->getTimestamp();

        if ($zones === [] || $end <= $start) {
            return null;
        }

        $hourly = $end - $start <= self::HOURLY_MAX;

        $variables = $hourly
            ? ['since' => gmdate('Y-m-d\TH:00:00\Z', $start), 'until' => gmdate('Y-m-d\TH:00:00\Z', (int) (ceil($end / 3600) * 3600))]
            // `$to` is exclusive, as in the hourly `datetime_lt`: a range ending at midnight UTC
            // does not take in the day that starts there.
            : ['dateFrom' => gmdate('Y-m-d', $start), 'dateTo' => gmdate('Y-m-d', $end - 1)];

        $cache = State::get(self::RANGES_STATE, []);
        $cache = is_array($cache) ? $cache : [];
        $rows = [];
        $changed = false;

        foreach ($zones as $zone) {
            $key = $zone . '|' . implode('|', $variables);
            $hit = $cache[$key] ?? null;

            if (is_array($hit) && ($this->now)() - (int) ($hit['at'] ?? 0) < Config::analyticsCacheTtl()) {
                $rows[] = $hit['totals'];
                continue;
            }

            if (!$live) {
                return null;
            }

            try {
                $data = $this->client()->graphql($hourly ? self::HOURLY_QUERY : self::DAILY_QUERY, ['zone' => $zone] + $variables);
            } catch (ApiException) {
                return null;
            }

            $zoneData = $data['viewer']['zones'][0] ?? null;

            if (!is_array($zoneData)) {
                return null;
            }

            $totals = self::sum(self::rows($zoneData['rows'] ?? []));
            $cache[$key] = ['at' => ($this->now)(), 'totals' => $totals];
            $rows[] = $totals;
            $changed = true;
        }

        if ($changed) {
            uasort($cache, static fn ($a, $b) => ($b['at'] ?? 0) <=> ($a['at'] ?? 0));

            try {
                State::put(self::RANGES_STATE, array_slice($cache, 0, self::RANGES_KEPT, true));
            } catch (\Throwable) {
            }
        }

        return self::sum($rows) + ['dataset' => $hourly ? 'hourly' : 'daily'];
    }

    /**
     * One zone: the totals query (decides `denied`), then the path query (its failure only
     * empties the groups).
     *
     * @return array<string, mixed>
     */
    private function fetchZone(string $zone, ?array $previous = null): array
    {
        $now = ($this->now)();
        $entry = ['fetched_at' => $now, 'error' => null, 'denied' => false, 'periods' => [], 'daily' => [], 'hourly' => [], 'groups' => null];
        $hour = intdiv($now, 3600) * 3600;

        // A failed fetch keeps the last good figures; only the error and the time change.
        $failed = static function (string $error, bool $denied) use ($entry, $previous): array {
            foreach (['periods', 'daily', 'hourly', 'groups'] as $key) {
                if (!$denied && isset($previous[$key])) {
                    $entry[$key] = $previous[$key];
                }
            }

            return ['error' => $error, 'denied' => $denied] + $entry;
        };

        try {
            $data = $this->client()->graphql(self::TOTALS_QUERY, [
                'zone' => $zone,
                'since' => gmdate('Y-m-d\TH:00:00\Z', $hour - 23 * 3600),
                'until' => gmdate('Y-m-d\TH:00:00\Z', $hour + 3600),
                'dateFrom' => gmdate('Y-m-d', $now - 29 * 86400),
                'dateTo' => gmdate('Y-m-d', $now),
            ]);
        } catch (ApiException $e) {
            // A dataset refused with an authz-like error must not read as "no Analytics":
            // the token probe's query decides.
            return $failed($e->getMessage(), $e->isAuthError() && !$this->zoneVisible($zone));
        }

        $zoneData = $data['viewer']['zones'][0] ?? null;

        if (!is_array($zoneData)) {
            return $failed('zone not found in GraphQL Analytics', false);
        }

        $hourly = self::rows($zoneData['hours'] ?? [], 'datetime');
        $daily = self::rows($zoneData['days'] ?? [], 'date');
        $entry['hourly'] = $hourly;
        $entry['daily'] = $daily;

        foreach (self::PERIODS as $period => $days) {
            if ($period === '24h') {
                $entry['periods'][$period] = self::sum($hourly);
                continue;
            }

            $since = gmdate('Y-m-d', $now - ($days - 1) * 86400);
            $entry['periods'][$period] = self::sum(array_values(array_filter($daily, static fn ($row) => $row['date'] >= $since)));
        }

        $entry['groups'] = $this->fetchGroups($zone, $hour);

        return $entry;
    }

    /** The token can read the zone in GraphQL at all (TokenCheck's analytics probe). */
    private function zoneVisible(string $zone): bool
    {
        try {
            $data = $this->client()->graphql('query($zone: String!) { viewer { zones(filter: {zoneTag: $zone}) { zoneTag } } }', ['zone' => $zone], false);

            return !empty($data['viewer']['zones']);
        } catch (ApiException) {
            return false;
        }
    }

    /** @return array{error: ?string, rows: int, items: array<string, array<string, mixed>>} */
    private function fetchGroups(string $zone, int $hour): array
    {
        try {
            $data = $this->client()->graphql(self::PATHS_QUERY, [
                'zone' => $zone,
                'since' => gmdate('Y-m-d\TH:00:00\Z', $hour - 23 * 3600),
                'until' => gmdate('Y-m-d\TH:00:00\Z', $hour + 3600),
                'limit' => Config::analyticsPathRows(),
            ]);
        } catch (ApiException $e) {
            return ['error' => $e->getMessage(), 'rows' => 0, 'items' => []];
        }

        $rows = [];

        foreach ((array) ($data['viewer']['zones'][0]['paths'] ?? []) as $row) {
            if (is_array($row)) {
                $rows[] = [
                    'path' => (string) ($row['dimensions']['clientRequestPath'] ?? ''),
                    'status' => (string) ($row['dimensions']['cacheStatus'] ?? ''),
                    'count' => (int) ($row['count'] ?? 0),
                ];
            }
        }

        $groups = $this->groups ??= PathGroups::make();

        return ['error' => null, 'rows' => count($rows), 'items' => $groups->summarize($rows)];
    }

    /**
     * GraphQL groups as flat rows.
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(mixed $groups, ?string $dimension = null): array
    {
        $rows = [];

        foreach (is_array($groups) ? $groups : [] as $group) {
            if (!is_array($group)) {
                continue;
            }

            $sum = is_array($group['sum'] ?? null) ? $group['sum'] : [];
            $row = [
                'requests' => (int) ($sum['requests'] ?? 0),
                'cached_requests' => (int) ($sum['cachedRequests'] ?? 0),
                'bytes' => (int) ($sum['bytes'] ?? 0),
                'cached_bytes' => (int) ($sum['cachedBytes'] ?? 0),
                'threats' => (int) ($sum['threats'] ?? 0),
                'page_views' => (int) ($sum['pageViews'] ?? 0),
            ];

            if ($dimension !== null) {
                $row = [$dimension => (string) ($group['dimensions'][$dimension] ?? '')] + $row;
            }

            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Sums with the derived figures: uncached requests, the cached share of requests and of bytes
     * (null without traffic). Bandwidth saved = cached bytes.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function sum(array $rows): array
    {
        $total = ['requests' => 0, 'cached_requests' => 0, 'bytes' => 0, 'cached_bytes' => 0, 'threats' => 0, 'page_views' => 0];

        foreach ($rows as $row) {
            foreach (array_keys($total) as $key) {
                $total[$key] += (int) ($row[$key] ?? 0);
            }
        }

        $total['uncached_requests'] = max(0, $total['requests'] - $total['cached_requests']);
        $total['cache_ratio'] = $total['requests'] > 0 ? round($total['cached_requests'] / $total['requests'], 4) : null;
        $total['bandwidth_ratio'] = $total['bytes'] > 0 ? round($total['cached_bytes'] / $total['bytes'], 4) : null;

        return $total;
    }

    /** @param array<string, mixed>|null $entry */
    private function fresh(?array $entry): bool
    {
        if ($entry === null) {
            return false;
        }

        $ttl = Config::analyticsCacheTtl();

        // A failed fetch is retried sooner, but not on every page view.
        if (($entry['error'] ?? null) !== null && ($entry['denied'] ?? false) !== true) {
            $ttl = max(60, intdiv($ttl, 5));
        }

        return ($this->now)() - (int) ($entry['fetched_at'] ?? 0) < $ttl;
    }

    private function client(): Client
    {
        return $this->client ??= Client::make($this->tokens);
    }

    private function zoneMap(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }
}
