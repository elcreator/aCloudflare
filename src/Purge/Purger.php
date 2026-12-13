<?php

namespace Elcreator\aCloudflare\Purge;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * Sends purges to Cloudflare and keeps their journal in `acf_purge_jobs`.
 *
 * A request is `{reason, urls?, prefixes?, host?, document_id?, everything?}`. For each URL request the string
 * event `aCloudflare.CollectPurgeUrls` `{reason, document_id?, urls}` lets other packages return
 * more URLs. URLs are made absolute, deduplicated and grouped by zone; each zone becomes one row.
 *
 * Merge window: a zone purged less than `purge.window` seconds ago is not called again; its rows
 * stay `queued` and go out merged with the next purge of that zone after the window, or with the
 * queued `purge` job, whichever comes first.
 *
 * Batches follow the URL limit Cloudflare names in its errors (kept in acf_state), starting from
 * `purge.batch_size`. Rate-limited, or more batches than `purge.max_batches`: Purge Everything,
 * with a line in the event log. Transient failures are retried through the queue; auth and
 * other refusals fail the row. On success `aCloudflare.Purged` `{host, urls, prefixes, all, reason, at}`
 * is dispatched per host.
 *
 * Prefixes (`host/path`, no scheme or query) purge a URL with every deeper path and query string.
 * Cloudflare takes 100 a request; more requests than `purge.prefix_requests`: Purge Everything. The
 * site root and paths deeper than 31 segments go as exact URLs.
 */
final class Purger
{
    public const EVENT_COLLECT = 'aCloudflare.CollectPurgeUrls';

    public const EVENT_PURGED = 'aCloudflare.Purged';

    public const JOB = 'purge';

    public const JOB_KEY = 'acloudflare:purge';

    public const TABLE = 'acf_purge_jobs';

    public const STATE_LIMIT = 'purge_files_limit';

    public const STATE_LAST = 'purge_last';

    /** Prefixes Cloudflare takes in one request. */
    public const PREFIXES_PER_REQUEST = 100;

    private static ?bool $prefixColumn = null;

    private ?Client $client;

    private \Closure $now;

    public function __construct(
        private ?ZoneMap $zones = null,
        ?Client $client = null,
        private ?UrlBuilder $urls = null,
        ?\Closure $now = null,
    ) {
        $this->zones ??= new ZoneMap();
        $this->urls ??= new UrlBuilder();
        $this->client = $client;
        $this->now = $now ?? static fn (): int => time();
    }

    /**
     * Journal the requests and send what the merge window allows.
     *
     * @param list<array{reason?: string, urls?: list<string>, prefixes?: list<string>, host?: ?string, document_id?: ?int, everything?: bool}> $requests
     * @param bool $now ignore the merge window (an explicit purge from the CLI or the manager)
     * @return list<array<string, mixed>> one outcome per journal row
     */
    public function purge(array $requests, bool $now = false): array
    {
        $buckets = $this->collect($requests);

        if ($buckets === []) {
            return [];
        }

        $ids = $this->record($buckets);
        $window = Config::purgeWindow();
        $last = (array) State::get(self::STATE_LAST, []);
        $send = [];

        foreach (array_keys($ids) as $zone) {
            if ($now || $window === 0 || ($this->now)() - (int) ($last[$zone] ?? 0) >= $window) {
                $send[] = (string) $zone;
            }
        }

        if (count($send) < count($ids)) {
            $this->schedule();
        }

        if ($send !== []) {
            $this->drain($send);
        }

        return $this->outcomes(array_merge(...array_values($ids)));
    }

    /**
     * Send every queued row (of the given zones), merged per zone.
     *
     * @param list<string>|null $zones null: every zone
     * @return list<array<string, mixed>> outcomes of the rows this call claimed
     */
    public function drain(?array $zones = null): array
    {
        $query = DB::table(self::TABLE)->where('status', 'queued')->orderBy('id');

        if ($zones !== null) {
            $query->whereIn('zone_id', $zones);
        }

        $claimed = [];

        foreach ($query->get() as $row) {
            $attempts = (int) $row->attempts + 1;
            // Claimed only if still queued: another process may be draining too.
            $taken = DB::table(self::TABLE)->where('id', $row->id)->where('status', 'queued')
                ->update(['status' => 'running', 'attempts' => $attempts]);

            if ($taken === 1) {
                $row->attempts = $attempts;
                $claimed[(string) $row->zone_id][] = $row;
            }
        }

        if ($claimed === []) {
            return [];
        }

        $client = $this->client();

        foreach ($claimed as $zone => $rows) {
            if ($client === null) {
                $this->fail($rows, Lang::get('purge_no_token'));
                continue;
            }

            $this->sendZone($client, (string) $zone, $rows);
        }

        return $this->outcomes(array_map(static fn ($row) => (int) $row->id, array_merge(...array_values($claimed))));
    }

    /**
     * @return array<string, array{hosts: array<string, true>, urls: array<string, string>, everything: bool, reasons: array<string, true>}>
     */
    private function collect(array $requests): array
    {
        $buckets = [];
        $unmapped = [];
        $local = [];

        foreach ($requests as $request) {
            $reason = trim((string) ($request['reason'] ?? '')) ?: 'manual';
            $host = trim((string) ($request['host'] ?? ''));
            $host = $host !== '' ? $host : null;

            if (!empty($request['everything'])) {
                $zone = $host !== null ? $this->zones->zoneForHost($host) : null;
                $zones = $host !== null ? ($zone !== null ? [$zone] : []) : $this->zones->zoneIds();

                if ($zones === []) {
                    $unmapped[$host ?? '*'] = true;
                }

                foreach ($zones as $zone) {
                    $bucket = &$this->bucket($buckets, $zone);
                    $bucket['everything'] = true;
                    $bucket['reasons'][$reason] = true;

                    foreach ($host !== null ? [ZoneMap::host($host)] : $this->hostsOfZone($zone) as $name) {
                        $bucket['hosts'][$name] = true;
                    }

                    unset($bucket);
                }

                continue;
            }

            $documentId = isset($request['document_id']) ? (int) $request['document_id'] : null;
            $given = $this->absoluteList((array) ($request['urls'] ?? []), $host);

            foreach ($this->withListeners($reason, $documentId, $given, $host) as $url) {
                $urlHost = ZoneMap::host($url);

                if (UrlBuilder::isLocal($urlHost)) {
                    $local[$url] = true;
                    continue;
                }

                $zone = $this->zones->zoneForHost($urlHost);

                if ($zone === null) {
                    $unmapped[$urlHost] = true;
                    continue;
                }

                $bucket = &$this->bucket($buckets, $zone);
                $bucket['urls'][$url] = $urlHost;
                $bucket['hosts'][$urlHost] = true;
                $bucket['reasons'][$reason] = true;
                unset($bucket);
            }

            foreach ($this->absoluteList((array) ($request['prefixes'] ?? []), $host) as $url) {
                $urlHost = ZoneMap::host($url);

                if (UrlBuilder::isLocal($urlHost)) {
                    $local[$url] = true;
                    continue;
                }

                $zone = $this->zones->zoneForHost($urlHost);

                if ($zone === null) {
                    $unmapped[$urlHost] = true;
                    continue;
                }

                $prefix = self::prefixOf($url);
                $bucket = &$this->bucket($buckets, $zone);

                if ($prefix === null || !self::hasPrefixColumn()) {
                    $bucket['urls'][$url] = $urlHost;
                } else {
                    $bucket['prefixes'][$prefix] = $urlHost;
                }

                $bucket['hosts'][$urlHost] = true;
                $bucket['reasons'][$reason] = true;
                unset($bucket);
            }
        }

        if ($local !== []) {
            self::log(2, Lang::get('purge_local_urls', ['count' => count($local), 'url' => (string) array_key_first($local)]));
        }

        if ($unmapped !== []) {
            self::log(2, Lang::get('purge_no_zone', ['hosts' => implode(', ', array_keys($unmapped))]));
        }

        return $buckets;
    }

    private function &bucket(array &$buckets, string $zone): array
    {
        $buckets[$zone] ??= ['hosts' => [], 'urls' => [], 'prefixes' => [], 'everything' => false, 'reasons' => []];

        return $buckets[$zone];
    }

    /**
     * `host/path` as Cloudflare takes a prefix (no scheme, query or fragment); null for the site root
     * (that would be everything) or a path deeper than the 31 separators Cloudflare allows.
     */
    public static function prefixOf(string $url): ?string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);

        if ($host === '' || trim($path, '/') === '' || substr_count($path, '/') > 31) {
            return null;
        }

        return $host . $path;
    }

    private static function hasPrefixColumn(): bool
    {
        try {
            return self::$prefixColumn ??= \Illuminate\Support\Facades\Schema::hasColumn(self::TABLE, 'prefixes');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return list<string> */
    private function absoluteList(array $urls, ?string $host): array
    {
        $list = [];

        foreach ($urls as $url) {
            $absolute = is_string($url) ? $this->urls->absolute($url, $host) : null;

            if ($absolute !== null) {
                $list[$absolute] = true;
            }
        }

        return array_keys($list);
    }

    /**
     * The URLs plus whatever `aCloudflare.CollectPurgeUrls` listeners return (a string, a list,
     * nested lists; anything else is ignored).
     *
     * @param list<string> $urls absolute
     * @return list<string>
     */
    private function withListeners(string $reason, ?int $documentId, array $urls, ?string $host): array
    {
        $payload = ['reason' => $reason];

        if ($documentId !== null) {
            $payload['document_id'] = $documentId;
        }

        $payload['urls'] = $urls;
        $extra = [];
        $answers = self::dispatch(self::EVENT_COLLECT, $payload);

        array_walk_recursive($answers, static function ($value) use (&$extra): void {
            if (is_string($value)) {
                $extra[] = $value;
            }
        });

        return array_values(array_unique([...$urls, ...$this->absoluteList($extra, $host)]));
    }

    /**
     * One queued row per zone.
     *
     * @return array<string, list<int>> zone => row ids
     */
    private function record(array $buckets): array
    {
        $ids = [];
        $at = date('Y-m-d H:i:s', ($this->now)());

        foreach ($buckets as $zone => $bucket) {
            $hosts = array_keys(array_filter($bucket['hosts'], static fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH));

            $ids[(string) $zone][] = (int) DB::table(self::TABLE)->insertGetId([
                'zone_id' => (string) $zone,
                'host' => mb_substr((string) ($hosts[0] ?? ''), 0, 191),
                'reason' => mb_substr(implode(',', array_keys($bucket['reasons'])), 0, 64),
                'urls' => $bucket['everything'] ? null : json_encode(array_keys($bucket['urls']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'everything' => $bucket['everything'],
            ] + (self::hasPrefixColumn() ? [
                'prefixes' => $bucket['everything'] || $bucket['prefixes'] === [] ? null : json_encode(array_keys($bucket['prefixes']), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ] : []) + [
                'status' => 'queued',
                'attempts' => 0,
                'created_at' => $at,
            ]);
        }

        return $ids;
    }

    /** One merged call for the claimed rows of a zone. */
    private function sendZone(Client $client, string $zone, array $rows): void
    {
        $everything = false;
        $urls = [];
        $prefixes = [];

        foreach ($rows as $row) {
            $everything = $everything || (bool) $row->everything;

            foreach ((array) json_decode((string) $row->urls, true) as $url) {
                if (is_string($url)) {
                    $urls[$url] = true;
                }
            }

            foreach ((array) json_decode((string) ($row->prefixes ?? ''), true) as $prefix) {
                if (is_string($prefix)) {
                    $prefixes[$prefix] = true;
                }
            }
        }

        $escalated = false;

        try {
            $last = (array) State::get(self::STATE_LAST, []);
            $last[$zone] = ($this->now)();
            State::put(self::STATE_LAST, $last);

            if ($everything || ($urls === [] && $prefixes === [])) {
                $this->sendEverything($client, $zone);
                $note = null;
                $everything = true;
            } else {
                $note = $urls !== [] ? $this->sendUrls($client, $zone, array_keys($urls), $escalated) : null;

                if (!$escalated && $prefixes !== []) {
                    $note = $this->sendPrefixes($client, $zone, array_keys($prefixes), $escalated);
                }

                $everything = $escalated;
            }
        } catch (ApiException $e) {
            if ($escalated) {
                // The retry must not try the URLs again: it was already decided they are too many.
                DB::table(self::TABLE)->whereIn('id', self::ids($rows))->update(['everything' => true]);
            }

            $e->isTransient() ? $this->retry($rows, $e->getMessage()) : $this->fail($rows, $e->getMessage());

            return;
        } catch (\Throwable $e) {
            // Claimed rows must never stay `running`.
            $this->retry($rows, $e->getMessage());

            return;
        }

        $this->finish($rows, $everything, $note, array_keys($urls), array_keys($prefixes));
    }

    /**
     * @param list<string> $prefixes
     * @return string|null a note for the journal when it escalated
     * @throws ApiException a refusal or a rate limit (retried through the queue: escalating would hit the same limit)
     */
    private function sendPrefixes(Client $client, string $zone, array $prefixes, bool &$escalated): ?string
    {
        $chunks = array_chunk($prefixes, self::PREFIXES_PER_REQUEST);

        if (count($chunks) > Config::purgePrefixRequests()) {
            return $this->escalate($client, $zone, count($prefixes), Lang::get('purge_why_too_many_prefixes', ['count' => count($prefixes), 'max' => Config::purgePrefixRequests()]), $escalated);
        }

        foreach ($chunks as $chunk) {
            $client->post('zones/' . $zone . '/purge_cache', ['prefixes' => $chunk]);
        }

        return null;
    }

    /**
     * @param list<string> $urls
     * @param bool $escalated set when the purge turned into Purge Everything
     * @return string|null a note for the journal (why it escalated)
     * @throws ApiException
     */
    private function sendUrls(Client $client, string $zone, array $urls, bool &$escalated): ?string
    {
        $size = $this->batchSize();
        $pending = $urls;
        $learned = false;

        while ($pending !== []) {
            $chunks = array_chunk($pending, $size);

            if (count($chunks) > Config::purgeMaxBatches()) {
                return $this->escalate($client, $zone, count($urls), Lang::get('purge_why_too_many', ['count' => count($pending), 'size' => $size]), $escalated);
            }

            foreach ($chunks as $chunk) {
                try {
                    $client->post('zones/' . $zone . '/purge_cache', ['files' => $chunk]);
                } catch (ApiException $e) {
                    if ($e->isRateLimited()) {
                        return $this->escalate($client, $zone, count($urls), Lang::get('purge_why_rate_limited'), $escalated);
                    }

                    $limit = $e->limit();

                    if ($limit !== null && $limit > 0 && $limit < count($chunk)) {
                        if ($learned) {
                            return $this->escalate($client, $zone, count($urls), Lang::get('purge_why_too_many', ['count' => count($pending), 'size' => $limit]), $escalated);
                        }

                        $learned = true;
                        $size = $limit;
                        $this->learn($limit);

                        continue 2;
                    }

                    throw $e;
                }

                $pending = array_slice($pending, count($chunk));
            }
        }

        return null;
    }

    /** @throws ApiException */
    private function escalate(Client $client, string $zone, int $count, string $why, bool &$escalated): string
    {
        $escalated = true;
        self::log(2, Lang::get('purge_escalated', ['count' => $count, 'zone' => $zone, 'why' => $why]));
        $this->sendEverything($client, $zone);

        return mb_substr(Lang::get('purge_escalated_note', ['why' => $why]), 0, 500);
    }

    /** @throws ApiException */
    private function sendEverything(Client $client, string $zone): void
    {
        $client->post('zones/' . $zone . '/purge_cache', ['purge_everything' => true]);
    }

    private function batchSize(): int
    {
        $learned = (int) State::get(self::STATE_LIMIT, 0);

        return $learned > 0 ? $learned : Config::purgeBatchSize();
    }

    private function learn(int $limit): void
    {
        try {
            State::put(self::STATE_LIMIT, $limit);
        } catch (\Throwable) {
            // Not migrated: the limit is learned again next time.
        }
    }

    /**
     * @param list<string> $urls
     * @param list<string> $prefixes
     */
    private function finish(array $rows, bool $everything, ?string $note, array $urls, array $prefixes = []): void
    {
        $at = ($this->now)();

        DB::table(self::TABLE)->whereIn('id', self::ids($rows))->update([
            'status' => 'done',
            'everything' => $everything,
            'cf_error' => $note,
            'finished_at' => date('Y-m-d H:i:s', $at),
        ]);

        $reasons = [];
        $hosts = [];

        foreach ($rows as $row) {
            foreach (explode(',', (string) $row->reason) as $reason) {
                $reasons[$reason] = true;
            }

            if ((string) $row->host !== '') {
                $hosts[(string) $row->host] = [];
            }
        }

        $byHost = [];

        if (!$everything) {
            $hosts = [];

            foreach ($urls as $url) {
                $hosts[ZoneMap::host($url)][] = $url;
            }

            foreach ($prefixes as $prefix) {
                $host = strtok($prefix, '/');
                $hosts[$host] ??= [];
                $byHost[$host][] = $prefix;
            }
        }

        foreach ($hosts !== [] ? $hosts : ['' => []] as $host => $list) {
            self::dispatch(self::EVENT_PURGED, [
                'host' => (string) $host,
                'urls' => $everything ? [] : $list,
                'prefixes' => $everything ? [] : ($byHost[$host] ?? []),
                'all' => $everything,
                'reason' => implode(',', array_keys(array_filter($reasons, static fn ($v, $k) => $k !== '', ARRAY_FILTER_USE_BOTH))),
                'at' => date(DATE_ATOM, $at),
            ]);
        }
    }

    /** Back to the queue, unless the attempts are used up. */
    private function retry(array $rows, string $error): void
    {
        $max = Config::purgeMaxAttempts();
        $requeued = false;

        foreach ($rows as $row) {
            if ((int) $row->attempts >= $max) {
                $this->fail([$row], Lang::get('purge_gave_up', ['attempts' => (int) $row->attempts, 'error' => $error]));
                continue;
            }

            DB::table(self::TABLE)->where('id', $row->id)->update(['status' => 'queued', 'cf_error' => mb_substr($error, 0, 500)]);
            $requeued = true;
        }

        if ($requeued) {
            $this->schedule();
        }
    }

    private function fail(array $rows, string $error): void
    {
        DB::table(self::TABLE)->whereIn('id', self::ids($rows))->update([
            'status' => 'failed',
            'cf_error' => mb_substr($error, 0, 500),
            'finished_at' => date('Y-m-d H:i:s', ($this->now)()),
        ]);
    }

    /** The queued `purge` job that drains what the window or a retry left behind. */
    private function schedule(): void
    {
        try {
            Dispatcher::push(self::JOB, [], self::JOB_KEY);
        } catch (\Throwable $e) {
            self::log(3, Lang::get('purge_queue_failed', ['error' => $e->getMessage()]));
        }
    }

    /** @return list<string> */
    private function hostsOfZone(string $zone): array
    {
        $hosts = [];

        foreach ($this->zones->entries() as $entry) {
            if ($entry['zone_id'] === $zone) {
                array_push($hosts, ...$entry['hosts']);
            }
        }

        return array_values(array_unique($hosts));
    }

    private function client(): ?Client
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $tokens = new TokenStore();

        if (!$tokens->has() && !Config::fakeApi()) {
            return null;
        }

        return $this->client = Client::make($tokens);
    }

    /**
     * @param list<int> $ids
     * @return list<array{id: int, zone: string, host: string, reason: string, status: string, everything: bool, urls: int, error: ?string}>
     */
    private function outcomes(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table(self::TABLE)->whereIn('id', $ids)->orderBy('id')->get()->map(static fn ($row) => [
            'id' => (int) $row->id,
            'zone' => (string) $row->zone_id,
            'host' => (string) $row->host,
            'reason' => (string) $row->reason,
            'status' => (string) $row->status,
            'everything' => (bool) $row->everything,
            'urls' => count((array) json_decode((string) $row->urls, true)),
            'prefixes' => count((array) json_decode((string) ($row->prefixes ?? ''), true)),
            'error' => $row->cf_error !== null ? (string) $row->cf_error : null,
        ])->all();
    }

    /** @return list<int> */
    private static function ids(array $rows): array
    {
        return array_map(static fn ($row) => (int) $row->id, $rows);
    }

    /**
     * A string-named event with one array payload; the listeners' answers. Never throws: a
     * broken listener must not stop a purge.
     */
    public static function dispatch(string $name, array $payload): array
    {
        try {
            $container = Container::getInstance();

            if (!$container->bound('events')) {
                return [];
            }

            // Wrapped: an associative array would be spread into positional arguments.
            return (array) $container->make('events')->dispatch($name, [$payload]);
        } catch (\Throwable $e) {
            self::log(2, $name . ': ' . $e->getMessage());

            return [];
        }
    }

    private static function log(int $type, string $message): void
    {
        try {
            if (function_exists('evo')) {
                evo()->logEvent(0, $type, $message, Client::LOG_SOURCE);
            }
        } catch (\Throwable) {
            // Logging must never break a purge.
        }
    }
}
