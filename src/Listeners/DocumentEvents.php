<?php

namespace Elcreator\aCloudflare\Listeners;

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Purge\DocumentTree;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Queue\Dispatcher as QueueDispatcher;
use Elcreator\aCloudflare\Redirects\RedirectList;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * CMS events -> what each one can have changed at the edge.
 *
 * Listened to as `evolution.<Name>` (the core dispatches those before DB plugins). Every handler
 * returns nothing and throws nothing: `invokeEvent()` collects listener answers, and
 * `onBeforeMoveDocument` takes any non-null answer as the new parent id.
 *
 * Not listened to on purpose: `OnCacheUpdate` (fires on every document save through the deferred
 * cache rebuild, so "purge everything" there would empty the edge on each edit) and `OnEmptyTrash`
 * (the documents were purged when they were deleted).
 */
final class DocumentEvents
{
    public const LAYOUT_EVENTS = ['OnChunkFormSave', 'OnTempFormSave', 'OnSnipFormSave', 'OnPluginFormSave', 'OnTVFormSave', 'OnModFormSave'];

    /** acf_state key: layout changes waiting for the manager to confirm a Purge Everything (`layout_change` = ask). */
    public const STATE_LAYOUT_PENDING = 'layout_change_pending';

    public const COMMAND_FINISHED = 'Illuminate\Console\Events\CommandFinished';

    /** @var array<int, array<string, mixed>> document id => state before a save */
    private array $beforeSave = [];

    /** @var array<int, array<string, mixed>> document id => state before a move */
    private array $beforeMove = [];

    private ?bool $configured = null;

    public function __construct(
        private ?DocumentTree $tree = null,
        private ?ZoneMap $zones = null,
        private ?PurgeCollector $collector = null,
    ) {
    }

    public function register(Dispatcher $events): void
    {
        $on = function (string $event, string $method) use ($events): void {
            $events->listen('evolution.' . $event, function ($params = []) use ($method): void {
                $this->guard($method, is_array($params) ? $params : []);
            });
        };

        $on('OnBeforeDocFormSave', 'beforeSave');
        $on('OnDocFormSave', 'saved');
        $on('OnDocPublished', 'publishToggled');
        $on('OnDocUnPublished', 'publishToggled');
        $on('OnDocFormDelete', 'deleted');
        $on('OnDocFormUnDelete', 'deleted');
        $on('OnDocDuplicate', 'duplicated');
        // Lowercase in the core.
        $on('onBeforeMoveDocument', 'beforeMove');
        $on('onAfterMoveDocument', 'moved');
        $on('OnSiteRefresh', 'siteRefreshed');

        foreach (self::LAYOUT_EVENTS as $event) {
            $events->listen('evolution.' . $event, function ($params = []) use ($event): void {
                $this->guard('layoutChanged', ['event' => $event] + (is_array($params) ? $params : []));
            });
        }

        // `cache:clear-full` fires no OnSiteRefresh.
        $events->listen(self::COMMAND_FINISHED, function ($event): void {
            if (is_object($event) && ($event->command ?? null) === 'cache:clear-full' && (int) ($event->exitCode ?? 1) === 0) {
                $this->guard('siteRefreshed', ['reason' => 'cache_clear']);
            }

            $this->cacheCleared();
        });

        // Cores that fire it (3.6): the page cache is gone, so a console purge can go now.
        $events->listen('evolution.OnCacheCleared', function (): void {
            $this->cacheCleared();
        });
    }

    /** OnBeforeDocFormSave: the alias listing is still the old one, so this is the moment to read old URLs. */
    public function beforeSave(array $params): void
    {
        if (($params['mode'] ?? '') !== 'upd') {
            return;
        }

        // DocumentManager's DocumentEdit passes the document id as `user` (core bug).
        $id = (int) ($params['id'] ?? $params['user'] ?? 0);
        $row = $this->tree()->row($id);

        if ($row !== null) {
            $this->beforeSave[$id] = $this->snapshot($id, $row);
        }
    }

    /** OnDocFormSave: the document, its listings, home and sitemap; old URLs when the address changed. */
    public function saved(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $row = $this->tree()->row($id);
        $before = $this->beforeSave[$id] ?? null;
        unset($this->beforeSave[$id]);

        if ($row === null) {
            return;
        }

        $wasVisible = $before !== null ? (bool) $before['published'] && !$before['deleted'] : null;
        $isVisible = $row['published'] && !$row['deleted'];

        // Hidden before and after, or a new draft: no page and no listing showed it. Without a
        // snapshot of an update the old state is unknown, so it is purged.
        $knownHidden = $wasVisible === false || ($params['mode'] ?? '') === 'new';

        if (!$isVisible && $knownHidden) {
            return;
        }

        $url = $this->tree()->url($id);
        $urls = [];

        if ($url !== null) {
            $urls[] = $url;
        }

        $urls = [...$urls, ...$this->tree()->urlsOf($this->tree()->ancestorsFrom($row['parent']))];
        $urls = [...$urls, ...$this->tree()->siteWide($url ?? $before['url'] ?? null)];

        $moved = false;

        if ($before !== null) {
            $moved = $before['alias'] !== $row['alias'] || $before['parent'] !== $row['parent']
                || ($before['url'] !== null && $url !== null && $before['url'] !== $url);

            if ($before['url'] !== null) {
                $urls[] = $before['url'];
            }

            if ($moved) {
                $urls = [...$urls, ...$before['ancestor_urls']];

                if ($wasVisible === true && $isVisible) {
                    $this->logMove($before['url'], $id);
                }

                if ($before['descendant_urls'] === null) {
                    $this->collector()->all('doc_save', $this->hostOf($url ?? $before['url']));
                } else {
                    $urls = [...$urls, ...$before['descendant_urls'], ...$this->currentDescendants($id)];
                }
            }
        }

        $this->purgePages($urls, 'doc_save', $id);

        if ($moved || $wasVisible !== $isVisible) {
            $this->pagesChanged();
        }
    }

    /** OnDocPublished / OnDocUnPublished: a toggle always changes the page and its listings. */
    public function publishToggled(array $params): void
    {
        $id = (int) ($params['docid'] ?? $params['id'] ?? 0);
        $row = $this->tree()->row($id);

        if ($row === null) {
            return;
        }

        $url = $this->tree()->url($id);
        $urls = $url !== null ? [$url] : [];
        $urls = [...$urls, ...$this->tree()->urlsOf($this->tree()->ancestorsFrom($row['parent'])), ...$this->tree()->siteWide($url)];

        $this->purgePages($urls, 'doc_publish', $id);
        $this->pagesChanged();
    }

    /** OnDocFormDelete / OnDocFormUnDelete: the document, the children the core names, the ancestors, the sitemap. */
    public function deleted(array $params): void
    {
        $id = (int) ($params['id'] ?? 0);
        $children = array_map('intval', array_filter((array) ($params['children'] ?? []), 'is_numeric'));
        $row = $this->tree()->row($id);

        if ($id <= 0) {
            return;
        }

        $url = $this->tree()->url($id);
        $urls = $url !== null ? [$url] : [];
        $urls = [...$urls, ...$this->tree()->urlsOf($children)];
        $urls = [...$urls, ...$this->tree()->urlsOf($this->tree()->ancestorsFrom((int) ($row['parent'] ?? 0)))];
        $urls[] = $this->tree()->siteWide($url)[1];

        $this->purgePages($urls, 'doc_delete', $id);
        $this->pagesChanged();
    }

    /** OnDocDuplicate: a published copy appears in its parents' listings; a draft changes nothing. */
    public function duplicated(array $params): void
    {
        $id = (int) ($params['new_id'] ?? 0);
        $row = $this->tree()->row($id);

        if ($row === null || !$row['published'] || $row['deleted']) {
            return;
        }

        $this->purgePages($this->tree()->urlsOf($this->tree()->ancestorsFrom($row['parent'])), 'doc_duplicate', $id);
        $this->pagesChanged();
    }

    /**
     * onBeforeMoveDocument: remember the old URLs. The after event cannot tell them: it reports
     * `old_parent` after the reassignment (core bug), and the listing is stale until later.
     */
    public function beforeMove(array $params): void
    {
        $id = (int) ($params['id_document'] ?? 0);
        $row = $this->tree()->row($id);

        if ($row !== null) {
            $this->beforeMove[$id] = $this->snapshot($id, $row);
        }
    }

    /** onAfterMoveDocument: old and new URLs of the document and its subtree, and both listings. */
    public function moved(array $params): void
    {
        $id = (int) ($params['id_document'] ?? 0);
        // The real parent from the table: `old_parent` is wrong, `new_parent` may have been overridden.
        $row = $this->tree()->row($id);
        $before = $this->beforeMove[$id] ?? null;
        unset($this->beforeMove[$id]);

        if ($row === null) {
            return;
        }

        $url = $this->tree()->url($id);
        $urls = $url !== null ? [$url] : [];
        $urls = [...$urls, ...$this->tree()->urlsOf($this->tree()->ancestorsFrom($row['parent']))];
        $current = $this->currentDescendants($id);

        if ($before !== null) {
            if ($before['url'] !== null) {
                $urls[] = $before['url'];
            }

            if ($before['published'] && !$before['deleted'] && $row['published'] && !$row['deleted']) {
                $this->logMove($before['url'], $id);
            }

            $urls = [...$urls, ...$before['ancestor_urls']];

            if ($before['descendant_urls'] === null) {
                $this->collector()->all('doc_move', $this->hostOf($url ?? $before['url']));
            } else {
                $urls = [...$urls, ...$before['descendant_urls'], ...$current];
            }
        } else {
            $urls = [...$urls, ...$current];
        }

        $this->purgePages($urls, 'doc_move', $id);
        $this->pagesChanged();
    }

    /**
     * The URLs of a changed document, its listings and the site-wide pages; with query variants on
     * ({@see Config::purgeQueryVariants()}) also by prefix, so `?page=2` of a listing goes too.
     *
     * @param list<string> $urls
     */
    private function purgePages(array $urls, string $reason, int $id): void
    {
        $this->collector()->add($urls, $reason, null, $id);

        if (Config::purgeQueryVariants()) {
            $this->collector()->prefix($urls, $reason);
        }
    }

    /** A page appeared, went or moved: a rule that lists the cached pages must follow. */
    private function pagesChanged(): void
    {
        try {
            RuleSync::queueForPages();
        } catch (\Throwable) {
            // Never break the save.
        }
    }

    /** OnCacheCleared, or a console command ended: a console process sends the purges it held. */
    public function cacheCleared(): void
    {
        try {
            $this->collector()->release();
        } catch (\Throwable) {
            // The shutdown flush still sends it.
        }
    }

    /** OnSiteRefresh and `artisan cache:clear-full`: Purge Everything. */
    public function siteRefreshed(array $params): void
    {
        $this->collector()->all((string) ($params['reason'] ?? 'site_refresh'));
    }

    /** A chunk, template, snippet, plugin, TV or module was saved: any page may look different. */
    public function layoutChanged(array $params): void
    {
        $mode = Config::layoutChange();

        if ($mode === 'off') {
            return;
        }

        if ($mode === 'purge') {
            $this->collector()->all('layout_change');

            return;
        }

        $pending = (array) State::get(self::STATE_LAYOUT_PENDING, []);
        $pending[] = ['event' => (string) ($params['event'] ?? ''), 'id' => (int) ($params['id'] ?? 0), 'at' => time()];
        State::put(self::STATE_LAYOUT_PENDING, array_slice($pending, -50));
    }

    /**
     * Run a handler fail-soft, and only on a site that has a zone mapped (an unconfigured site
     * would otherwise log "no zone" on every save).
     */
    private function guard(string $method, array $params): void
    {
        try {
            if (!$this->configured()) {
                return;
            }

            $this->{$method}($params);
        } catch (\Throwable $e) {
            try {
                evo()->logEvent(0, 2, Lang::get('listener_failed', ['method' => $method, 'error' => $e->getMessage()]), Client::LOG_SOURCE);
            } catch (\Throwable) {
                // Nothing left to tell.
            }
        }
    }

    private function configured(): bool
    {
        if ($this->configured === null) {
            try {
                $this->configured = ($this->zones ?? new ZoneMap())->zoneIds() !== [];
            } catch (\Throwable) {
                $this->configured = false;
            }
        }

        return $this->configured;
    }

    /** @param array{parent: int, alias: string, published: int, deleted: int} $row */
    private function snapshot(int $id, array $row): array
    {
        $descendants = $this->tree()->descendants($id, $this->descendantLimit());

        return $row + [
            'url' => $this->tree()->url($id),
            'ancestor_urls' => $this->tree()->urlsOf($this->tree()->ancestorsFrom($row['parent'])),
            // null: too many to list, the change escalates to Purge Everything.
            'descendant_urls' => $descendants === null ? null : $this->tree()->urlsOf($descendants),
        ];
    }

    /**
     * A public page changed its alias or parent: a 301 from the old URL to the document (package
     * list, `redirects.log_moves`). The new URL is not known yet (the listing refreshes later), so
     * the target is resolved when rules are built. Only the document itself, not its descendants.
     * When redirect rules are live, a sync is queued so the edge stops redirecting a revived URL.
     */
    private function logMove(?string $old, int $id): void
    {
        if ($old === null || !Config::redirectsLogMoves()) {
            return;
        }

        try {
            if (RedirectList::recordMove($old, $id) && RedirectSync::state() !== []) {
                QueueDispatcher::push(RedirectSync::JOB, [], RedirectSync::KEY);
            }
        } catch (\Throwable $e) {
            evo()->logEvent(0, 2, Lang::get('listener_failed', ['method' => 'logMove', 'error' => $e->getMessage()]), Client::LOG_SOURCE);
        }
    }

    /** @return list<string> */
    private function currentDescendants(int $id): array
    {
        return $this->tree()->urlsOf($this->tree()->descendants($id, $this->descendantLimit()) ?? []);
    }

    /** Past this many URLs the purger would escalate anyway, so they are not built. */
    private function descendantLimit(): int
    {
        return Config::purgeBatchSize() * Config::purgeMaxBatches();
    }

    private function hostOf(?string $url): ?string
    {
        $host = $url !== null ? ZoneMap::host($url) : '';

        return $host !== '' ? $host : null;
    }

    private function tree(): DocumentTree
    {
        return $this->tree ??= new DocumentTree();
    }

    private function collector(): PurgeCollector
    {
        return $this->collector ?? PurgeCollector::instance();
    }
}
