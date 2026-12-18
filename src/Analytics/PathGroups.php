<?php

namespace Elcreator\aCloudflare\Analytics;

use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\Config;
use Illuminate\Support\Facades\DB;

/**
 * Sorts request paths into the groups the Analytics tab reports a cache hit ratio for: what the
 * HTML rule achieves on the home page, listings (documents with children), other documents, and
 * static assets. Classification is pure; `make()` reads the listing paths from the site.
 */
final class PathGroups
{
    public const GROUPS = ['home', 'listings', 'documents', 'assets', 'other'];

    /** Cloudflare cache statuses served from the edge without the origin rendering the page. */
    public const CACHED_STATUSES = ['hit', 'stale', 'revalidated', 'updating'];

    /** Listings looked up at most (one makeUrl each). */
    public const LISTINGS_LIMIT = 500;

    /** @var array<string, true> */
    private array $listings = [];

    /** @var array<string, true> */
    private array $extensions = [];

    /**
     * @param list<string> $listingPaths paths of documents with children
     * @param list<string> $extensions static file extensions (no dot)
     */
    public function __construct(array $listingPaths, array $extensions)
    {
        foreach ($listingPaths as $path) {
            $path = self::normalize($path);

            if ($path !== '/') {
                $this->listings[$path] = true;
            }
        }

        foreach ($extensions as $extension) {
            $this->extensions[strtolower(ltrim(trim($extension), '.'))] = true;
        }
    }

    /** Listing paths from `site_content` (published parents of published children). */
    public static function make(): self
    {
        $extensions = array_merge(Config::rulesStatic()['extensions'], ['map', 'txt', 'xml', 'json', 'pdf', 'mp4', 'webm', 'eot', 'otf']);

        return new self(self::listingPaths(), array_values(array_unique($extensions)));
    }

    /** @return list<string> */
    public static function listingPaths(): array
    {
        try {
            $ids = DB::table('site_content as c')
                ->join('site_content as p', 'p.id', '=', 'c.parent')
                ->where('c.published', 1)->where('c.deleted', 0)
                ->where('p.published', 1)->where('p.deleted', 0)
                ->distinct()->orderBy('p.id')->limit(self::LISTINGS_LIMIT)
                ->pluck('p.id')->all();
        } catch (\Throwable) {
            return [];
        }

        $paths = [];

        foreach ($ids as $id) {
            try {
                // Not 'full': under sMultisite that doubles the origin ({@see \Elcreator\aCloudflare\Purge\UrlBuilder::forDocument()}).
                $url = (string) evo()->makeUrl((int) $id);
            } catch (\Throwable) {
                continue;
            }

            $path = parse_url($url, PHP_URL_PATH);

            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    public function classify(string $path): string
    {
        $path = self::normalize($path);

        if ($path === '/' || $path === '/index.php') {
            return 'home';
        }

        $manager = Paths::managerUri();

        if (str_starts_with($path, $manager . '/') || $path === $manager || str_starts_with($path, '/cdn-cgi/')) {
            return 'other';
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($extension !== '' && isset($this->extensions[$extension])) {
            return 'assets';
        }

        return isset($this->listings[$path]) ? 'listings' : 'documents';
    }

    /**
     * Requests and edge-served requests per group, with the ratio (null without requests).
     *
     * @param list<array{path: string, status: string, count: int}> $rows
     * @return array<string, array{requests: int, cached: int, ratio: ?float}>
     */
    public function summarize(array $rows): array
    {
        $groups = array_fill_keys(self::GROUPS, ['requests' => 0, 'cached' => 0, 'ratio' => null]);

        foreach ($rows as $row) {
            $group = $this->classify((string) $row['path']);
            $count = max(0, (int) $row['count']);
            $groups[$group]['requests'] += $count;

            if (in_array(strtolower((string) $row['status']), self::CACHED_STATUSES, true)) {
                $groups[$group]['cached'] += $count;
            }
        }

        foreach ($groups as $name => $group) {
            $groups[$name]['ratio'] = $group['requests'] > 0 ? round($group['cached'] / $group['requests'], 4) : null;
        }

        return $groups;
    }

    /** Path without scheme, host and query; trailing slash dropped (but `/` kept). */
    private static function normalize(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            $path = (string) (parse_url($path, PHP_URL_PATH) ?? '');
        }

        $path = explode('?', explode('#', $path, 2)[0], 2)[0];
        $path = '/' . ltrim($path, '/');

        return $path === '/' ? '/' : rtrim($path, '/');
    }
}
