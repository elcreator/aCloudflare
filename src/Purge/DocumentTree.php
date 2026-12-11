<?php

namespace Elcreator\aCloudflare\Purge;

use Illuminate\Support\Facades\DB;

/**
 * The document tree as stored in `site_content`, plus the URLs the CMS builds for it.
 *
 * Parents and children are read from the table, not from the alias listing: during a save the
 * in-memory listing is the old one (the core refreshes it after `OnDocFormSave`), so only the
 * table knows where a document lives now. URLs come from `makeUrl()`, i.e. from that listing.
 */
final class DocumentTree
{
    /** How far up a parent chain is followed (also stops a corrupt cycle). */
    private const MAX_DEPTH = 32;

    public function __construct(private ?UrlBuilder $urls = null)
    {
    }

    public function urls(): UrlBuilder
    {
        return $this->urls ??= new UrlBuilder();
    }

    /** @return array{parent: int, alias: string, published: int, deleted: int}|null */
    public function row(int $id): ?array
    {
        if ($id <= 0) {
            return null;
        }

        try {
            $row = DB::table('site_content')->where('id', $id)->first(['parent', 'alias', 'published', 'deleted']);
        } catch (\Throwable) {
            return null;
        }

        return $row === null ? null : [
            'parent' => (int) $row->parent,
            'alias' => (string) $row->alias,
            'published' => (int) $row->published,
            'deleted' => (int) $row->deleted,
        ];
    }

    /**
     * Ancestor ids, nearest first, starting from `$parent` (the document's own parent).
     *
     * @return list<int>
     */
    public function ancestorsFrom(int $parent): array
    {
        $ids = [];

        while ($parent > 0 && !in_array($parent, $ids, true) && count($ids) < self::MAX_DEPTH) {
            $ids[] = $parent;
            $parent = (int) ($this->row($parent)['parent'] ?? 0);
        }

        return $ids;
    }

    /** @return list<int> */
    public function ancestors(int $id): array
    {
        return $this->ancestorsFrom((int) ($this->row($id)['parent'] ?? 0));
    }

    /**
     * Descendant ids (trashed ones included: their URLs may still be cached), breadth first.
     *
     * @return list<int>|null null when there are more than `$limit`
     */
    public function descendants(int $id, int $limit): ?array
    {
        $found = [];
        $level = [$id];

        try {
            while ($level !== []) {
                $children = DB::table('site_content')->whereIn('parent', $level)->pluck('id')->map(static fn ($v) => (int) $v)->all();
                $children = array_values(array_diff($children, $found, [$id]));
                $found = [...$found, ...$children];

                if (count($found) > $limit) {
                    return null;
                }

                $level = $children;
            }
        } catch (\Throwable) {
            return $found;
        }

        return $found;
    }

    /** The document's absolute URL, or null when the CMS builds none. */
    public function url(int $id): ?string
    {
        return $this->urls()->forDocument($id);
    }

    /**
     * @param iterable<int> $ids
     * @return list<string>
     */
    public function urlsOf(iterable $ids): array
    {
        $list = [];

        foreach ($ids as $id) {
            $url = $this->url((int) $id);

            if ($url !== null) {
                $list[$url] = true;
            }
        }

        return array_keys($list);
    }

    /**
     * The home page and `sitemap.xml` of the site `$url` lives on (per domain under multisite).
     *
     * @return list<string>
     */
    public function siteWide(?string $url): array
    {
        $site = $this->urls()->siteUrl();
        $origin = $url !== null ? self::origin($url) : null;

        // The site URL may carry a subdirectory; another domain of a multisite is served from its root.
        if ($origin === null || $origin === self::origin($site)) {
            return [$site, $site . 'sitemap.xml'];
        }

        return [$origin . '/', $origin . '/sitemap.xml'];
    }

    /** `scheme://host[:port]` of an absolute URL. */
    public static function origin(string $url): ?string
    {
        $parts = parse_url($url);

        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }
}
