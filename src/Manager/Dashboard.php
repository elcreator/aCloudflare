<?php

namespace Elcreator\aCloudflare\Manager;

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Analytics\PathGroups;
use Elcreator\aCloudflare\Analytics\WebAnalytics;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Api\TokenPermissions;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Origin\Snippets;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Redirects\RedirectList;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Elcreator\aCloudflare\Redirects\NotFoundSuggestions;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\PathPlan;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Security\Panic;
use Elcreator\aCloudflare\Security\Toggles;
use Elcreator\aCloudflare\Security\Turnstile;
use Elcreator\aCloudflare\Security\WafTemplates;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Support\TurnstileKeys;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Support\Facades\DB;

/**
 * The data of the module page (and of `cloudflare.status`), built without calling Cloudflare.
 * The token appears only masked; the cached check carries no part of it.
 */
final class Dashboard
{
    /** acf_state key of the last template scan (run from the Doctor tab). */
    public const TEMPLATE_SCAN = 'doctor_templates';

    /** @return array<string, mixed> */
    public static function build(TokenStore $tokens, ZoneMap $zones, int $jobs = 20): array
    {
        return [
            'token' => self::token($tokens),
            'check' => self::check((new TokenCheck($tokens, $zones))->cached()),
            'setup' => self::setup($tokens, $zones),
            'server_addr' => (string) ($_SERVER['SERVER_ADDR'] ?? ''),
            'zones' => [
                'file' => $zones->file(),
                'entries' => self::zoneEntries($zones),
                'default' => $zones->stored()['default'],
            ],
            'jobs' => self::jobs($jobs),
            'site' => self::site(),
            'layout_pending' => array_values((array) State::get(DocumentEvents::STATE_LAYOUT_PENDING, [])),
            'queue' => self::queue(),
            'fake_api' => Config::fakeApi(),
            'rules' => self::rules(new RuleSync(null, $zones, null, null, $tokens)),
            'doctor' => self::doctor(Actions::may(Actions::MANAGE)),
            'analytics' => self::analytics($zones),
            'turnstile' => self::turnstile(new TurnstileKeys()),
            'security' => self::security($zones, Actions::may(Actions::MANAGE), $tokens),
            'redirects' => self::redirects(new RedirectSync(null, $zones, null, $tokens), Actions::may(Actions::MANAGE)),
        ];
    }

    /**
     * What is still missing to talk to Cloudflare, and what each token permission gives.
     *
     * @return array{token: bool, zone: bool, permissions: list<array<string, mixed>>, links: array{minimal: string, full: string}}
     */
    public static function setup(TokenStore $tokens, ZoneMap $zones): array
    {
        $permissions = TokenPermissions::table((new TokenCheck($tokens, $zones))->cached());

        return [
            'token' => $tokens->has() || Config::fakeApi(),
            'zone' => $zones->zoneIds() !== [],
            // Sites no zone serves while others have one (another domain of a multisite).
            'unzoned' => array_values(array_map(
                static fn ($entry) => $entry['hosts'][0] ?? $entry['key'],
                array_filter($zones->entries(), static fn ($entry) => $entry['zone_id'] === '')
            )),
            'permissions' => $permissions,
            'missing' => TokenPermissions::missing($permissions),
            'edit' => TokenPermissions::TOKENS,
            'links' => [
                'minimal' => TokenPermissions::link(TokenPermissions::MINIMAL),
                'full' => TokenPermissions::link(TokenPermissions::FULL),
            ],
        ];
    }

    /**
     * The Security tab from local state only: suggestions, active IP rules with their expiry, the
     * WAF templates (settings, preview, what was applied), the panic and the switch snapshot.
     *
     * @return array<string, mixed>
     */
    public static function security(ZoneMap $zones, bool $mayManage, ?TokenStore $tokens = null): array
    {
        $settings = WafTemplates::settings();

        try {
            $plans = (new WafTemplates(null, $zones, null, $tokens))->preview();
        } catch (\Throwable) {
            $plans = [];
        }

        $applied = WafTemplates::state();
        $waf = [];

        foreach ($plans as $plan) {
            $state = $applied[$plan['zone']] ?? null;
            $waf[] = $plan + [
                'applied_at' => is_array($state) ? ($state['applied_at'] ?? null) : null,
                'current' => is_array($state) && ($state['hash'] ?? null) === $plan['hash'],
                'error' => is_array($state) ? ($state['error'] ?? null) : null,
                'foreign_ratelimit' => is_array($state) ? (int) ($state['foreign_ratelimit'] ?? 0) : 0,
                'live' => is_array($state) && ($state['refs'] ?? []) !== [],
            ];
        }

        $panic = [];

        foreach (Panic::state() as $id => $entry) {
            $panic[] = [
                'zone' => (string) $id,
                'level' => (string) $entry['level'],
                'previous' => (string) $entry['previous'],
                'until' => date('Y-m-d H:i', (int) ($entry['until'] ?? 0)),
                'by' => (string) ($entry['by'] ?? ''),
                'error' => $entry['error'] ?? null,
            ];
        }

        try {
            $suggestions = Suggestions::list();
        } catch (\Throwable) {
            $suggestions = [];
        }

        return [
            'may_manage' => $mayManage,
            'auto_respond' => Config::autoRespond(),
            'suggestions' => $suggestions,
            'ip_actions' => self::ipActions(),
            'waf' => [
                'settings' => $settings,
                'zones' => $waf,
                'covers_visitor' => WafTemplates::coversVisitor($settings, $_SERVER),
                'probes' => WafTemplates::PROBES,
                'login_rate' => Config::loginRate() + ['path' => WafTemplates::loginPath()],
            ],
            'panic' => [
                'zones' => $panic,
                'hours' => Config::panicHours(),
                'max_hours' => Config::panicMaxHours(),
                'levels' => Panic::LEVELS,
            ],
            'toggles' => Toggles::report(),
        ];
    }

    /**
     * The Redirects tab from local data only (the package list, sSeo, weblinks, stored state) and
     * aAnalytics' 404 report when its binding is there. No Cloudflare call.
     *
     * @return array<string, mixed>
     */
    public static function redirects(RedirectSync $sync, bool $mayManage): array
    {
        try {
            $built = $sync->build();
        } catch (\Throwable) {
            $built = ['plans' => [], 'skipped' => [], 'sseo' => false];
        }

        $state = RedirectSync::state();
        $zones = [];

        foreach ($built['plans'] as $plan) {
            $applied = $state[$plan['zone']] ?? null;
            $zones[] = [
                'zone' => $plan['zone'],
                'items' => array_map(static fn ($i) => array_diff_key($i, ['rule' => true]), $plan['items']),
                'over' => array_map(static fn ($i) => array_diff_key($i, ['rule' => true]), $plan['over']),
                'rules' => $plan['rules'],
                'limit' => $plan['limit'],
                'foreign' => $plan['foreign'],
                'applied_at' => is_array($applied) ? ($applied['applied_at'] ?? null) : null,
                'live' => is_array($applied) ? (int) ($applied['live'] ?? 0) : 0,
                'current' => is_array($applied) && ($applied['hash'] ?? null) === $plan['hash'],
                'error' => is_array($applied) ? ($applied['error'] ?? null) : null,
            ];
        }

        $suggestions = ['available' => false, 'items' => []];

        try {
            if (NotFoundSuggestions::available()) {
                $suggestions = ['available' => true, 'items' => (new NotFoundSuggestions())->list()];
            }
        } catch (\Throwable) {
        }

        return [
            'may_manage' => $mayManage,
            'zones' => $zones,
            'skipped' => $built['skipped'],
            'sseo' => $built['sseo'],
            'list' => RedirectList::all(),
            'weblinks' => Config::redirectsWeblinks(),
            'log_moves' => Config::redirectsLogMoves(),
            'suggestions' => $suggestions,
            'days' => Config::redirectsSuggestionDays(),
        ];
    }

    /**
     * Active IP rules (not lifted), one row per address with its zones, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function ipActions(int $limit = 200): array
    {
        try {
            $rows = DB::table(IpActions::TABLE)->whereNull('lifted_at')->orderByDesc('id')->limit($limit)->get();
        } catch (\Throwable) {
            return [];
        }

        $out = [];

        foreach ($rows as $row) {
            $ip = (string) $row->ip;
            $out[$ip] ??= [
                'ip' => $ip,
                'mode' => (string) $row->mode,
                'source' => (string) $row->source,
                'note' => (string) ($row->note ?? ''),
                'created_at' => (string) $row->created_at,
                'expires_at' => $row->expires_at !== null ? (string) $row->expires_at : null,
                'zones' => [],
                'pending' => false,
            ];
            $out[$ip]['zones'][] = (string) ($row->zone_id ?? '');
            $out[$ip]['pending'] = $out[$ip]['pending'] || $row->cf_rule_id === null;
        }

        return array_values($out);
    }

    /**
     * Turnstile state for the Security tab. The site key is public (it is in every widget); the
     * secret is never shown.
     *
     * @return array<string, mixed>
     */
    public static function turnstile(TurnstileKeys $keys): array
    {
        $source = $keys->source();
        $on = (new Turnstile($keys))->enabled();

        try {
            $captcha = (string) evo()->getConfig('use_captcha') === '1';
        } catch (\Throwable) {
            $captcha = false;
        }

        return [
            'enabled' => $on,
            'switched_off' => !Config::turnstileEnabled(),
            'source' => $source,
            'site_key' => (string) $keys->siteKey(),
            'file' => $keys->file(),
            'shadowed' => in_array($source, ['env', 'test'], true),
            'captcha' => $on && $captcha,
            'forms' => ['asocial' => Config::turnstileForm('asocial'), 'scommerce' => Config::turnstileForm('scommerce')],
        ];
    }

    /**
     * Sites with their effective zone, plus `explicit`: the id written for that site ('' = it
     * inherits the default).
     *
     * @return list<array{key: string, hosts: list<string>, zone_id: string, explicit: string}>
     */
    public static function zoneEntries(ZoneMap $zones): array
    {
        $explicit = $zones->stored()['zones'];

        return array_map(
            static fn (array $entry) => $entry + ['explicit' => $explicit[$entry['key']] ?? ''],
            $zones->entries()
        );
    }

    /** @return array<string, mixed> */
    public static function token(TokenStore $tokens): array
    {
        $source = $tokens->source();

        return [
            'configured' => $source !== null,
            'masked' => $tokens->masked(),
            'source' => $source,
            'file' => $tokens->file(),
            // A token in .env wins over the file: a save from the page would change nothing.
            'shadowed' => $source === 'env',
        ];
    }

    /**
     * @param array<string, mixed>|null $check
     * @return array<string, mixed>|null
     */
    public static function check(?array $check): ?array
    {
        if ($check === null) {
            return null;
        }

        return [
            'ok' => (bool) ($check['ok'] ?? false),
            'status' => (string) ($check['status'] ?? ''),
            'error' => isset($check['error']) ? (string) $check['error'] : null,
            'expires_on' => $check['expires_on'] ?? null,
            'permissions' => (array) ($check['permissions'] ?? []),
            'features' => (array) ($check['features'] ?? []),
            'checked_at' => (int) ($check['checked_at'] ?? 0),
        ];
    }

    /**
     * The latest journal rows. An escalated purge is `done` with a note in `cf_error`: shown as
     * a note, not an error.
     *
     * @return list<array<string, mixed>>
     */
    public static function jobs(int $limit = 20): array
    {
        try {
            $rows = DB::table(Purger::TABLE)->orderByDesc('id')->limit(max(1, min(200, $limit)))->get();
        } catch (\Throwable) {
            return [];
        }

        return $rows->map(static function ($row): array {
            $urls = array_values(array_filter((array) json_decode((string) $row->urls, true), 'is_string'));
            $prefixes = array_values(array_filter((array) json_decode((string) ($row->prefixes ?? ''), true), 'is_string'));
            $message = $row->cf_error !== null && $row->cf_error !== '' ? (string) $row->cf_error : null;
            $done = (string) $row->status === 'done';

            return [
                'id' => (int) $row->id,
                'created_at' => (string) $row->created_at,
                'finished_at' => (string) ($row->finished_at ?? ''),
                'host' => (string) $row->host,
                'reason' => (string) $row->reason,
                'everything' => (bool) $row->everything,
                'url_count' => count($urls),
                'urls' => array_slice($urls, 0, 10),
                'prefix_count' => count($prefixes),
                'prefixes' => array_slice($prefixes, 0, 10),
                'status' => (string) $row->status,
                'attempts' => (int) $row->attempts,
                'note' => $done ? $message : null,
                'error' => $done ? null : $message,
            ];
        })->all();
    }

    /**
     * The Rules tab: per zone the rule as it would be sent, whether it is applied and current,
     * and where each exclusion comes from. No API call.
     *
     * @return array<string, mixed>
     */
    public static function rules(RuleSync $sync): array
    {
        $state = RuleSync::state();
        $zones = [];

        try {
            $plans = $sync->preview();
            $suggestions = $sync->registry()->suggestions();
            $uncached = Config::rulesUncachedHeader() ? $sync->registry()->uncachedPages() : [];
        } catch (\Throwable) {
            $plans = [];
            $suggestions = [];
            $uncached = [];
        }

        foreach (self::scanned() as $item) {
            $suggestions[] = $item;
        }

        $uncachedPaths = array_flip(array_column($uncached, 'path'));

        foreach ($plans as $plan) {
            $applied = $state[$plan['zone']] ?? null;
            $parts = self::ruleParts($plan, $suggestions);
            $parts['listed'] = count($parts['cached']);
            // The response rule keeps these out whatever the request rule lists: shown once, under their own heading.
            $parts['cached'] = array_values(array_filter($parts['cached'], static fn (array $row) => $row['kind'] !== 'paths' || !isset($uncachedPaths[$row['value']])));
            $zones[] = [
                'zone' => $plan['zone'],
                'hosts' => $plan['hosts'],
                'expression' => $plan['expression'],
                'length' => $plan['length'],
                'max_length' => $plan['max_length'],
                'too_long' => $plan['too_long'],
                'mode' => $plan['mode'],
                'uncached_pages' => $uncached,
                'uncached_rule' => is_array($applied) && ($applied['uncached'] ?? false) === true,
                'alternative' => $plan['alternative'],
                'page_owners' => $plan['page_owners'] ?? [],
                'rules' => $plan['rules'],
                'sources' => $plan['sources'],
                'active' => is_array($applied) && ($applied['active'] ?? false) === true,
                'applied_at' => is_array($applied) ? ($applied['applied_at'] ?? null) : null,
                'current' => is_array($applied) && ($applied['hash'] ?? null) === $plan['hash'],
            ] + $parts;
        }

        return [
            'zones' => $zones,
            'user' => BypassRegistry::user(),
            'edge_ttl' => Config::rulesEdgeTtl(),
            'marketing' => Config::rulesBypassMarketing(),
            'uncached_header' => Config::rulesUncachedHeader(),
            'static' => Config::rulesStatic()['enabled'],
        ];
    }

    /**
     * The rule as two lists a person can act on: what Cloudflare caches and what it does not, one
     * row per part. `op` is what the row's button does (`cache` / `exclude`); `in_rule` says
     * whether the click takes a part out of the expression (X) or adds one (+).
     *
     * @param array<string, mixed> $plan
     * @param list<array{path: string, id?: int, title?: string, reason: string}> $suggestions
     * @return array{cached: list<array<string, mixed>>, not_cached: list<array<string, mixed>>, suggested: list<array<string, mixed>>, removed: list<array<string, mixed>>}
     */
    public static function ruleParts(array $plan, array $suggestions): array
    {
        $listing = $plan['mode'] === PathPlan::ALLOW;
        $origin = [];

        foreach ($plan['sources'] as $name => $entries) {
            foreach (BypassRegistry::KINDS as $kind) {
                foreach ($entries[$kind] ?? [] as $value) {
                    $origin[$kind][$value][] = (string) $name;
                }
            }
        }

        $row = static fn (string $kind, string $value, string $op, bool $inRule, array $extra = []) => [
            'kind' => $kind,
            'value' => $value,
            'op' => $op,
            'in_rule' => $inRule,
            'sources' => $origin[$kind][$value] ?? [],
            'locked' => $op === 'cache' && BypassRegistry::locked($kind, $value),
        ] + $extra;

        $notCached = [];

        foreach (BypassRegistry::KINDS as $kind) {
            foreach ($plan['bypass'][$kind] as $value) {
                // A listing rule names no excluded path: those only keep pages off the list.
                $notCached[] = $row($kind, $value, 'cache', $kind !== 'paths' || !$listing);
            }
        }

        $cached = [];

        // Kept paths that were excluded already show as removed parts.
        foreach ($listing ? ($plan['allow'] ?? []) : array_diff($plan['keep'], $plan['removed']['paths']) as $path) {
            $cached[] = $row('paths', $path, 'exclude', true, ['kept' => in_array($path, $plan['keep'], true)]);
        }

        $removed = [];

        foreach (BypassRegistry::KINDS as $kind) {
            foreach ($plan['removed'][$kind] as $value) {
                $removed[] = $row($kind, $value, 'exclude', $kind !== 'paths' || !$listing);
            }
        }

        $suggested = [];
        $seen = [];

        foreach ($suggestions as $item) {
            $path = $item['path'];

            if (isset($seen[$path])) {
                continue;
            }

            $seen[$path] = true;
            $status = PathPlan::status($plan, $path);

            if ($status['cached']) {
                $suggested[] = $row('paths', $path, 'exclude', $listing, ['title' => $item['title'] ?? '', 'id' => $item['id'] ?? 0, 'reason' => $item['reason']]);
            }
        }

        return ['cached' => $cached, 'not_cached' => $notCached, 'suggested' => $suggested, 'removed' => $removed];
    }

    /**
     * Documents the last template scan found unsafe to edge-cache, as suggestions.
     *
     * @return list<array{path: string, id: int, title: string, reason: string}>
     */
    private static function scanned(): array
    {
        $scan = State::get(self::TEMPLATE_SCAN);
        $out = [];
        $documents = [];

        // Grouped scans carry a sample per snippet; a scan stored before the grouping lists documents.
        foreach (is_array($scan['documents'] ?? null) ? $scan['documents'] : [] as $entry) {
            $documents = [...$documents, ...(is_array($entry) && is_array($entry['sample'] ?? null) ? $entry['sample'] : [$entry])];
        }

        foreach ($documents as $document) {
            $url = is_array($document) ? ($document['url'] ?? null) : null;
            $path = is_string($url) ? BypassRegistry::normalize('paths', (string) parse_url($url, PHP_URL_PATH)) : null;

            // A page calling two flagged snippets is in both samples.
            if ($path !== null && !isset($out[$path])) {
                $out[$path] = ['path' => $path, 'id' => (int) ($document['id'] ?? 0), 'title' => (string) ($document['title'] ?? ''), 'reason' => 'doctor'];
            }
        }

        return array_values($out);
    }

    /**
     * The Doctor tab from stored results plus the local origin checks (no API or network call).
     *
     * @return array<string, mixed>
     */
    public static function doctor(bool $mayManage): array
    {
        try {
            $local = OriginCheck::make()->local();
        } catch (\Throwable) {
            $local = [];
        }

        $scan = State::get(self::TEMPLATE_SCAN);
        $network = OriginCheck::stored();
        $snippets = [];

        // Findings name the server snippet that addresses them; generated text only, nothing applied.
        foreach ([...$local, ...($network['items'] ?? [])] as $item) {
            $kind = is_array($item) ? ($item['snippet'] ?? null) : null;

            if (is_string($kind) && in_array($kind, Snippets::KINDS, true) && !isset($snippets[$kind])) {
                try {
                    $snippets[$kind] = Snippets::render($kind);
                } catch (\Throwable) {
                }
            }
        }

        return [
            'zones' => ZoneDoctor::report($mayManage),
            'origin' => $local,
            'network' => $network,
            'templates' => is_array($scan) ? $scan : null,
            'snippets' => $snippets,
            // Template and document editors, linked from the scan (manager actions 16 and 27).
            'manager' => Paths::managerUri() . '/index.php',
        ];
    }

    /**
     * The Analytics tab from the stored GraphQL figures (no API call): totals per period summed
     * over the mapped zones, the daily series with purges as annotations, the cache hit ratio by
     * path group and, when aAnalytics is bound, human pageviews against edge page views.
     *
     * @return array<string, mixed>
     */
    public static function analytics(ZoneMap $zones, ?int $now = null): array
    {
        $now ??= time();
        $stored = GraphQl::stored();
        $entries = [];

        foreach ($zones->zoneIds() as $id) {
            $entry = is_array($stored[$id] ?? null) ? $stored[$id] : [];
            $entries[] = [
                'zone' => $id,
                'fetched_at' => isset($entry['fetched_at']) ? date('Y-m-d H:i', (int) $entry['fetched_at']) : null,
                'error' => isset($entry['error']) ? (string) $entry['error'] : null,
                'denied' => ($entry['denied'] ?? false) === true,
                'periods' => is_array($entry['periods'] ?? null) ? $entry['periods'] : [],
                'daily' => is_array($entry['daily'] ?? null) ? $entry['daily'] : [],
                'groups' => is_array($entry['groups'] ?? null) ? $entry['groups'] : null,
            ];
        }

        $withData = array_values(array_filter($entries, static fn ($e) => $e['periods'] !== []));
        $periods = [];

        foreach (array_keys(GraphQl::PERIODS) as $period) {
            $periods[$period] = GraphQl::sum(array_map(static fn ($e) => $e['periods'][$period] ?? [], $withData));
        }

        return [
            'zones' => $entries,
            'has_data' => $withData !== [],
            'periods' => $periods,
            'daily' => self::daily($withData, self::purgesByDay($now)),
            'groups' => self::groups($withData),
            'comparison' => self::comparison($periods, $now),
            'rum' => ['zones' => WebAnalytics::stored(), 'vitals' => WebAnalytics::aAnalyticsCollectsVitals()],
        ];
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, array{count: int, everything: bool}> $purges
     * @return list<array<string, mixed>>
     */
    private static function daily(array $entries, array $purges): array
    {
        $days = [];

        foreach ($entries as $entry) {
            foreach ($entry['daily'] as $row) {
                $days[(string) ($row['date'] ?? '')][] = $row;
            }
        }

        unset($days['']);
        ksort($days);
        $max = 0;
        $out = [];

        foreach ($days as $date => $rows) {
            $sum = GraphQl::sum($rows);
            $max = max($max, $sum['requests']);
            $out[] = ['date' => $date, 'purges' => $purges[$date] ?? null] + $sum;
        }

        foreach ($out as $i => $day) {
            $out[$i]['width'] = $max > 0 ? round($day['requests'] / $max * 100, 1) : 0;
        }

        return $out;
    }

    /** @return array<string, array{count: int, everything: bool}> date => purges sent that day */
    private static function purgesByDay(int $now): array
    {
        try {
            $rows = DB::table(Purger::TABLE)
                ->where('status', 'done')
                ->where('created_at', '>=', date('Y-m-d 00:00:00', $now - 30 * 86400))
                ->get(['created_at', 'everything']);
        } catch (\Throwable) {
            return [];
        }

        $days = [];

        foreach ($rows as $row) {
            $date = substr((string) $row->created_at, 0, 10);
            $days[$date] ??= ['count' => 0, 'everything' => false];
            $days[$date]['count']++;
            $days[$date]['everything'] = $days[$date]['everything'] || (bool) $row->everything;
        }

        return $days;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return array{items: array<string, array<string, mixed>>, error: ?string, rows: int}|null
     */
    private static function groups(array $entries): ?array
    {
        $items = array_fill_keys(PathGroups::GROUPS, ['requests' => 0, 'cached' => 0, 'ratio' => null]);
        $found = false;
        $error = null;
        $rows = 0;

        foreach ($entries as $entry) {
            $groups = $entry['groups'];

            if ($groups === null) {
                continue;
            }

            $error ??= $groups['error'] ?? null;
            $rows += (int) ($groups['rows'] ?? 0);

            foreach ((array) ($groups['items'] ?? []) as $name => $group) {
                if (isset($items[$name])) {
                    $found = true;
                    $items[$name]['requests'] += (int) ($group['requests'] ?? 0);
                    $items[$name]['cached'] += (int) ($group['cached'] ?? 0);
                }
            }
        }

        if (!$found && $error === null) {
            return null;
        }

        foreach ($items as $name => $group) {
            $items[$name]['ratio'] = $group['requests'] > 0 ? round($group['cached'] / $group['requests'], 4) : null;
        }

        return ['items' => $items, 'error' => $error, 'rows' => $rows];
    }

    /**
     * Human pageviews (aAnalytics) against edge page views and requests; null without the binding.
     *
     * @param array<string, array<string, mixed>> $periods
     * @return array<string, array<string, mixed>>|null
     */
    private static function comparison(array $periods, int $now): ?array
    {
        if (!Signals::available()) {
            return null;
        }

        // aAnalytics counts whole local days, every day the range touches: ask for the period's
        // number of days ending today (now - N days would add a day, 24h would count two).
        $to = (new \DateTimeImmutable('now', new \DateTimeZone(date_default_timezone_get())))->setTimestamp($now);
        $today = $to->setTime(0, 0);
        $out = [];

        foreach (GraphQl::PERIODS as $period => $days) {
            $human = Signals::humanPageviews($today->modify('-' . ($days - 1) . ' days'), $to, null);
            $views = (int) ($periods[$period]['page_views'] ?? 0);
            $out[$period] = [
                'human' => $human,
                'page_views' => $views,
                'requests' => (int) ($periods[$period]['requests'] ?? 0),
                'bot_share' => $human !== null && $views > 0 ? round(max(0, 1 - $human / $views), 4) : null,
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function site(): array
    {
        try {
            return WhatSiteSees::current();
        } catch (\Throwable) {
            return [];
        }
    }

    /** @return array<string, mixed> */
    private static function queue(): array
    {
        try {
            $status = Dispatcher::status();

            return ['driver' => $status['driver'] ?? null, 'error' => $status['error'] ?? null];
        } catch (\Throwable) {
            return ['driver' => null, 'error' => null];
        }
    }
}
