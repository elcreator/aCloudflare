<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Support\State;

/**
 * Parts of the HTML rule a person took out with one click, whichever source added them.
 *
 * `cache`: exclusion paths dropped (exact, or a prefix ending in `*`); an exact one is also cached
 * when an excluded prefix covers it, and listed among the cached paths when the rule lists those.
 * `cookies` / `query_params`: carve-outs dropped. Adding a part back is either undoing one of these
 * or a line in the person's own list ({@see BypassRegistry::user()}).
 */
final class Overrides
{
    public const STATE = 'rules_overrides';

    public const KINDS = ['cache', 'cookies', 'query_params'];

    /** @return array{cache: list<string>, cookies: list<string>, query_params: list<string>} */
    public static function get(): array
    {
        $stored = State::get(self::STATE, []);

        return self::clean(is_array($stored) ? $stored : []);
    }

    /** @param array<string, mixed> $overrides */
    public static function put(array $overrides): void
    {
        State::put(self::STATE, self::clean($overrides));
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array{cache: list<string>, cookies: list<string>, query_params: list<string>}
     */
    public static function clean(array $overrides): array
    {
        $kinds = ['cache' => 'paths', 'cookies' => 'cookies', 'query_params' => 'query_params'];
        $out = [];

        foreach ($kinds as $kind => $as) {
            $list = [];

            foreach (is_array($overrides[$kind] ?? null) ? $overrides[$kind] : [] as $value) {
                $value = BypassRegistry::normalize($as, $value);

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

    /**
     * The merged exclusions without the parts taken out, what was taken out, and the exact paths
     * to keep cached.
     *
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>} $merged
     * @param array{cache: list<string>, cookies: list<string>, query_params: list<string>} $overrides
     * @return array{bypass: array{paths: list<string>, cookies: list<string>, query_params: list<string>}, removed: array{paths: list<string>, cookies: list<string>, query_params: list<string>}, keep: list<string>}
     */
    public static function apply(array $merged, array $overrides): array
    {
        $map = ['paths' => $overrides['cache'], 'cookies' => $overrides['cookies'], 'query_params' => $overrides['query_params']];
        $bypass = [];
        $removed = [];

        foreach (BypassRegistry::KINDS as $kind) {
            $bypass[$kind] = array_values(array_diff($merged[$kind] ?? [], $map[$kind]));
            $removed[$kind] = array_values(array_intersect($merged[$kind] ?? [], $map[$kind]));
        }

        $keep = array_values(array_filter($overrides['cache'], static fn ($path) => !str_ends_with($path, '*')));

        return ['bypass' => $bypass, 'removed' => $removed, 'keep' => $keep];
    }
}
