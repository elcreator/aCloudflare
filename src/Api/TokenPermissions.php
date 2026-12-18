<?php

namespace Elcreator\aCloudflare\Api;

/**
 * What to grant the API token, row by row as Cloudflare's token editor names it, and what each row
 * gives. Every row is optional: a missing one only turns its own feature off.
 *
 * The page's permission table and the "create token" links are built from this list.
 */
final class TokenPermissions
{
    /** Purge on save and the HTML cache rule: what the package is for. */
    public const MINIMAL = 'minimal';

    /** Every zone-level row. Includes the minimal ones. */
    public const FULL = 'full';

    /**
     * In no link: Account Settings also covers the account's members, too much for one switch
     * that the dashboard has as well.
     */
    public const EXTRA = 'extra';

    /**
     * `row` is level, permission, access. `link` is the [key, type] of Cloudflare's token template
     * URL, null when no key is known. `sure` = the key is in Cloudflare's documented table; the
     * form drops a key it does not know without a word, so the page asks to add the others by hand.
     *
     * Keys of the features {@see TokenCheck::FEATURES} probes, plus `bots` and `rum`, which it does not.
     * `single_redirect` and `bot_management` are guesses after the group names: a wrong one costs
     * nothing, since the form drops it.
     */
    public const ROWS = [
        'zones' => ['row' => ['Zone', 'Zone', 'Read'], 'set' => self::MINIMAL, 'link' => ['zone', 'read'], 'sure' => true],
        'purge' => ['row' => ['Zone', 'Cache Purge', 'Purge'], 'set' => self::MINIMAL, 'link' => ['cache', 'purge'], 'sure' => true],
        // UNVERIFIED key: used by other tools' links, absent from Cloudflare's table
        'cache_rules' => ['row' => ['Zone', 'Cache Rules', 'Edit'], 'set' => self::MINIMAL, 'link' => ['cache_settings', 'edit'], 'sure' => false],
        'settings_doctor' => ['row' => ['Zone', 'Zone Settings', 'Edit'], 'set' => self::FULL, 'link' => ['zone_settings', 'edit'], 'sure' => true],
        'analytics' => ['row' => ['Zone', 'Analytics', 'Read'], 'set' => self::FULL, 'link' => ['analytics', 'read'], 'sure' => true],
        'ip_actions' => ['row' => ['Zone', 'Firewall Services', 'Edit'], 'set' => self::FULL, 'link' => ['firewall_services', 'edit'], 'sure' => true],
        // UNVERIFIED key, as above
        'waf' => ['row' => ['Zone', 'Zone WAF', 'Edit'], 'set' => self::FULL, 'link' => ['zone_waf', 'edit'], 'sure' => false],
        // UNVERIFIED keys, guessed
        'redirects' => ['row' => ['Zone', 'Single Redirect', 'Edit'], 'set' => self::FULL, 'link' => ['single_redirect', 'edit'], 'sure' => false],
        'bots' => ['row' => ['Zone', 'Bot Management', 'Edit'], 'set' => self::FULL, 'link' => ['bot_management', 'edit'], 'sure' => false],
        'rum' => ['row' => ['Account', 'Account Settings', 'Edit'], 'set' => self::EXTRA, 'link' => null, 'sure' => false],
    ];

    /**
     * The token list, where an existing token is edited (Edit in its menu). Cloudflare documents no
     * link to one token's edit form and no way to prefill it, so this is as close as a link gets.
     */
    public const TOKENS = 'https://dash.cloudflare.com/profile/api-tokens';

    private const FORM = self::TOKENS;

    /**
     * Which row an API path needs, for a refusal the page turns into "add this row". Paths of
     * single rules (`rulesets/<id>/rules/<id>`) name no phase: the caller knows the row then.
     */
    private const PATHS = [
        '#^zones/[^/]+/purge_cache$#' => 'purge',
        '#^zones/[^/]+/rulesets/phases/http_(request|response)_cache_settings(/|$)#' => 'cache_rules',
        '#^zones/[^/]+/rulesets/phases/http_request_dynamic_redirect(/|$)#' => 'redirects',
        '#^zones/[^/]+/rulesets/phases/(http_request_firewall_custom|http_ratelimit)(/|$)#' => 'waf',
        '#^zones/[^/]+/firewall/access_rules(/|$)#' => 'ip_actions',
        '#^zones/[^/]+/bot_management$#' => 'bots',
        '#^zones/[^/]+/(settings|cache)(/|$)#' => 'settings_doctor',
        '#^accounts/[^/]+/rum(/|$)#' => 'rum',
        '#^zones(/[^/]+)?$#' => 'zones',
    ];

    /**
     * The rows with what the last token check says: true, false, or null (not checked, or a row
     * the check does not probe).
     *
     * @param array<string, mixed>|null $check the cached check
     * @return list<array{key: string, label: string, set: string, sure: bool, probed: bool, granted: ?bool}>
     */
    public static function table(?array $check): array
    {
        $rows = [];

        foreach (self::ROWS as $key => $row) {
            $granted = null;
            $needs = TokenCheck::FEATURES[$key] ?? [];

            if ($check !== null && $needs !== []) {
                $answers = array_map(static fn ($p) => $check['permissions'][$p] ?? null, $needs);
                $granted = match (true) {
                    in_array(false, $answers, true) => false,
                    in_array(null, $answers, true) => null,
                    default => true,
                };
            }

            $rows[] = [
                'key' => $key,
                'label' => implode(' → ', $row['row']),
                'set' => $row['set'],
                'sure' => $row['sure'],
                'probed' => $needs !== [],
                'granted' => $granted,
            ];
        }

        return $rows;
    }

    /**
     * Cloudflare's "create token" form with the rows of a set filled in (a person still reviews
     * and creates it there). Short keys only: user tokens accept nothing else.
     */
    public static function link(string $set): string
    {
        $keys = [];

        foreach (self::ROWS as $row) {
            if ($row['link'] !== null && ($row['set'] === self::MINIMAL || $row['set'] === $set)) {
                $keys[] = ['key' => $row['link'][0], 'type' => $row['link'][1]];
            }
        }

        return self::FORM . '?' . http_build_query([
            'permissionGroupKeys' => json_encode($keys),
            'accountId' => '*',
            'zoneId' => 'all',
            'name' => 'aCloudflare',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** The row an API path needs, or null when the path does not tell. */
    public static function forPath(string $path): ?string
    {
        $path = trim($path, '/');

        foreach (self::PATHS as $pattern => $key) {
            if (preg_match($pattern, $path)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * What the page shows next to a refusal: the row to add and where to add it.
     *
     * @return array{key: string, label: string, edit: string, create: string}|null
     */
    public static function fix(string $key): ?array
    {
        if (!isset(self::ROWS[$key])) {
            return null;
        }

        return [
            'key' => $key,
            'label' => implode(' → ', self::ROWS[$key]['row']),
            'edit' => self::TOKENS,
            'create' => self::link(self::FULL),
        ];
    }

    /**
     * Rows the last check found missing.
     *
     * @param list<array{key: string, label: string, granted: ?bool}> $table {@see table()}
     * @return list<string> their labels
     */
    public static function missing(array $table): array
    {
        return array_values(array_map(static fn ($row) => $row['label'], array_filter($table, static fn ($row) => $row['granted'] === false)));
    }
}
