<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\State;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What must never be edge-cached, from every source: the core, the package adapters, listeners
 * of the string event `aCloudflare.CollectBypass` and the list a person keeps on the Rules tab,
 * less the parts the person took out ({@see Overrides}).
 *
 * Evo's own `cacheable` flag is not a source: it governs the CMS page cache, not the edge, and an
 * edited page is purged at the edge anyway. Documents Evo does not cache (or that are not HTML)
 * are only offered as suggestions ({@see suggestions()}).
 *
 * Three kinds: `paths` (exact, or a prefix when ending in `*`), `cookies` (a request carrying the
 * name bypasses) and `query_params` (a name, or a prefix ending in `*`). Every entry is
 * validated, so nothing a listener returns can break out of the rule expression.
 *
 * A listener returns `{paths?: [], cookies?: [], query_params?: [], source?: string}`; the payload
 * it receives is `{zone: ?string, hosts: list<string>}`.
 *
 * Under sLang the page paths (documents and the person's list) are listed under every front
 * language ({@see Languages}); package routes and listener answers are not language-routed, but
 * their exact paths are excluded with and without a trailing slash.
 */
class BypassRegistry
{
    public const EVENT = 'aCloudflare.CollectBypass';

    public const STATE_USER = 'rules_bypass_user';

    public const KINDS = ['paths', 'cookies', 'query_params'];

    public const MARKETING = ['utm_*', 'gclid'];

    /** Sources whose paths are CMS pages, served under every sLang language. */
    public const PAGE_SOURCES = ['user'];

    /** acf_state flag: the old automatic document exclusions were copied into the person's list once. */
    public const STATE_DOCUMENTS_MIGRATED = 'rules_documents_migrated';

    /** @var list<array{id: int, title: string, path: string, reason: string}>|null */
    private ?array $suggested = null;

    /** @var list<string>|null */
    private ?array $pages = null;

    /**
     * @param (\Closure(): list<string|array{id?: int, title?: string, path: string, reason?: string}>)|null $documentPaths test seam for the scan of documents Evo does not cache or that are not HTML
     * @param Languages|false|null $languages null: detect sLang; false: no language prefixes
     * @param (\Closure(): list<string>)|null $pagePaths test seam for the paths of every published page
     */
    public function __construct(
        private ?Adapters $adapters = null,
        private ?\Closure $documentPaths = null,
        private ?UrlBuilder $urls = null,
        private Languages|false|null $languages = null,
        private ?\Closure $pagePaths = null,
    ) {
    }

    /**
     * Entries per source, then merged; `removed` and `keep` come from {@see Overrides} and are
     * already applied to the merged lists (`sources` still show everything each source asked for).
     *
     * @param list<string> $hosts
     * @return array{paths: list<string>, cookies: list<string>, query_params: list<string>, sources: array<string, array{paths: list<string>, cookies: list<string>, query_params: list<string>}>, removed: array{paths: list<string>, cookies: list<string>, query_params: list<string>}, keep: list<string>, page_owners: list<string>}
     */
    public function collect(?string $zone = null, array $hosts = []): array
    {
        $sources = ['core' => self::core()];

        if (Config::rulesBypassMarketing()) {
            $sources['marketing'] = ['paths' => [], 'cookies' => [], 'query_params' => self::MARKETING];
        }

        foreach (($this->adapters ??= new Adapters())->collect() as $name => $entries) {
            $sources[$name] = $entries;
        }

        // packages serving front-end pages that are not documents: a rule listing documents misses them
        $owners = $this->adapters->pageOwners();

        foreach (Purger::dispatch(self::EVENT, ['zone' => $zone, 'hosts' => $hosts]) as $index => $answer) {
            if (!is_array($answer)) {
                continue;
            }

            $name = is_string($answer['source'] ?? null) && trim($answer['source']) !== '' ? 'event:' . trim($answer['source']) : 'event:' . $index;
            $sources[$name] = self::merge($sources[$name] ?? null, $answer);

            if (($answer['pages'] ?? false) === true) {
                $owners[] = $name;
            }
        }

        $sources['user'] = self::user();

        if (($languages = $this->languages()) !== null) {
            foreach (self::PAGE_SOURCES as $name) {
                if (isset($sources[$name])) {
                    $sources[$name]['paths'] = $languages->expand(self::clean($sources[$name])['paths']);
                }
            }
        }

        $clean = [];
        $overrides = Overrides::get();

        foreach ($sources as $name => $entries) {
            $entries = self::clean($entries);

            if (!in_array($name, ['core', ...self::PAGE_SOURCES], true)) {
                $entries['paths'] = self::slashed($entries['paths'], $overrides['cache']);
            }

            if ($entries['paths'] !== [] || $entries['cookies'] !== [] || $entries['query_params'] !== []) {
                $clean[$name] = $entries;
            }
        }

        $merged = ['paths' => [], 'cookies' => [], 'query_params' => []];

        foreach ($clean as $entries) {
            foreach (self::KINDS as $kind) {
                $merged[$kind] = [...$merged[$kind], ...$entries[$kind]];
            }
        }

        foreach (self::KINDS as $kind) {
            $merged[$kind] = array_values(array_unique($merged[$kind]));
            sort($merged[$kind]);
        }

        $applied = Overrides::apply($merged, $overrides);

        // the manager, the installer and the session cookies stay excluded whatever was overridden
        foreach (self::KINDS as $kind) {
            $back = array_values(array_filter($applied['removed'][$kind], static fn (string $value) => self::locked($kind, $value)));

            if ($back !== []) {
                $applied['bypass'][$kind] = [...$applied['bypass'][$kind], ...$back];
                sort($applied['bypass'][$kind]);
                $applied['removed'][$kind] = array_values(array_diff($applied['removed'][$kind], $back));
            }
        }

        $keep = array_values(array_filter($applied['keep'], static fn (string $path) => !self::locked('paths', $path)));

        if ($keep !== [] && ($languages = $this->languages()) !== null) {
            $keep = $languages->expand($keep);
        }

        return $applied['bypass'] + ['sources' => $clean, 'removed' => $applied['removed'], 'keep' => $keep, 'page_owners' => array_values(array_unique($owners))];
    }

    /**
     * Package endpoints with their trailing-slash form: a site may redirect `/x` to `/x/`, and the
     * answer there must not be cached either. Not for files, nor for a path a person chose to cache.
     *
     * @param list<string> $paths
     * @param list<string> $cached
     * @return list<string>
     */
    private static function slashed(array $paths, array $cached): array
    {
        $out = $paths;

        foreach ($paths as $path) {
            if (!str_ends_with($path, '*') && !str_ends_with($path, '/') && !str_contains(basename($path), '.')
                && !in_array($path, $cached, true) && !PathPlan::excluded($path . '/', $paths)) {
                $out[] = $path . '/';
            }
        }

        sort($out);

        return $out;
    }

    private function languages(): ?Languages
    {
        if ($this->languages === null) {
            $this->languages = Languages::detect() ?? false;
        }

        return $this->languages ?: null;
    }

    /** @return array{paths: list<string>, cookies: list<string>, query_params: list<string>} */
    public static function core(): array
    {
        $cookies = ['evo_session', 'modx_remember_manager'];

        // The legacy session name (`evo` + crc32 of a core file), as the core itself defines it.
        if (defined('SESSION_COOKIE_NAME') && is_string(constant('SESSION_COOKIE_NAME'))) {
            $cookies[] = (string) constant('SESSION_COOKIE_NAME');
        } elseif (function_exists('genEvoSessionName')) {
            try {
                $cookies[] = (string) genEvoSessionName();
            } catch (\Throwable) {
            }
        }

        // exact or below, so /installation-kit/ or /managers/ stay pages like any other
        $manager = Paths::managerUri();
        $install = Paths::baseUri() . 'install';

        return ['paths' => [$manager, $manager . '/*', $install, $install . '/*'], 'cookies' => $cookies, 'query_params' => []];
    }

    /**
     * A part of the core exclusions, or a path under one: never cached, whatever a person overrides.
     * A cached manager login page or session page would hand every visitor the same CSRF token.
     */
    public static function locked(string $kind, string $value): bool
    {
        foreach (self::core()[$kind] ?? [] as $entry) {
            if ($kind === 'paths' ? CacheRuleBuilder::covers($entry, rtrim($value, '*')) || $entry === $value : $entry === $value) {
                return true;
            }
        }

        return false;
    }

    /** @return array{paths: list<string>, cookies: list<string>, query_params: list<string>} */
    public static function user(): array
    {
        return self::clean((array) State::get(self::STATE_USER, []));
    }

    /** @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $entries */
    public static function saveUser(array $entries): void
    {
        State::put(self::STATE_USER, self::clean($entries));
    }

    /**
     * Valid entries of every kind, deduplicated and sorted; anything else is dropped.
     *
     * @return array{paths: list<string>, cookies: list<string>, query_params: list<string>}
     */
    public static function clean(mixed $entries): array
    {
        $entries = is_array($entries) ? $entries : [];
        $out = [];

        foreach (self::KINDS as $kind) {
            $list = [];

            foreach (is_array($entries[$kind] ?? null) ? $entries[$kind] : [] as $value) {
                $value = self::normalize($kind, $value);

                if ($value !== null) {
                    $list[] = $value;
                }
            }

            $list = array_values(array_unique($list));
            sort($list);
            $out[$kind] = $list;
        }

        return $out;
    }

    /** One entry in its canonical form, or null when it is not valid for its kind. */
    public static function normalize(string $kind, mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || strlen($value) > 200 || preg_match('/[\x00-\x20\x7f"\\\\]/', $value)) {
            return null;
        }

        return match ($kind) {
            'paths' => self::path($value),
            'cookies' => preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $value) ? $value : null,
            'query_params' => preg_match('/^[A-Za-z0-9_.\-\[\]]+\*?$/', $value) ? $value : null,
            default => null,
        };
    }

    private static function path(string $value): ?string
    {
        if (preg_match('#^https?://#i', $value)) {
            $value = (string) parse_url($value, PHP_URL_PATH);
        }

        $value = '/' . ltrim($value, '/');
        $star = str_ends_with($value, '*');
        $body = $star ? substr($value, 0, -1) : $value;

        if (str_contains($body, '*') || str_contains($body, '?') || str_contains($body, '#')) {
            return null;
        }

        return $body === '/' && !$star ? null : $value;
    }

    /**
     * Published documents that are not text/html (and, with `rules.uncached_header` off, those Evo
     * does not cache): the edge caches them unless someone excludes them, so they are offered with
     * a one-click exclusion.
     *
     * @return list<array{id: int, title: string, path: string, reason: string}>
     */
    public function suggestions(): array
    {
        $header = Config::rulesUncachedHeader();

        return array_values(array_filter($this->documents(), static fn ($item) => !$header || $item['reason'] !== 'evo_uncached'));
    }

    /**
     * Published documents with cacheable=0, which the response rule keeps out of the edge cache
     * when `rules.uncached_header` is on.
     *
     * @return list<array{id: int, title: string, path: string, reason: string}>
     */
    public function uncachedPages(): array
    {
        return array_values(array_filter($this->documents(), static fn ($item) => $item['reason'] === 'evo_uncached'));
    }

    /**
     * Documents Evo does not cache or that are not text/html. Read once per registry, at most
     * `rules.documents_limit`; a missing column or table yields none.
     *
     * @return list<array{id: int, title: string, path: string, reason: string}>
     */
    private function documents(): array
    {
        if ($this->suggested !== null) {
            return $this->suggested;
        }

        try {
            $found = $this->documentPaths !== null || Config::rulesDocuments() ? $this->uncached() : [];
        } catch (\Throwable) {
            $found = [];
        }

        $out = [];

        foreach ($found as $item) {
            $path = self::normalize('paths', $item['path']);

            if ($path !== null && !isset($out[$path])) {
                $out[$path] = ['path' => $path] + $item;
            }
        }

        return $this->suggested = array_values($out);
    }

    /** Published pages (no weblinks), cheap: decides whether listing them could ever be shorter. */
    public function pageCount(): int
    {
        if ($this->pagePaths !== null) {
            return count(($this->pagePaths)());
        }

        try {
            return (int) $this->pageQuery()->count();
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Paths of every published page, under every sLang language, the home page included. Empty
     * when there are more than `$limit` pages.
     *
     * @return list<string>
     */
    public function pagePaths(int $limit): array
    {
        if ($this->pages !== null) {
            return $this->pages;
        }

        $paths = [];

        try {
            if ($this->pagePaths !== null) {
                $paths = ($this->pagePaths)();
            } elseif ($this->pageCount() <= $limit) {
                $urls = $this->urls ??= new UrlBuilder();

                foreach ($this->pageQuery()->orderBy('id')->limit($limit)->pluck('id') as $id) {
                    $url = $urls->forDocument((int) $id);
                    $path = $url !== null ? (string) parse_url($url, PHP_URL_PATH) : '';

                    if ($path !== '') {
                        $paths[] = $path;
                    }
                }
            }
        } catch (\Throwable) {
            $paths = [];
        }

        $paths = array_values(array_filter(array_map('strval', $paths), static fn ($p) => str_starts_with($p, '/') && !preg_match('/[\x00-\x20\x7f"\\\\*]/', $p)));

        if ($paths !== [] && ($languages = $this->languages()) !== null) {
            $paths = [...$languages->expand($paths), ...(in_array($languages->home(), $paths, true) ? $languages->homes() : [])];
        }

        $paths = array_values(array_unique($paths));
        sort($paths);

        return $this->pages = $paths;
    }

    /**
     * Once, when the rule is live: copy what the old automatic document exclusion listed into the
     * person's own list, so the live rule does not change behind their back; each line can then be
     * taken out with one click. Later scans only suggest.
     */
    public function migrateDocuments(bool $ruleLive): void
    {
        if (State::get(self::STATE_DOCUMENTS_MIGRATED) !== null) {
            return;
        }

        if ($ruleLive && Config::rulesDocuments()) {
            try {
                // not suggestions(): a failed scan must leave the copy for the next run, not copy nothing
                $found = $this->uncached();
                $paths = array_values(array_filter(array_map(static fn (array $item) => self::normalize('paths', $item['path']), $found)));

                if ($paths !== []) {
                    $user = self::user();
                    $user['paths'] = [...$user['paths'], ...$paths];
                    self::saveUser($user);
                }
            } catch (\Throwable) {
                return;
            }
        }

        // marked only once the copy is saved
        State::put(self::STATE_DOCUMENTS_MIGRATED, date(DATE_ATOM));
    }



    /**
     * The scan (or its test seam); throws when it cannot read.
     *
     * @return list<array{id: int, title: string, path: string, reason: string}>
     */
    private function uncached(): array
    {
        if ($this->documentPaths === null) {
            return $this->scanUncached(Config::rulesDocumentsLimit());
        }

        $found = [];

        foreach (($this->documentPaths)() as $item) {
            $item = is_array($item) ? $item : ['path' => (string) $item];
            $found[] = ['id' => (int) ($item['id'] ?? 0), 'title' => (string) ($item['title'] ?? ''), 'path' => (string) ($item['path'] ?? ''), 'reason' => (string) ($item['reason'] ?? 'evo_uncached')];
        }

        return $found;
    }

    /** @return list<array{id: int, title: string, path: string, reason: string}> */
    private function scanUncached(int $limit): array
    {
        $hasType = Schema::hasColumn('site_content', 'contentType');
        $hasCacheable = Schema::hasColumn('site_content', 'cacheable');

        if ($limit <= 0 || (!$hasType && !$hasCacheable)) {
            return [];
        }

        $columns = ['id', 'pagetitle', ...($hasType ? ['contentType'] : []), ...($hasCacheable ? ['cacheable'] : [])];
        $rows = $this->pageQuery()
            ->where(function ($q) use ($hasType, $hasCacheable) {
                if ($hasType) {
                    $q->orWhere('contentType', '!=', 'text/html');
                }

                if ($hasCacheable) {
                    $q->orWhere('cacheable', 0);
                }
            })
            ->orderBy('id')
            ->limit($limit)
            ->get($columns);

        $urls = $this->urls ??= new UrlBuilder();
        $found = [];

        foreach ($rows as $row) {
            $url = $urls->forDocument((int) $row->id);
            $path = $url !== null ? (string) parse_url($url, PHP_URL_PATH) : '';

            if ($path !== '' && $path !== '/') {
                $notHtml = $hasType && (string) ($row->contentType ?? 'text/html') !== 'text/html';
                $found[] = ['id' => (int) $row->id, 'title' => (string) $row->pagetitle, 'path' => $path, 'reason' => $notHtml ? 'not_html' : 'evo_uncached'];
            }
        }

        return $found;
    }

    private function pageQuery(): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('site_content')->where('published', 1)->where('deleted', 0);

        if (Schema::hasColumn('site_content', 'type')) {
            $query->where('type', '!=', 'reference');
        }

        return $query;
    }

    private static function merge(?array $into, array $answer): array
    {
        $into ??= ['paths' => [], 'cookies' => [], 'query_params' => []];

        foreach (self::KINDS as $kind) {
            foreach (is_array($answer[$kind] ?? null) ? $answer[$kind] : [] as $value) {
                $into[$kind][] = $value;
            }
        }

        return $into;
    }
}
