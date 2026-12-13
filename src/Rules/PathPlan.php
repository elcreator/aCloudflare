<?php

namespace Elcreator\aCloudflare\Rules;

/**
 * Picks the shape of the HTML rule's path part, whatever the exclusions came from.
 *
 * `deny` lists what is not cached (every other path on the hosts is); `allow` lists the published
 * pages that are cached (every other path is not). On known pages both cache the same set; they
 * differ only on paths that are not pages (package routes, 404s), which `allow` never caches. In
 * `auto` the shorter expression wins, ties to `deny`. Cookies and query parameters are carved out
 * in both. Building the page list costs a URL per page, so it is skipped when even four characters
 * a page could not beat the `deny` expression.
 */
final class PathPlan
{
    public const AUTO = 'auto';

    public const DENY = 'deny';

    public const ALLOW = 'allow';

    public const MODES = [self::AUTO, self::DENY, self::ALLOW];

    /** Fewest characters one more path adds to an `in {...}` set: `"/"` and a space. */
    private const MIN_PER_PATH = 4;

    /**
     * @param list<string> $hosts
     * @param array{paths: list<string>, cookies: list<string>, query_params: list<string>, keep?: list<string>} $collected
     * @param \Closure(): int $pageCount
     * @param \Closure(int): list<string> $pagePaths
     * @param list<string> $pageOwners packages serving pages that are not documents: `auto` never lists pages then
     * @return array{mode: string, expression: string, length: int, allow: list<string>|null, alternative: array{mode: string, length: int|null, note: string|null}}
     */
    public static function choose(CacheRuleBuilder $builder, array $hosts, array $collected, \Closure $pageCount, \Closure $pagePaths, string $mode, int $pagesLimit, array $pageOwners = []): array
    {
        $mode = in_array($mode, self::MODES, true) ? $mode : self::AUTO;
        $bypass = ['paths' => $collected['paths'] ?? [], 'cookies' => $collected['cookies'] ?? [], 'query_params' => $collected['query_params'] ?? []];
        $keep = $collected['keep'] ?? [];
        $escapes = array_values(array_filter($keep, static fn ($path) => self::excluded($path, $bypass['paths'])));

        $deny = $builder->expression($hosts, $bypass, null, $escapes);
        $result = static fn (string $chosen, string $expression, ?array $allow, string $other, ?int $otherLength, ?string $note) => [
            'mode' => $chosen,
            'expression' => $expression,
            'length' => strlen($expression),
            'allow' => $allow,
            'alternative' => ['mode' => $other, 'length' => $otherLength, 'note' => $note],
        ];

        if ($mode === self::DENY) {
            return $result(self::DENY, $deny, null, self::ALLOW, null, 'forced');
        }

        if ($mode === self::AUTO && $pageOwners !== []) {
            return $result(self::DENY, $deny, null, self::ALLOW, null, 'package_pages');
        }

        $count = $pageCount();
        $note = match (true) {
            $count === 0 => 'no_pages',
            $count > $pagesLimit => 'too_many',
            $mode === self::AUTO && $count * self::MIN_PER_PATH >= strlen($deny) => 'longer',
            default => null,
        };

        if ($note !== null) {
            return $result(self::DENY, $deny, null, self::ALLOW, null, $note);
        }

        $allow = [];

        foreach ($pagePaths($pagesLimit) as $path) {
            if (!self::excluded($path, $bypass['paths'])) {
                $allow[$path] = true;
            }
        }

        foreach ($keep as $path) {
            $allow[$path] = true;
        }

        $allow = array_keys($allow);
        sort($allow);

        if ($allow === []) {
            return $result(self::DENY, $deny, null, self::ALLOW, null, 'no_pages');
        }

        $listed = $builder->expression($hosts, $bypass, $allow);

        if ($mode === self::ALLOW || strlen($listed) < strlen($deny)) {
            return $result(self::ALLOW, $listed, $allow, self::DENY, strlen($deny), null);
        }

        return $result(self::DENY, $deny, null, self::ALLOW, strlen($listed), null);
    }

    /**
     * Whether a plan caches a path for a visitor without a session cookie or a carved-out query
     * parameter, and why: `kept` (a person overrode an exclusion), `excluded` (`entry` matches),
     * `listed` (a listed page), `not_listed` (the rule lists pages, this is none), `default`.
     *
     * @param array{mode: string, allow: list<string>|null, bypass: array{paths: list<string>}, keep: list<string>} $plan
     * @return array{cached: bool, reason: string, entry: ?string}
     */
    public static function status(array $plan, string $path): array
    {
        if (in_array($path, $plan['keep'], true)) {
            return ['cached' => true, 'reason' => 'kept', 'entry' => $path];
        }

        foreach ($plan['bypass']['paths'] as $entry) {
            if (CacheRuleBuilder::covers($entry, $path)) {
                return ['cached' => false, 'reason' => 'excluded', 'entry' => $entry];
            }
        }

        if ($plan['mode'] === self::ALLOW) {
            return in_array($path, $plan['allow'] ?? [], true)
                ? ['cached' => true, 'reason' => 'listed', 'entry' => $path]
                : ['cached' => false, 'reason' => 'not_listed', 'entry' => null];
        }

        return ['cached' => true, 'reason' => 'default', 'entry' => null];
    }

    /** @param list<string> $entries */
    public static function excluded(string $path, array $entries): bool
    {
        foreach ($entries as $entry) {
            if (CacheRuleBuilder::covers($entry, $path)) {
                return true;
            }
        }

        return false;
    }
}
