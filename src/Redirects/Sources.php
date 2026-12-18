<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Integrations\SSeo;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every redirect the site already answers, from each source, in priority order: the package's
 * list (manual and accepted suggestions), sSeo `s_redirects` (soft: class + table), the 301 log
 * of moved documents, weblink documents. When two name the same old address, the first wins.
 *
 * Every value is foreign or visitor-made (sSeo rows, weblink content, 404 paths), so old paths
 * are validated before they reach an expression: a leading `/`, no quotes, backslashes,
 * whitespace, control characters or `*`. An old URL with a query string or fragment is skipped
 * with a reason (Single Redirects here match the path only).
 *
 * Targets stay site paths unless a source names another host: {@see RedirectSync} puts them on
 * the rule's own host. URLs the CMS builds are not trusted for their host, because a console
 * process (the queued sync) builds them on `http://localhost/`: a local host is dropped, and a
 * weblink is never scoped by its host.
 */
final class Sources
{
    public const STATUSES = [301, 302, 303, 307, 308];

    /** Columns of sSeo's table as the roadmap names them (UNVERIFIED against sSeo's migration). */
    public const SSEO_TABLE = 's_redirects';

    public const MAX_PATH = 1024;

    public const MAX_TARGET = 2048;

    public function __construct(private ?string $sseoClass = null, private ?UrlBuilder $urls = null)
    {
    }

    /**
     * @return array{items: list<array{source: string, key: string, host: string, site: string, path: string, target: string, status: int}>, skipped: list<array{source: string, key: string, value: string, reason: string}>, sseo: bool}
     */
    public function collect(): array
    {
        $items = [];
        $skipped = [];
        $sseo = $this->sseoAvailable();

        foreach (RedirectList::all() as $row) {
            if ($row['enabled'] && $row['source'] !== 'move') {
                $this->add($items, $skipped, $row['source'], 'list:' . $row['id'], $row['host'] !== '' ? 'https://' . $row['host'] . $row['old_path'] : $row['old_path'], $row['target'], $row['status'], '', $row['host']);
            }
        }

        if ($sseo) {
            foreach ($this->sseoRows() as $row) {
                $this->add($items, $skipped, 'sseo', 'sseo:' . $row['id'], $row['old_url'], $row['new_url'], self::status($row['type']), $row['site_key'], $row['site_key'] === '' ? self::hostOf($row['old_url']) : '');
            }
        }

        foreach (RedirectList::all() as $row) {
            if ($row['enabled'] && $row['source'] === 'move') {
                $this->add($items, $skipped, 'move', 'list:' . $row['id'], $row['host'] !== '' ? 'https://' . $row['host'] . $row['old_path'] : $row['old_path'], $row['target'], $row['status'], '', $row['host']);
            }
        }

        if (Config::redirectsWeblinks()) {
            foreach ($this->weblinks() as $row) {
                // The host comes from the sMultisite site the weblink belongs to (read from the tree,
                // the same in console and manager), never from its URL: the console builds those on
                // localhost. Without sMultisite a weblink is host-less.
                $this->add($items, $skipped, 'weblink', 'doc:' . $row['id'], self::pathOnly($row['url']), $row['target'], Config::redirectsWeblinkStatus(), '', $row['host']);
            }
        }

        return ['items' => $items, 'skipped' => $skipped, 'sseo' => $sseo];
    }

    public function sseoAvailable(): bool
    {
        return (new SSeo($this->sseoClass))->available();
    }

    /**
     * The host and path of an old address (absolute URL, `/path` or `path`), or null when it
     * cannot be matched safely. Query strings and fragments are refused (see {@see reason()}).
     *
     * @return array{host: string, path: string}|null
     */
    public static function oldAddress(string $value): ?array
    {
        return self::reason($value) === null ? self::split($value) : null;
    }

    /** Why an old address cannot become a rule ('invalid', 'query', 'wildcard'), or null when it can. */
    public static function reason(string $value): ?string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > self::MAX_PATH || preg_match('/["\\\\\s\x00-\x1f\x7f<>]/', $value)) {
            return 'invalid';
        }

        if (str_contains($value, '?') || str_contains($value, '#')) {
            return 'query';
        }

        if (str_contains($value, '*')) {
            return 'wildcard';
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) && !preg_match('#^https?://#i', $value)) {
            return 'invalid';
        }

        return self::split($value) === null ? 'invalid' : null;
    }

    /**
     * A redirect target: an absolute http(s) URL as given, or a site path made absolute on `$host`
     * (else the site URL). Null for anything else.
     */
    public static function target(string $value, ?string $host = null, ?UrlBuilder $urls = null): ?string
    {
        $value = trim($value);

        if ($value === '' || strlen($value) > self::MAX_TARGET || preg_match('/["\\\\\s\x00-\x1f\x7f<>]/', $value)) {
            return null;
        }

        try {
            $absolute = ($urls ?? new UrlBuilder())->absolute($value, $host !== null && $host !== '' ? $host : null);
        } catch (\Throwable) {
            return null;
        }

        return $absolute !== null && preg_match('#^https?://#i', $absolute) ? $absolute : null;
    }

    /** A status code Single Redirects accept; anything else is a permanent redirect. */
    public static function status(mixed $value): int
    {
        $code = is_numeric($value) ? (int) $value : 301;

        return in_array($code, self::STATUSES, true) ? $code : 301;
    }

    /** @return array{host: string, path: string}|null */
    private static function split(string $value): ?array
    {
        $value = trim($value);
        $host = '';

        if (preg_match('#^https?://#i', $value)) {
            $host = ZoneMap::host($value);
            $path = parse_url($value, PHP_URL_PATH);
            $path = is_string($path) && $path !== '' ? $path : '/';

            if ($host === '') {
                return null;
            }
        } else {
            $path = '/' . ltrim($value, '/');
        }

        return ['host' => $host, 'path' => $path];
    }

    private static function hostOf(string $url): string
    {
        return preg_match('#^https?://#i', trim($url)) ? ZoneMap::host($url) : '';
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $skipped
     */
    private function add(array &$items, array &$skipped, string $source, string $key, string $old, string $target, int $status, string $site, string $host): void
    {
        $reason = self::reason($old);
        $address = $reason === null ? self::split($old) : null;

        if ($address === null) {
            $skipped[] = ['source' => $source, 'key' => $key, 'value' => mb_substr($old, 0, 200), 'reason' => $reason ?? 'invalid'];

            return;
        }

        $host = $host !== '' ? $host : $address['host'];
        $host = UrlBuilder::isLocal($host) ? '' : $host;
        $resolved = $this->resolveTarget($target);

        if ($resolved === null) {
            $skipped[] = ['source' => $source, 'key' => $key, 'value' => mb_substr($target, 0, 200), 'reason' => 'target'];

            return;
        }

        $items[] = [
            'source' => $source,
            'key' => $key,
            'host' => $host,
            'site' => $site,
            'path' => $address['path'],
            'target' => $resolved,
            'status' => $status,
        ];
    }

    /**
     * A target as a rule can carry it: an absolute http(s) URL on a real host, or a site path
     * (`/...`, put on the rule's host later). `[~id~]` tags (anywhere, as the core rewrites them)
     * become the document's path; a URL the CMS built on a local host becomes its path. Null when
     * it is none of these or a tag names no document.
     */
    public function resolveTarget(string $value): ?string
    {
        $value = trim($value);
        $missing = false;

        if (preg_match('/^[1-9]\d*$/', $value)) {
            $value = '[~' . $value . '~]';
        }

        $value = (string) preg_replace_callback('/\[~([1-9]\d*)~\]/', function (array $m) use (&$missing): string {
            $url = $this->urls()->forDocument((int) $m[1]);
            $missing = $missing || $url === null;

            return $url !== null ? self::pathOnly($url) : '';
        }, $value);

        if ($missing || $value === '' || preg_match('/["\\\\\s\x00-\x1f\x7f<>\[\]]/', $value) || strlen($value) > self::MAX_TARGET) {
            return null;
        }

        if (preg_match('#^https?://#i', $value)) {
            $host = ZoneMap::host($value);

            if ($host === '') {
                return null;
            }

            return UrlBuilder::isLocal($host) ? self::pathOnly($value) : $value;
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $value) || str_starts_with($value, '//')) {
            return null;
        }

        // Site-relative, as the core anchors weblink paths to the base URL.
        return '/' . ltrim($value, '/');
    }

    /** Path, query and fragment of a URL (`/` when it has no path). */
    public static function pathOnly(string $url): string
    {
        if (!preg_match('#^https?://#i', trim($url))) {
            return trim($url);
        }

        $parts = parse_url(trim($url));
        $path = is_array($parts) && isset($parts['path']) && $parts['path'] !== '' ? $parts['path'] : '/';

        return $path . (isset($parts['query']) ? '?' . $parts['query'] : '') . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');
    }

    private function urls(): UrlBuilder
    {
        return $this->urls ??= new UrlBuilder();
    }

    /** @return list<array{id: string, old_url: string, new_url: string, type: mixed, site_key: string}> */
    private function sseoRows(): array
    {
        try {
            $rows = DB::table(self::SSEO_TABLE)->limit(5000)->get();
        } catch (\Throwable) {
            return [];
        }

        $list = [];

        foreach ($rows as $row) {
            $row = (array) $row;

            // A switched-off row, when sSeo has such a column (name UNVERIFIED).
            foreach (['active', 'published', 'enabled'] as $flag) {
                if (array_key_exists($flag, $row) && !(int) $row[$flag]) {
                    continue 2;
                }
            }

            $list[] = [
                'id' => (string) ($row['id'] ?? count($list)),
                'old_url' => (string) ($row['old_url'] ?? ''),
                'new_url' => (string) ($row['new_url'] ?? ''),
                'type' => $row['type'] ?? null,
                'site_key' => trim((string) ($row['site_key'] ?? '')),
            ];
        }

        return $list;
    }

    /**
     * Published weblink documents (`type = reference`): their own URL and where they point. The
     * core redirects them with a 302 on every visit; the edge can answer that alone.
     *
     * The root of an sMultisite site is a weblink to its domain too: it is the site, not a redirect.
     *
     * @return list<array{id: int, url: string, target: string, host: string}>
     */
    private function weblinks(): array
    {
        try {
            if (!Schema::hasColumn('site_content', 'type')) {
                return [];
            }

            $rows = DB::table('site_content')->where('type', 'reference')->where('published', 1)->where('deleted', 0)
                ->orderBy('id')->limit(Config::redirectsWeblinksLimit())->get(['id', 'content']);
        } catch (\Throwable) {
            return [];
        }

        $list = [];
        $roots = $this->urls()->multisiteRoots();

        foreach ($rows as $row) {
            if (isset($roots[(int) $row->id])) {
                continue;
            }

            $url = $this->urls()->forDocument((int) $row->id);
            $content = trim((string) $row->content);

            if ($url !== null && $content !== '') {
                $list[] = ['id' => (int) $row->id, 'url' => $url, 'target' => $content, 'host' => (string) $this->urls()->siteHost((int) $row->id)];
            }
        }

        return $list;
    }
}
