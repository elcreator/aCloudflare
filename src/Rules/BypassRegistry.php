<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\State;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What must never be edge-cached, from every source: the core, the package adapters, listeners
 * of the string event `aCloudflare.CollectBypass`, auto-detected documents and the list a person
 * keeps on the Rules tab.
 *
 * Three kinds: `paths` (exact, or a prefix when ending in `*`), `cookies` (a request carrying the
 * name bypasses) and `query_params` (a name, or a prefix ending in `*`). Every entry is
 * validated, so nothing a listener returns can break out of the rule expression.
 *
 * A listener returns `{paths?: [], cookies?: [], query_params?: [], source?: string}`; the payload
 * it receives is `{zone: ?string, hosts: list<string>}`.
 *
 * Under sLang the page paths (documents and the person's list) are listed under every front
 * language ({@see Languages}); package routes and listener answers are not language-routed.
 */
class BypassRegistry
{
    public const EVENT = 'aCloudflare.CollectBypass';

    public const STATE_USER = 'rules_bypass_user';

    public const KINDS = ['paths', 'cookies', 'query_params'];

    public const MARKETING = ['utm_*', 'gclid'];

    /** Sources whose paths are CMS pages, served under every sLang language. */
    public const PAGE_SOURCES = ['documents', 'user'];

    /** @var array<string, array{paths: list<string>, cookies: list<string>, query_params: list<string>}>|null */
    private ?array $documents = null;

    /**
     * @param (\Closure(): list<string>)|null $documentPaths test seam for the document scan
     * @param Languages|false|null $languages null: detect sLang; false: no language prefixes
     */
    public function __construct(
        private ?Adapters $adapters = null,
        private ?\Closure $documentPaths = null,
        private ?UrlBuilder $urls = null,
        private Languages|false|null $languages = null,
    ) {
    }

    /**
     * Entries per source, then merged.
     *
     * @param list<string> $hosts
     * @return array{paths: list<string>, cookies: list<string>, query_params: list<string>, sources: array<string, array{paths: list<string>, cookies: list<string>, query_params: list<string>}>}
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

        foreach (Purger::dispatch(self::EVENT, ['zone' => $zone, 'hosts' => $hosts]) as $index => $answer) {
            if (!is_array($answer)) {
                continue;
            }

            $name = is_string($answer['source'] ?? null) && trim($answer['source']) !== '' ? 'event:' . trim($answer['source']) : 'event:' . $index;
            $sources[$name] = self::merge($sources[$name] ?? null, $answer);
        }

        if (Config::rulesDocuments()) {
            $sources['documents'] = ['paths' => $this->documentPaths(), 'cookies' => [], 'query_params' => []];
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

        foreach ($sources as $name => $entries) {
            $entries = self::clean($entries);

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

        return $merged + ['sources' => $clean];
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

        return ['paths' => ['/manager*', '/install*'], 'cookies' => $cookies, 'query_params' => []];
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
     * Paths of published documents that are not text/html or not cacheable. Read on demand, once
     * per registry; a missing column or table yields none.
     *
     * @return list<string>
     */
    private function documentPaths(): array
    {
        if ($this->documentPaths !== null) {
            return ($this->documentPaths)();
        }

        if ($this->documents !== null) {
            return $this->documents['paths'];
        }

        $paths = [];

        try {
            $limit = Config::rulesDocumentsLimit();
            $hasType = Schema::hasColumn('site_content', 'contentType');
            $hasCacheable = Schema::hasColumn('site_content', 'cacheable');

            if ($limit > 0 && ($hasType || $hasCacheable)) {
                $ids = DB::table('site_content')
                    ->where('published', 1)
                    ->where('deleted', 0)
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
                    ->pluck('id');

                $urls = $this->urls ??= new UrlBuilder();

                foreach ($ids as $id) {
                    $url = $urls->forDocument((int) $id);
                    $path = $url !== null ? (string) parse_url($url, PHP_URL_PATH) : '';

                    if ($path !== '' && $path !== '/') {
                        $paths[] = $path;
                    }
                }
            }
        } catch (\Throwable) {
            $paths = [];
        }

        $this->documents = ['paths' => $paths, 'cookies' => [], 'query_params' => []];

        return $paths;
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
