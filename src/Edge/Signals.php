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

        foreach (['class', 'kind', 'type', 'category'] as $key) {
            if (in_array(strtolower((string) ($score[$key] ?? '')), ['good_bot', 'verified_bot'], true)) {
                return true;
            }
        }

        return false;
    }
}
