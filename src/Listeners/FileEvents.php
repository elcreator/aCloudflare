<?php

namespace Elcreator\aCloudflare\Listeners;

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Purge\PurgeCollector;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * File changes -> the URLs of the changed files, purged after the response on every host of the
 * mapped zones (one web root serves all of them).
 *
 * Both file managers fire the same `OnFileBrowser*` events (core 3.5.x / 3.6.x); older cores fire
 * them from the media browser only, and the Files module's upload as `OnFileManagerUpload`. A
 * plugin that writes files says so with the string event `aCloudflare.FilesChanged`
 * (`{paths}`: files or folders, absolute or below the site root).
 *
 * A new name is purged too: Cloudflare keeps a 404 for a few minutes. Image variants
 * (`/cdn-cgi/image/...`) go with their original's URL. A folder is purged file by file; what
 * goes away with it (delete, rename, move) is listed in the before-event, while it still exists.
 * More files than a purge sends without escalating: Purge Everything for the mapped zones.
 *
 * Handlers return nothing: an answer to a before-event would refuse the change.
 */
final class FileEvents
{
    public const CHANGED = 'aCloudflare.FilesChanged';

    public const REASON = 'file_change';

    /** @var array<string, list<string>|null> folder => its files (below it) before it went; null: too many */
    private array $before = [];

    private ?bool $configured = null;

    /** @var list<string>|null the site root as configured and as resolved (a symlinked deploy differs) */
    private ?array $roots = null;

    /** The folder the last before-event listed: an older core names it `false` in the after-event. */
    private ?string $lastFolder = null;

    public function __construct(
        private ?ZoneMap $zones = null,
        private ?PurgeCollector $collector = null,
        private ?UrlBuilder $urls = null,
        private ?string $base = null,
    ) {
    }

    public function register(Dispatcher $events): void
    {
        $on = function (string $event, string $method) use ($events): void {
            $events->listen($event, function ($params = []) use ($method): void {
                $this->guard($method, is_array($params) ? $params : []);
            });
        };

        $on('evolution.OnFileBrowserUpload', 'written');
        $on('evolution.OnFileManagerUpload', 'written');
        $on('evolution.OnFileBrowserSave', 'written');
        $on('evolution.OnFileBrowserNewFile', 'written');
        $on('evolution.OnBeforeFileBrowserDelete', 'remember');
        $on('evolution.OnFileBrowserDelete', 'deleted');
        $on('evolution.OnBeforeFileBrowserRename', 'remember');
        $on('evolution.OnFileBrowserRename', 'renamed');
        $on('evolution.OnBeforeFileBrowserMove', 'rememberMoved');
        $on('evolution.OnFileBrowserMove', 'moved');
        $on('evolution.OnFileBrowserCopy', 'copied');
        $on('evolution.OnFileBrowserUnzip', 'unzipped');
        $on(self::CHANGED, 'changed');
    }

    /** Upload, save, new file: `{filepath: folder, filename}`. */
    public function written(array $params): void
    {
        $this->purge([$this->join($params['filepath'] ?? '', $params['filename'] ?? '')]);
    }

    /** Before a delete or rename: a folder's files, while they are there. */
    public function remember(array $params): void
    {
        if (($params['element'] ?? '') === 'dir') {
            $this->rememberFolder((string) ($params['filepath'] ?? ''));
        }
    }

    /** `{element: file|link|dir, filename?, filepath}` */
    public function deleted(array $params): void
    {
        if (($params['element'] ?? '') === 'dir') {
            $listed = $this->recalled($params['filepath'] ?? '');

            if ($listed !== null) {
                $this->purgeFolder($listed[0], $listed[1]);
            }

            return;
        }

        $this->purge([$this->join($params['filepath'] ?? '', $params['filename'] ?? '')]);
    }

    /** File `{filepath: folder, filename, newname}`; folder `{filepath: the folder, newname}`. */
    public function renamed(array $params): void
    {
        $newName = (string) ($params['newname'] ?? '');

        if (($params['element'] ?? '') === 'dir') {
            $listed = $this->recalled($params['filepath'] ?? '');

            if ($listed !== null) {
                [$folder, $files] = $listed;
                $this->purgeFolder($folder, $files);
                $this->purgeFolder($this->join(dirname($folder), $newName), $files);
            }

            return;
        }

        $folder = (string) ($params['filepath'] ?? '');
        $this->purge([$this->join($folder, $params['filename'] ?? ''), $this->join($folder, $newName)]);
    }

    /** Before a move: `{oldpath, filename, newpath}`; a moved folder's files, while they are there. */
    public function rememberMoved(array $params): void
    {
        $this->rememberFolder((string) ($params['oldpath'] ?? ''));
    }

    public function moved(array $params): void
    {
        $old = (string) ($params['oldpath'] ?? '');
        $new = $this->join($params['newpath'] ?? '', $params['filename'] ?? '');

        if (array_key_exists($this->key($old), $this->before)) {
            [, $files] = $this->recalled($old);
            $this->purgeFolder($old, $files);
            $this->purgeFolder($new, $files);

            return;
        }

        $this->purge([$old, $new]);
    }

    /** File `{oldpath, filename: the copy's name, newpath: its folder}`; folder the same with `element: dir`. */
    public function copied(array $params): void
    {
        $copy = $this->join($params['newpath'] ?? '', $params['filename'] ?? '');

        if (is_dir($copy)) {
            $this->purgeFolder($copy, $this->listFiles($copy));

            return;
        }

        $this->purge([$copy]);
    }

    /** `{filepath, filename, files}`: every file the archive wrote. */
    public function unzipped(array $params): void
    {
        $this->purge(array_map('strval', array_filter((array) ($params['files'] ?? []), 'is_string')));
    }

    /** `aCloudflare.FilesChanged`: `{paths}` (or `{path}`), files or folders, absolute or below the site root. */
    public function changed(array $params): void
    {
        $paths = array_filter(array_merge((array) ($params['paths'] ?? []), (array) ($params['path'] ?? [])), 'is_string');
        $files = [];

        foreach ($paths as $path) {
            $path = $this->absolutePath($path);

            if (is_dir($path)) {
                $this->purgeFolder($path, $this->listFiles($path));
            } else {
                $files[] = $path;
            }
        }

        $this->purge($files);
    }

    /**
     * The URLs of files on every host of the mapped zones.
     *
     * @param list<string> $files absolute paths
     * @return list<string>
     */
    public function urlsFor(array $files): array
    {
        $site = $this->urls()->siteUrl();
        $scheme = (string) (parse_url($site, PHP_URL_SCHEME) ?: 'https');
        $prefix = '/' . trim((string) parse_url($site, PHP_URL_PATH), '/');
        $prefix = $prefix === '/' ? '/' : $prefix . '/';
        $hosts = $this->hosts();
        $urls = [];

        $outside = [];

        foreach ($files as $file) {
            $relative = $this->relative($file);

            if ($relative === null) {
                $outside[] = $file;
                continue;
            }

            $segments = explode('/', $relative);
            // as a browser sends it, and fully escaped in case a client escaped more
            $spellings = array_unique([
                implode('/', array_map(self::encode(...), $segments)),
                implode('/', array_map('rawurlencode', $segments)),
            ]);

            foreach ($hosts as $host) {
                foreach ($spellings as $encoded) {
                    // a loopback host (a console run, the demo) goes onto `purge.site_url`, as document URLs do
                    $url = $this->urls()->absolute($scheme . '://' . $host . $prefix . $encoded);

                    if ($url !== null) {
                        $urls[$url] = true;
                    }
                }
            }
        }

        if ($outside !== []) {
            $this->log(Lang::get('purge_files_outside', ['count' => count($outside), 'path' => $outside[0]]));
        }

        return array_keys($urls);
    }

    /**
     * A path segment as a browser requests it, which is how Cloudflare keys it: spaces, `%`, `#`, `?` and
     * non-ASCII escaped, the characters a browser sends as they are (`(`, `)`, `!`, `+`, ...) left alone.
     */
    private static function encode(string $segment): string
    {
        return strtr(rawurlencode($segment), [
            '%21' => '!', '%24' => '$', '%26' => '&', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*',
            '%2B' => '+', '%2C' => ',', '%3B' => ';', '%3D' => '=', '%3A' => ':', '%40' => '@',
        ]);
    }

    private function rememberFolder(string $folder): void
    {
        if ($folder !== '' && is_dir($folder)) {
            $this->lastFolder = $this->key($folder);
            $this->before[$this->lastFolder] = $this->listFiles($folder);
        }
    }

    /**
     * The folder and what its before-event listed (null: too many to list), or null when nothing was
     * listed for it. A folder named `false` or '' is the one listed last.
     *
     * @return array{0: string, 1: list<string>|null}|null
     */
    private function recalled(mixed $folder): ?array
    {
        $key = is_string($folder) && $folder !== '' ? $this->key($folder) : (string) $this->lastFolder;

        if ($key === '' || !array_key_exists($key, $this->before)) {
            return null;
        }

        $files = $this->before[$key];
        unset($this->before[$key]);

        return [$key, $files];
    }

    /**
     * Files below a folder, relative to it; null when there are more than one purge sends.
     *
     * @return list<string>|null
     */
    private function listFiles(string $folder): ?array
    {
        $limit = $this->limit();
        $files = [];

        try {
            // links are not followed: what they lead to was not changed
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));

            foreach ($items as $item) {
                if (!$item->isFile()) {
                    continue;
                }

                if (count($files) >= $limit) {
                    return null;
                }

                $files[] = ltrim(substr($this->normal($item->getPathname()), strlen($this->normal($folder))), '/');
            }
        } catch (\Throwable) {
            return null;
        }

        return $files;
    }

    /** @param list<string>|null $files below `$folder`; null: too many to list, so the zones go whole */
    private function purgeFolder(string $folder, ?array $files): void
    {
        if ($files === null) {
            $this->purgeEverything();

            return;
        }

        $this->purge(array_map(fn (string $file) => $this->join($folder, $file), $files));
    }

    /** @param list<string> $files absolute paths */
    private function purge(array $files): void
    {
        $urls = $this->urlsFor(array_values(array_filter($files, static fn ($file) => $file !== '')));

        if ($urls === []) {
            return;
        }

        if (count($urls) > $this->limit()) {
            $this->purgeEverything();

            return;
        }

        $this->collector()->add($urls, self::REASON);
    }

    private function purgeEverything(): void
    {
        $this->log(Lang::get('purge_files_everything', ['limit' => $this->limit()]));
        $this->collector()->all(self::REASON);
    }

    /** Files a purge sends before Cloudflare would be asked to purge everything anyway. */
    private function limit(): int
    {
        return Config::purgeBatchSize() * Config::purgeMaxBatches();
    }

    /** @return list<string> */
    private function hosts(): array
    {
        $hosts = [];

        foreach ($this->zones()->entries() as $entry) {
            if ($entry['zone_id'] !== '') {
                foreach ($entry['hosts'] as $host) {
                    $hosts[$host] = true;
                }
            }
        }

        return array_keys($hosts);
    }

    /** @return list<string> */
    private function roots(): array
    {
        if ($this->roots === null) {
            $base = $this->base ?? (defined('EVO_BASE_PATH') ? (string) constant('EVO_BASE_PATH') : '');
            $real = $base !== '' ? realpath($base) : false;
            $this->roots = array_values(array_unique(array_filter([
                rtrim($this->normal($base), '/'),
                $real !== false ? rtrim($this->normal($real), '/') : '',
            ])));
        }

        return $this->roots;
    }

    /** A path below the site root, in either spelling of the root; null outside it. */
    private function relative(string $path): ?string
    {
        $path = $this->normal($path);

        foreach ($this->roots() as $root) {
            if (str_starts_with($path, $root . '/')) {
                return substr($path, strlen($root) + 1);
            }
        }

        return null;
    }

    private function absolutePath(string $path): string
    {
        $path = $this->normal(trim($path));

        // `/assets/x.css` means the site's, unless such a path exists on its own
        if ($path === '' || $this->relative($path) !== null || preg_match('#^[a-z]:/#i', $path)
            || (str_starts_with($path, '/') && file_exists($path))) {
            return $path;
        }

        return ($this->roots()[0] ?? '') . '/' . ltrim($path, '/');
    }

    private function join(mixed $folder, mixed $name): string
    {
        $folder = is_string($folder) ? rtrim($this->normal($folder), '/') : '';
        $name = is_string($name) ? trim($name, '/\\') : '';

        return $folder === '' || $name === '' ? '' : $folder . '/' . $name;
    }

    private function key(string $path): string
    {
        return rtrim($this->normal($path), '/');
    }

    private function normal(string $path): string
    {
        return str_replace('\\', '/', $path);
    }

    /** Fail-soft, and only on a site with a mapped zone. */
    private function guard(string $method, array $params): void
    {
        try {
            if (!Config::purgeFiles() || !$this->configured()) {
                return;
            }

            $this->{$method}($params);
        } catch (\Throwable $e) {
            $this->log(Lang::get('listener_failed', ['method' => $method, 'error' => $e->getMessage()]));
        }
    }

    private function configured(): bool
    {
        if ($this->configured === null) {
            try {
                $this->configured = $this->zones()->zoneIds() !== [];
            } catch (\Throwable) {
                $this->configured = false;
            }
        }

        return $this->configured;
    }

    private function log(string $message): void
    {
        try {
            evo()->logEvent(0, 2, $message, Client::LOG_SOURCE);
        } catch (\Throwable) {
            // Nothing left to tell.
        }
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }

    private function urls(): UrlBuilder
    {
        return $this->urls ??= new UrlBuilder();
    }

    private function collector(): PurgeCollector
    {
        return $this->collector ??= PurgeCollector::instance();
    }
}
