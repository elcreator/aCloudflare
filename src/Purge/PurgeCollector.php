<?php

namespace Elcreator\aCloudflare\Purge;

use Elcreator\aCloudflare\Api\Client;
use Illuminate\Container\Container;

/**
 * Collects what one request wants purged and sends it once, after the response.
 *
 * A container singleton: listeners call `add()` / `all()` as often as they like; the URLs are
 * deduplicated and handed to {@see Purger} in one go through `evo()->deferAfterResponse()`, so a
 * front-end or manager request never waits on Cloudflare. In a console process there is no
 * response to wait for, so each call is sent at once (the merge window still batches an import).
 *
 * Nothing here touches the zone map, the database or the API: that all happens in the flush.
 */
final class PurgeCollector
{
    /** @var array<string, array{reason: string, document_id: ?int, host: ?string, urls: array<string, true>}> */
    private array $groups = [];

    /** @var array<string, array{reason: string, host: ?string}> */
    private array $everything = [];

    private bool $scheduled = false;

    public function __construct(private ?Purger $purger = null)
    {
    }

    /** The request's collector (bound as a singleton by the service provider). */
    public static function instance(): self
    {
        $container = Container::getInstance();

        if (!$container->bound(self::class)) {
            $container->singleton(self::class);
        }

        return $container->make(self::class);
    }

    /**
     * @param string|list<string> $urls absolute URLs or paths (paths are taken relative to `$host`, else the site URL)
     * @param string $reason why, as journaled and sent to listeners (`doc_save`, `manual`, ...)
     * @param string|null $host the host relative paths belong to
     * @param int|null $documentId the document the URLs belong to, for `aCloudflare.CollectPurgeUrls` listeners
     */
    public function add(string|array $urls, string $reason, ?string $host = null, ?int $documentId = null): void
    {
        $urls = array_filter(array_map(static fn ($url) => is_string($url) ? trim($url) : '', (array) $urls));

        if ($urls === []) {
            return;
        }

        $host = $host !== null && trim($host) !== '' ? trim($host) : null;
        $key = $reason . '|' . ($documentId ?? '') . '|' . ($host ?? '');
        $this->groups[$key] ??= ['reason' => $reason, 'document_id' => $documentId, 'host' => $host, 'urls' => []];

        foreach ($urls as $url) {
            $this->groups[$key]['urls'][$url] = true;
        }

        $this->schedule();
    }

    /** Purge Everything for the zone of `$host`, or for every mapped zone. */
    public function all(string $reason, ?string $host = null): void
    {
        $host = $host !== null && trim($host) !== '' ? trim($host) : null;
        $this->everything[$host ?? '*'] = ['reason' => $reason, 'host' => $host];

        $this->schedule();
    }

    /**
     * What a flush would send, in {@see Purger::purge()}'s request format.
     *
     * @return list<array<string, mixed>>
     */
    public function pending(): array
    {
        $requests = [];

        foreach ($this->groups as $group) {
            $requests[] = ['reason' => $group['reason'], 'document_id' => $group['document_id'], 'host' => $group['host'], 'urls' => array_keys($group['urls'])];
        }

        foreach ($this->everything as $request) {
            $requests[] = ['reason' => $request['reason'], 'host' => $request['host'], 'everything' => true];
        }

        return $requests;
    }

    /**
     * Send what was collected and start over.
     *
     * @return list<array<string, mixed>> the journal rows' outcomes
     */
    public function flush(): array
    {
        $requests = $this->pending();
        $this->groups = [];
        $this->everything = [];
        $this->scheduled = false;

        if ($requests === []) {
            return [];
        }

        $this->purger ??= Container::getInstance()->make(Purger::class);

        return $this->purger->purge($requests);
    }

    private function schedule(): void
    {
        // Never let a purge break what asked for it (a save in cron, an import).
        $flush = function (): void {
            try {
                $this->flush();
            } catch (\Throwable $e) {
                try {
                    evo()->logEvent(0, 3, 'Purge failed: ' . $e->getMessage(), Client::LOG_SOURCE);
                } catch (\Throwable) {
                    // Nothing left to tell.
                }
            }
        };

        if (UrlBuilder::inConsole()) {
            $flush();

            return;
        }

        if ($this->scheduled) {
            return;
        }

        $this->scheduled = true;

        try {
            evo()->deferAfterResponse($flush);
        } catch (\Throwable) {
            register_shutdown_function($flush);
        }
    }
}
