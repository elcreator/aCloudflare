<?php

namespace Elcreator\aCloudflare\Rules;

use Illuminate\Container\Container;

/**
 * URL prefixes of the front-end languages when sLang (seiger/slang) routes the site, so a page
 * excluded under one language is excluded under every language.
 *
 * sLang serves each front language under `/<segment>/` (segment from `s_lang_url_map`, else the
 * locale) and the default language without a prefix unless `s_lang_default_show` is on. Soft:
 * the class name is a string, and any failure reading it means "no languages".
 */
final class Languages
{
    public const CLASS_NAME = 'Seiger\sLang\sLang';

    /** @var array<string, string> locale => URL segment */
    private array $segments = [];

    /**
     * @param array<string, string> $segments front locale => URL segment
     * @param string $base the site's path (a subdirectory install puts the segment after it)
     */
    public function __construct(array $segments, private string $default, private bool $defaultInUrl, private string $base = '/')
    {
        foreach ($segments as $locale => $segment) {
            $locale = trim((string) $locale);
            $segment = trim(strtolower((string) $segment), " \t/");

            if ($locale !== '' && preg_match('/^[a-z0-9_-]+$/', $segment)) {
                $this->segments[$locale] = $segment;
            }
        }

        $this->default = trim($this->default);
        $this->base = '/' . trim($this->base, '/') . '/';
        $this->base = $this->base === '//' ? '/' : $this->base;
    }

    /**
     * The installed sLang's settings, or null without sLang (or with one language and nothing to add).
     *
     * @param (\Closure(): object)|null $resolve test seam: returns the sLang service
     */
    public static function detect(?string $class = null, ?\Closure $resolve = null): ?self
    {
        $class ??= self::CLASS_NAME;

        try {
            if ($resolve === null && !class_exists($class)) {
                return null;
            }

            $lang = $resolve !== null ? $resolve() : Container::getInstance()->make($class);
            $front = array_values(array_unique(array_filter(array_map('trim', (array) $lang->langFront()), static fn ($l) => $l !== '')));
            $default = trim((string) $lang->langDefault());
            $inUrl = method_exists($lang, 'defaultInUrl') ? (bool) $lang->defaultInUrl() : self::setting('s_lang_default_show') === '1';
            $segments = [];

            foreach ($front as $locale) {
                $segments[$locale] = method_exists($lang, 'langSegment') ? (string) $lang->langSegment($locale) : $locale;
            }

            $languages = new self($segments, $default, $inUrl, self::sitePath());

            return count($languages->segments) > 1 || ($inUrl && $languages->segments !== []) ? $languages : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Every language form of each path, the given ones included, in input order.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public function expand(array $paths): array
    {
        $out = [];

        foreach ($paths as $path) {
            foreach ($this->variants((string) $path) as $variant) {
                $out[$variant] = true;
            }
        }

        return array_keys($out);
    }

    /** @return list<string> the path under every front language; the path itself first */
    public function variants(string $path): array
    {
        if (!str_starts_with($path, $this->base)) {
            return [$path];
        }

        $rest = $this->strip(substr($path, strlen($this->base)));

        // A language's home (or everything under it) stays as given: `/en/*` must not become `/*`.
        if ($rest === '' || $rest === '*') {
            return [$path];
        }

        $out = [$path => true];

        foreach ($this->segments as $locale => $segment) {
            $out[$this->base . ($this->prefixed($locale) ? $segment . '/' : '') . $rest] = true;
        }

        return array_keys($out);
    }

    /** The site's home path (the default language's, without a prefix). */
    public function home(): string
    {
        return $this->base;
    }

    /**
     * The home path of every prefixed language (`variants()` keeps a language's home as given).
     *
     * @return list<string>
     */
    public function homes(): array
    {
        $out = [];

        foreach ($this->segments as $locale => $segment) {
            if ($this->prefixed($locale)) {
                $out[] = $this->base . $segment . '/';
            }
        }

        return array_values(array_unique($out));
    }

    /** The path without its leading language segment, when it has one sLang would route. */
    private function strip(string $rest): string
    {
        foreach ($this->segments as $locale => $segment) {
            if (!$this->prefixed($locale)) {
                continue;
            }

            if ($rest === $segment) {
                return '';
            }

            if (str_starts_with($rest, $segment . '/')) {
                return substr($rest, strlen($segment) + 1);
            }
        }

        return $rest;
    }

    private function prefixed(string $locale): bool
    {
        return $locale !== $this->default || $this->defaultInUrl;
    }

    private static function sitePath(): string
    {
        try {
            $url = function_exists('evo') ? (string) evo()->getConfig('site_url', '') : '';
        } catch (\Throwable) {
            $url = '';
        }

        return (string) (parse_url($url, PHP_URL_PATH) ?: '/');
    }

    private static function setting(string $name): string
    {
        try {
            return function_exists('evo') ? trim((string) evo()->getConfig($name, '')) : '';
        } catch (\Throwable) {
            return '';
        }
    }
}
