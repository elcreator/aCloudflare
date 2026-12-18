<?php

namespace Elcreator\aCloudflare\Purge;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * Absolute URLs for purging. Cloudflare purges by full URL, so a path needs a scheme and a host.
 *
 * The base is `purge.site_url` when set, else `EVO_SITE_URL` (fixed by the CMS per request, per
 * domain under sMultisite), else the `site_url` setting; a loopback candidate loses to a real one. A path given with a host (another site of a multisite) keeps the base's
 * scheme on that host. A CLI process has no request, so its site URL may be `http://localhost/`:
 * that is logged once, and such URLs are never sent ({@see isLocal()}) unless `purge.site_url` pins a
 * real origin, which full loopback URLs are then moved onto ({@see pinLocal()}).
 */
final class UrlBuilder
{
    private static bool $warned = false;

    /** @var array<int, string>|null sMultisite roots, read once per builder */
    private ?array $roots = null;

    /**
     * @param \Closure(): ?array<int, string>|null $roots sMultisite document roots => host
     *        ({@see ZoneMap::multisiteRoots()}); a test seam
     */
    public function __construct(private ?string $siteUrl = null, private ?\Closure $multisite = null)
    {
    }

    public function siteUrl(): string
    {
        if ($this->siteUrl === null) {
            // A console process gets EVO_SITE_URL from no request: http://localhost/, or the first
            // EVO_SITE_HOSTNAMES host over plain http. `purge.site_url` pins the real one.
            $candidates = [Config::purgeSiteUrl(), defined('EVO_SITE_URL') ? (string) constant('EVO_SITE_URL') : ''];

            try {
                $candidates[] = function_exists('evo') ? (string) evo()->getConfig('site_url', '') : '';
            } catch (\Throwable) {
                // No CMS: the next fallback.
            }

            $candidates = array_values(array_filter(array_map('trim', $candidates), static fn ($url) => $url !== ''));
            $url = $candidates[0] ?? 'http://localhost';

            foreach ($candidates as $candidate) {
                if (!self::isLocal(ZoneMap::host($candidate))) {
                    $url = $candidate;
                    break;
                }
            }

            $this->siteUrl = rtrim($url, '/') . '/';
            $this->warnIfLocal($this->siteUrl);
        }

        return $this->siteUrl;
    }

    /**
     * The absolute http(s) URL, or null for anything that is not one (mailto:, javascript:, '').
     *
     * @param string|null $host a host (or URL) a path belongs to; null: the site URL's host
     */
    public function absolute(string $url, ?string $host = null): ?string
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\s<>"]/', $url)) {
            return null;
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*):#i', $url, $match)) {
            return in_array(strtolower($match[1]), ['http', 'https'], true) && ZoneMap::host($url) !== '' ? self::pinLocal($url) : null;
        }

        $base = $this->siteUrl();
        $scheme = (string) parse_url($base, PHP_URL_SCHEME);

        if (str_starts_with($url, '//')) {
            return ZoneMap::host('http:' . $url) !== '' ? $scheme . ':' . $url : null;
        }

        $host = $host !== null ? ZoneMap::host($host) : '';

        if ($host !== '') {
            return $scheme . '://' . $host . '/' . ltrim($url, '/');
        }

        if (str_starts_with($url, '/')) {
            $origin = $scheme . '://' . parse_url($base, PHP_URL_HOST);
            $port = parse_url($base, PHP_URL_PORT);

            return $origin . ($port ? ':' . $port : '') . $url;
        }

        // Evo links are relative to the site URL, which may include a subdirectory.
        return $base . $url;
    }

    /** The full URL of a document, or null when the CMS cannot build one. */
    public function forDocument(int $id): ?string
    {
        if ($id <= 0 || !function_exists('evo')) {
            return null;
        }

        // Not 'full': sMultisite's OnMakeDocUrl puts the owning site's domain in front of what
        // makeUrl built, so a full URL became https://kids.example.comhttps://shop.example/page.
        try {
            $url = (string) evo()->makeUrl($id);
        } catch (\Throwable) {
            return null;
        }

        if ($url === '') {
            return null;
        }

        if (!preg_match('#^[a-z][a-z0-9+.-]*:#i', $url)) {
            return $this->absolute($url, $this->siteHost($id));
        }

        // sMultisite's domain carries `server_protocol`, plain http in a console process: keep its host,
        // take the scheme of the site URL (Cloudflare's cache key includes the scheme).
        $host = ZoneMap::host($url);

        if ($host === '' || $this->siteHost($id) === null || self::isLocal($host)) {
            return $this->absolute($url);
        }

        $rest = (string) preg_replace('#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $url);

        return $this->absolute($rest !== '' ? $rest : '/', $host);
    }

    /**
     * The host of the sMultisite site a document belongs to: its top ancestor is the site's
     * root document; a top-level page belongs to the default site. Null without sMultisite.
     */
    public function siteHost(int $id): ?string
    {
        if ($this->multisiteRoots() === []) {
            return null;
        }

        $ancestors = (new DocumentTree($this))->ancestors($id);
        $top = $ancestors !== [] ? end($ancestors) : $id;

        return $this->roots[$top] ?? $this->roots[0] ?? null;
    }

    /**
     * sMultisite root documents => host ([] without sMultisite). Root 0 is the default site.
     *
     * @return array<int, string>
     */
    public function multisiteRoots(): array
    {
        return $this->roots ??= ($this->multisite ?? static fn () => ZoneMap::multisiteRoots())() ?? [];
    }

    /**
     * A full URL on a loopback host moved onto `purge.site_url` when that pins a real site.
     *
     * makeUrl() answers on the host the CMS runs under: http://localhost/ in a console
     * process, or the local address of a site served behind a tunnel or in the demo. The pin says
     * which public origin those pages have; without it such URLs stay local and are never sent.
     */
    private static function pinLocal(string $url): string
    {
        $pinned = Config::purgeSiteUrl();

        if ($pinned === '' || !self::isLocal(ZoneMap::host($url)) || self::isLocal(ZoneMap::host($pinned))
            || !preg_match('#^(https?://[^/?\#]+)#i', $pinned, $origin)) {
            return $url;
        }

        return (string) preg_replace('#^https?://[^/?\#]+#i', $origin[1], $url);
    }

    /** Loopback hosts: a purge there means the URL was built without knowing the site. */
    public static function isLocal(string $host): bool
    {
        $host = trim(strtolower($host), '[]');

        return $host === 'localhost' || str_ends_with($host, '.localhost') || $host === '::1' || str_starts_with($host, '127.');
    }

    private function warnIfLocal(string $url): void
    {
        if (self::$warned || !self::isLocal(ZoneMap::host($url)) || !self::inConsole()) {
            return;
        }

        self::$warned = true;

        try {
            evo()->logEvent(0, 2, Lang::get('purge_local_site_url', ['url' => $url]), 'aCloudflare');
        } catch (\Throwable) {
            // Logging must never break a purge.
        }
    }

    /** Whether this process serves no request (artisan, a worker). Asks the app, so tests can say. */
    public static function inConsole(): bool
    {
        try {
            $app = Container::getInstance();

            if (method_exists($app, 'runningInConsole')) {
                return (bool) $app->runningInConsole();
            }
        } catch (\Throwable) {
            // No container: fall back to the SAPI.
        }

        return PHP_SAPI === 'cli';
    }

    /** For tests: let the next local site URL warn again. */
    public static function resetWarning(): void
    {
        self::$warned = false;
    }
}
