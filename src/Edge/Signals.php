<?php

namespace Elcreator\aCloudflare\Edge;

use Illuminate\Container\Container;

/**
 * The soft side of aAnalytics' `aanalytics.signals` binding: used only when it is bound, has
 * `contractVersion()` and is at least the version this package was written against. Anything
 * else (absent, older, broken) reads as "no signals", never as an error.
 */
final class Signals
{
    public const BINDING = 'aanalytics.signals';

    public const MIN_VERSION = 1;

    /** The binding, or null when it is absent, too old or fails to resolve. */
    public static function get(): ?object
    {
        try {
            $container = Container::getInstance();

            if (!$container->bound(self::BINDING)) {
                return null;
            }

            $signals = $container->make(self::BINDING);

            if (!is_object($signals) || !method_exists($signals, 'contractVersion')) {
                return null;
            }

            return (int) $signals->contractVersion() >= self::MIN_VERSION ? $signals : null;
        } catch (\Throwable) {
            return null;
        }
    }

    public static function available(): bool
    {
        return self::get() !== null;
    }

    /**
     * What aAnalytics knows about an address. The array's shape is aAnalytics' (UNVERIFIED: the
     * contract names the method only), so callers read it defensively.
     *
     * @return array<string, mixed>|null
     */
    public static function actorScore(string $ip): ?array
    {
        $signals = self::get();

        if ($signals === null || !method_exists($signals, 'actorScore')) {
            return null;
        }

        try {
            $score = $signals->actorScore($ip);

            return is_array($score) ? $score : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /** Human pageviews aAnalytics counted in the range (null when it cannot say). */
    public static function humanPageviews(\DateTimeInterface $from, \DateTimeInterface $to, ?string $host = null): ?int
    {
        $signals = self::get();

        if ($signals === null || !method_exists($signals, 'humanPageviews')) {
            return null;
        }

        try {
            $count = $signals->humanPageviews($from, $to, $host);

            return is_int($count) || (is_numeric($count) && (int) $count == $count) ? max(0, (int) $count) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * aAnalytics' site-wide Core Web Vitals (p75 per metric), i.e. it runs its own beacon. Shape is
     * aAnalytics'; only "an array or not" is relied on.
     *
     * @return array<string, mixed>|null
     */
    public static function vitalsSummary(): ?array
    {
        $signals = self::get();

        if ($signals === null || !method_exists($signals, 'vitalsSummary')) {
            return null;
        }

        try {
            $summary = $signals->vitalsSummary(null);

            return is_array($summary) && $summary !== [] ? $summary : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 404 paths aAnalytics counted in the range, busiest first: `{path, hits, referrers}` each,
     * read defensively (`url`/`count`/`top_referrers` are accepted too). Null when aAnalytics
     * cannot say.
     *
     * @return list<array{path: string, hits: int, referrers: list<string>}>|null
     */
    public static function notFoundReport(\DateTimeInterface $from, \DateTimeInterface $to, int $limit = 100): ?array
    {
        $signals = self::get();

        if ($signals === null || !method_exists($signals, 'notFoundReport')) {
            return null;
        }

        try {
            $report = $signals->notFoundReport($from, $to, $limit);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($report)) {
            return null;
        }

        $rows = [];

        foreach ($report as $row) {
            $row = is_object($row) ? (array) $row : $row;

            if (!is_array($row)) {
                continue;
            }

            $path = $row['path'] ?? $row['url'] ?? null;

            if (!is_string($path) || trim($path) === '') {
                continue;
            }

            $referrers = [];

            foreach ((array) ($row['referrers'] ?? $row['top_referrers'] ?? []) as $key => $referrer) {
                // A list of strings, a map referrer => hits, or rows with a `referrer`/`url` field.
                $name = is_string($referrer) ? $referrer : (is_array($referrer) ? ($referrer['referrer'] ?? $referrer['url'] ?? null) : (is_string($key) ? $key : null));

                if (is_string($name) && $name !== '') {
                    $referrers[] = mb_substr($name, 0, 300);
                }
            }

            $rows[] = ['path' => trim($path), 'hits' => max(0, (int) ($row['hits'] ?? $row['count'] ?? 0)), 'referrers' => array_slice($referrers, 0, 3)];
        }

        return $rows;
    }

    /** True when aAnalytics says the address is a verified good bot (read defensively). */
    public static function isVerifiedBot(string $ip): bool
    {
        $score = self::actorScore($ip);

        if ($score === null) {
            return false;
        }

        if (($score['verified_bot'] ?? false) === true || ($score['good_bot'] ?? false) === true) {
            return true;
        }

        // aAnalytics v1 answers `verified_bot` as the verified crawler's name, '' when none.
        if (is_string($score['verified_bot'] ?? null) && trim($score['verified_bot']) !== '') {
            return true;
        }

        foreach (['class', 'kind', 'type', 'category'] as $key) {
            if (in_array(strtolower((string) ($score[$key] ?? '')), ['good_bot', 'verified_bot'], true)) {
                return true;
            }
        }

        return false;
    }
}
