<?php

namespace Elcreator\aCloudflare\Images;

use Closure;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * Responsive images through Cloudflare Image Transformations (`/cdn-cgi/image/...`).
 *
 * Every template entry point (snippet `[[cfImage]]`, `@cfImage`, Latte `{cfImage}`, DocLister
 * prepare, the sGallery helper) goes through {@see render()}, which never throws. Rendering makes
 * no API call and writes nothing to the database: whether Transformations serve a host is
 * `images.transformations` (on | off) or, for `auto`, the `image_resizing` value the settings
 * doctor stored for the host's zone. Unknown means off, because `/cdn-cgi/image` exists only
 * behind Cloudflare with the feature enabled. Off gives the fallback (the original URL, or a
 * local WebP thumbnail), so the template stays the same either way. `onerror=redirect` makes
 * Cloudflare answer with the original when a transformation fails (quota spent included).
 */
final class CfImage
{
    public const SNIPPET = 'cfImage';
    public const PREFIX = '/cdn-cgi/image/';

    /** Formats worth transforming; SVG, GIF (animation) and anything else pass through untouched. */
    public const RASTER = ['jpg', 'jpeg', 'png', 'webp', 'avif'];

    public const FITS = ['scale-down', 'contain', 'cover', 'crop', 'pad'];

    private const MAX = 8192;

    /** @var array<string, array{0: int, 1: int}|false> intrinsic sizes read in this request */
    private static array $sizes = [];

    private static ?self $shared = null;

    private ?bool $transform;

    /** @var Closure(string): (array{0: int, 1: int}|null) */
    private Closure $sizeReader;

    /** @var Closure(string, ?int, int): ?string relative path => relative URL of a WebP thumbnail */
    private Closure $thumbnailer;

    /**
     * @param bool|null $transform null: decide from config and the stored doctor state
     * @param string|null $base site root on disk (ends with a slash)
     * @param string|null $baseUrl URL path of the site root (`/` or `/sub/`)
     * @param string|null $host the request host, for absolute URLs and the `auto` decision
     */
    public function __construct(
        ?bool $transform = null,
        ?Closure $sizeReader = null,
        ?Closure $thumbnailer = null,
        private ?string $base = null,
        private ?string $baseUrl = null,
        private ?string $host = null,
    ) {
        $this->transform = $transform;
        $this->sizeReader = $sizeReader ?? static fn (string $file): ?array => self::readSize($file);
        $this->thumbnailer = $thumbnailer ?? static fn (string $path, ?int $width, int $quality): ?string => self::phpThumb($path, $width, $quality);
    }

    /** The container's instance when bound (tests), else one shared per request. */
    public static function make(): self
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(self::class)) {
                return $container->make(self::class);
            }
        } catch (\Throwable) {
        }

        return self::$shared ??= new self();
    }

    /** Forget the per-request decision and size memo (FrankenPHP workers, tests). */
    public static function reset(): void
    {
        self::$shared = null;
        self::$sizes = [];
    }

    // ------------------------------------------------------------------ template entry points

    /**
     * `<img>` markup (or only the URL with `tag => false`). Never throws: on any error the
     * source is printed as it was given.
     *
     * @param array<string, mixed> $options w, h, q, fit, alt, class, id, title, sizes, srcset (bool),
     *     lazy (bool), loading, fetchpriority, tag (bool)
     */
    public static function render(mixed $src, array $options = []): string
    {
        $src = is_scalar($src) ? trim((string) $src) : '';

        try {
            $image = self::make();

            return self::flag($options['tag'] ?? true, true) ? $image->tag($src, $options) : $image->url($src, $options);
        } catch (\Throwable) {
            return self::flag($options['tag'] ?? true, true) ? ($src === '' ? '' : '<img src="' . self::e($src) . '" alt="">') : $src;
        }
    }

    /** `[[cfImage? &src=`assets/images/a.jpg` &w=`600` &alt=`...`]]` */
    public static function snippet($params = []): string
    {
        $params = is_array($params) ? $params : [];
        $src = $params['src'] ?? '';
        unset($params['src']);

        return self::render($src, $params);
    }

    /** Latte `{cfImage 'a.jpg', w: 600}`: the first positional argument is the source. */
    public static function latte(array $args = []): string
    {
        $src = $args['src'] ?? ($args[0] ?? '');
        unset($args['src'], $args[0]);

        $options = isset($args[1]) && is_array($args[1]) ? $args[1] + $args : $args;
        unset($options[1]);

        return self::render($src, $options);
    }

    /**
     * DocLister `&prepare=`Elcreator\aCloudflare\Images\CfImage::prepare``: for each field of
     * `&cfImageFields` (default `image`) adds `<field>.cfImage` (markup) and `<field>.cfImageUrl`.
     * Width, sizes and alt field come from `&cfImageWidth`, `&cfImageSizes`, `&cfImageAlt`.
     * Parameter names match DocLister's, so a call with named arguments works too.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function prepare(array $data = [], $modx = null, $_DocLister = null, $_extDocLister = null): array
    {
        $cfg = static function (string $key, $default) use ($_DocLister) {
            try {
                return is_object($_DocLister) && method_exists($_DocLister, 'getCFGDef') ? $_DocLister->getCFGDef($key, $default) : $default;
            } catch (\Throwable) {
                return $default;
            }
        };

        $options = array_filter([
            'w' => $cfg('cfImageWidth', ''),
            'sizes' => $cfg('cfImageSizes', ''),
        ], static fn ($v) => $v !== '' && $v !== null);
        $altField = (string) $cfg('cfImageAlt', 'pagetitle');

        foreach (array_filter(array_map('trim', explode(',', (string) $cfg('cfImageFields', 'image')))) as $field) {
            $value = $data[$field] ?? '';

            if (!is_string($value) || trim($value) === '') {
                continue;
            }

            $alt = is_scalar($data[$altField] ?? null) ? (string) $data[$altField] : '';
            $data[$field . '.cfImage'] = self::render($value, $options + ['alt' => $alt]);
            $data[$field . '.cfImageUrl'] = self::render($value, ['tag' => false] + $options);
        }

        return $data;
    }

    /**
     * sGallery: sGallery builds `$item->src` itself and has no URL hook, so templates wrap it:
     * `{!! \Elcreator\aCloudflare\Images\CfImage::gallery($item, ['w' => 600]) !!}`.
     */
    public static function gallery(mixed $item, array $options = []): string
    {
        $get = static fn (string $key) => is_array($item) ? ($item[$key] ?? null) : (is_object($item) ? ($item->{$key} ?? null) : null);

        try {
            $src = $get('src');
            $alt = $get('alt') ?? $get('title') ?? '';
        } catch (\Throwable) {
            return '';
        }

        return self::render(is_scalar($src) ? (string) $src : '', $options + ['alt' => is_scalar($alt) ? (string) $alt : '']);
    }

    // ------------------------------------------------------------------ PHP API

    /** Whether this request gets `/cdn-cgi/image` URLs. */
    public function transforming(): bool
    {
        return $this->transform ??= self::decide($this->host());
    }

    /** One URL: transformed, or the fallback (the source unchanged, or a local WebP thumbnail). */
    public function url(string $src, array $options = []): string
    {
        $source = $this->source($src);

        if ($source === null) {
            return $src;
        }

        $width = self::int($options['w'] ?? $options['width'] ?? null);
        $quality = self::int($options['q'] ?? $options['quality'] ?? null) ?? Config::imagesQuality();

        if (!$this->transforming()) {
            return $this->fallback($src, $source, $width, min(100, $quality));
        }

        return $this->transformed($source['url'], $width, self::int($options['h'] ?? $options['height'] ?? null), min(100, $quality), $options['fit'] ?? null);
    }

    /**
     * Attributes of the `<img>`: src, srcset + sizes (transformed only), width, height.
     *
     * @return array<string, string>
     */
    public function attributes(string $src, array $options = []): array
    {
        $source = $this->source($src);
        $w = self::int($options['w'] ?? $options['width'] ?? null);
        $h = self::int($options['h'] ?? $options['height'] ?? null);
        $intrinsic = $source !== null ? $this->intrinsic($source['file']) : null;
        $fit = is_string($options['fit'] ?? null) && in_array($options['fit'], self::FITS, true) ? $options['fit'] : null;
        // Only a transformed cover/crop/pad fills the w x h box; everything else (the fallback too) keeps the ratio.
        $fills = $w !== null && $h !== null && in_array($fit, ['cover', 'crop', 'pad'], true) && $source !== null && $this->transforming();

        if ($intrinsic !== null && $fills) {
            // Never upscaled: a box wider than the file shrinks with its ratio.
            if ($w > $intrinsic[0]) {
                $h = max(1, (int) round($h * $intrinsic[0] / $w));
                $w = $intrinsic[0];
            }
        } elseif ($intrinsic !== null) {
            // Scale-down: the largest size inside the requested box, never above the file.
            $scale = min($w !== null ? $w / $intrinsic[0] : 1.0, $h !== null ? $h / $intrinsic[1] : 1.0, 1.0);

            if ($w !== null || $h !== null) {
                $w = max(1, (int) round($intrinsic[0] * $scale));
                $h = null;
            }
        }

        $width = $w ?? $intrinsic[0] ?? null;
        $height = $h ?? ($width !== null && $intrinsic !== null ? max(1, (int) round($width * $intrinsic[1] / $intrinsic[0])) : null);

        $attributes = ['src' => $this->url($src, ['w' => $w, 'h' => $h, 'width' => null, 'height' => null] + $options)];

        if ($source !== null && $this->transforming() && self::flag($options['srcset'] ?? true, true)) {
            $quality = min(100, self::int($options['q'] ?? $options['quality'] ?? null) ?? Config::imagesQuality());
            $candidates = [];

            foreach ($this->widths($w, $intrinsic) as $candidate) {
                $candidateHeight = $h !== null && $w !== null ? max(1, (int) round($h * $candidate / $w)) : null;
                $candidates[] = $this->transformed($source['url'], $candidate, $candidateHeight, $quality, $fit) . ' ' . $candidate . 'w';
            }

            if (count($candidates) > 1) {
                $sizes = trim((string) ($options['sizes'] ?? ''));
                $attributes['srcset'] = implode(', ', $candidates);
                $attributes['sizes'] = $sizes !== '' ? $sizes : ($w !== null ? '(max-width: ' . $w . 'px) 100vw, ' . $w . 'px' : Config::imagesSizes());
            }
        }

        if ($width !== null) {
            $attributes['width'] = (string) $width;
        }

        if ($height !== null) {
            $attributes['height'] = (string) $height;
        }

        return $attributes;
    }

    /** The full `<img>` element. */
    public function tag(string $src, array $options = []): string
    {
        if ($src === '') {
            return '';
        }

        $attributes = $this->attributes($src, $options);
        $attributes['alt'] = is_scalar($options['alt'] ?? null) ? (string) $options['alt'] : '';

        foreach (['class', 'id', 'title', 'fetchpriority'] as $name) {
            if (is_scalar($options[$name] ?? null) && trim((string) $options[$name]) !== '') {
                $attributes[$name] = trim((string) $options[$name]);
            }
        }

        $loading = strtolower(trim((string) ($options['loading'] ?? '')));
        $attributes['loading'] = in_array($loading, ['lazy', 'eager'], true) ? $loading : (self::flag($options['lazy'] ?? true, true) ? 'lazy' : 'eager');
        $attributes['decoding'] = 'async';

        $html = '<img';

        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . self::e($value) . '"';
        }

        return $html . '>';
    }

    /**
     * `auto`: the host's zone has Transformations on according to the last settings doctor run.
     * A local or unmapped host is never transformed.
     */
    public static function decide(string $host): bool
    {
        if (!Config::isEnabled()) {
            return false;
        }

        $mode = Config::imagesTransformations();

        if ($mode !== 'auto') {
            return $mode === 'on';
        }

        try {
            if ($host === '' || UrlBuilder::isLocal($host)) {
                return false;
            }

            $zone = ZoneMap::make()->zoneForHost($host);
            $value = $zone !== null ? (ZoneDoctor::state()[$zone][ZoneDoctor::IMAGES_SETTING] ?? null) : null;

            return in_array($value, ['on', 'open'], true);
        } catch (\Throwable) {
            return false;
        }
    }

    // ------------------------------------------------------------------ internals

    /**
     * A local raster file this helper may transform, or null to pass the source through.
     *
     * @return array{url: string, path: string, file: string}|null url: path from the host root,
     *     path: decoded path relative to the site root, file: absolute file name
     */
    private function source(string $src): ?array
    {
        $src = trim($src);

        if ($src === '' || str_starts_with(strtolower($src), 'data:') || str_contains($src, '?') || str_contains($src, '#')) {
            return null;
        }

        if (preg_match('~^(?:https?:)?//~i', $src)) {
            $parts = parse_url(str_starts_with($src, '//') ? 'http:' . $src : $src);
            $host = strtolower((string) ($parts['host'] ?? ''));

            if ($host === '' || !$this->sameHost($host)) {
                return null;
            }

            $src = (string) ($parts['path'] ?? '');
        } elseif (preg_match('~^[a-z][a-z0-9+.-]*:~i', $src)) {
            return null;
        }

        $baseUrl = $this->baseUrl();
        $url = str_starts_with($src, '/') ? $src : $baseUrl . $src;

        if (str_starts_with($url, self::PREFIX) || !str_starts_with($url, $baseUrl)) {
            return null;
        }

        $path = rawurldecode(substr($url, strlen($baseUrl)));

        if ($path === '' || str_contains($path, "\0") || in_array('..', explode('/', str_replace('\\', '/', $path)), true)) {
            return null;
        }

        if (!in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::RASTER, true)) {
            return null;
        }

        return ['url' => $url, 'path' => $path, 'file' => $this->base() . $path];
    }

    private function transformed(string $url, ?int $width, ?int $height, int $quality, mixed $fit): string
    {
        $options = [];

        if ($width !== null) {
            $options[] = 'width=' . $width;
        }

        if ($height !== null) {
            $options[] = 'height=' . $height;
        }

        if (is_string($fit) && in_array($fit, self::FITS, true)) {
            $options[] = 'fit=' . $fit;
        }

        $options[] = 'quality=' . $quality;
        $options[] = 'format=auto';
        $options[] = 'onerror=redirect';

        $path = implode('/', array_map('rawurlencode', explode('/', rawurldecode(ltrim($url, '/')))));

        return self::PREFIX . implode(',', $options) . '/' . $path;
    }

    /**
     * The WebP thumbnail does not depend on the visitor's Accept header: HTML is edge-cached, so
     * one visitor's variant would be served to everyone.
     *
     * @param array{url: string, path: string, file: string} $source
     */
    private function fallback(string $src, array $source, ?int $width, int $quality): string
    {
        if (Config::imagesFallback() !== 'webp' || !is_file($source['file'])) {
            return $src;
        }

        try {
            $thumb = ($this->thumbnailer)($source['path'], $width, $quality);
        } catch (\Throwable) {
            $thumb = null;
        }

        if (!is_string($thumb) || $thumb === '') {
            return $src;
        }

        return str_starts_with($thumb, '/') ? $thumb : $this->baseUrl() . $thumb;
    }

    /**
     * Configured widths no wider than the file, and with a requested width, up to twice it (for
     * dense screens) plus the width itself. Fewer widths, fewer unique transformations.
     *
     * @param array{0: int, 1: int}|null $intrinsic
     * @return list<int>
     */
    private function widths(?int $width, ?array $intrinsic): array
    {
        $max = $intrinsic[0] ?? self::MAX;

        if ($width !== null) {
            $max = min($max, $width * 2);
        }

        $widths = array_filter(Config::imagesWidths(), static fn (int $w) => $w <= $max);

        if ($width !== null) {
            $widths[] = $width;
        }

        $widths = array_values(array_unique($widths));
        sort($widths);

        return $widths;
    }

    /** @return array{0: int, 1: int}|null */
    private function intrinsic(string $file): ?array
    {
        if (!array_key_exists($file, self::$sizes)) {
            try {
                $size = ($this->sizeReader)($file);
            } catch (\Throwable) {
                $size = null;
            }

            self::$sizes[$file] = is_array($size) && ($size[0] ?? 0) > 0 && ($size[1] ?? 0) > 0 ? [(int) $size[0], (int) $size[1]] : false;
        }

        return self::$sizes[$file] ?: null;
    }

    /**
     * Width and height of a file, read once per file version: kept in the cache store under its
     * path, mtime and size (a replaced file gets a new key).
     *
     * @return array{0: int, 1: int}|null
     */
    public static function readSize(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }

        $read = static function () use ($file): ?array {
            $info = @getimagesize($file);

            return is_array($info) && $info[0] > 0 && $info[1] > 0 ? [(int) $info[0], (int) $info[1]] : null;
        };

        try {
            $container = Container::getInstance();

            if ($container->bound('cache')) {
                $key = 'acloudflare.image.' . md5($file . '|' . filemtime($file) . '|' . filesize($file));
                $cache = $container->make('cache');
                $size = $cache->get($key);

                if (is_array($size) && count($size) === 2) {
                    return [(int) $size[0], (int) $size[1]];
                }

                $size = $read();

                if ($size !== null) {
                    $cache->forever($key, $size);
                }

                return $size;
            }
        } catch (\Throwable) {
        }

        return $read();
    }

    /** The core's phpThumb (`HelperProcessor`), asked for WebP without the Accept-dependent copy. */
    private static function phpThumb(string $path, ?int $width, int $quality): ?string
    {
        $container = Container::getInstance();

        if (!$container->bound('HelperProcessor')) {
            return null;
        }

        $result = $container->make('HelperProcessor')->phpThumb($path, 'f=webp,q=' . $quality . ($width !== null ? ',w=' . $width : ''), false);

        if (!is_string($result) || $result === '' || str_contains($result, 'noimage')) {
            return null;
        }

        // The core returns the path even when phpThumb failed (only logged): no file, no link.
        return is_file(Paths::base() . rawurldecode(ltrim($result, '/'))) ? $result : null;
    }

    private function sameHost(string $host): bool
    {
        $own = strtolower($this->host());
        $strip = static fn (string $h): string => str_starts_with($h, 'www.') ? substr($h, 4) : $h;

        return $own !== '' && $strip($own) === $strip($host);
    }

    private function host(): string
    {
        if ($this->host !== null) {
            return $this->host;
        }

        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');

        if ($host === '') {
            try {
                $host = (string) parse_url((new UrlBuilder())->siteUrl(), PHP_URL_HOST);
            } catch (\Throwable) {
                $host = '';
            }
        }

        return $this->host = strtolower((string) preg_replace('/:\d+$/', '', $host));
    }

    private function base(): string
    {
        return $this->base ??= Paths::base();
    }

    private function baseUrl(): string
    {
        if ($this->baseUrl === null) {
            $url = '/';

            foreach (['EVO_BASE_URL', 'MODX_BASE_URL'] as $name) {
                if (defined($name)) {
                    $url = (string) constant($name);
                    break;
                }
            }

            $this->baseUrl = '/' . trim($url, '/') . (trim($url, '/') === '' ? '' : '/');
        }

        return $this->baseUrl;
    }

    private static function int(mixed $value): ?int
    {
        if (!is_numeric($value) || (int) $value < 1) {
            return null;
        }

        return min(self::MAX, (int) $value);
    }

    private static function flag(mixed $value, bool $default): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_string($value)) {
            return !in_array(strtolower(trim($value)), ['0', 'false', 'no', 'off'], true);
        }

        return (bool) $value;
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
