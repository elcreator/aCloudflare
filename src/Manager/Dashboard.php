<?php

namespace Elcreator\aCloudflare\Manager;

use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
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
            'permissions' => TokenCheck::PERMISSIONS,
            'features' => TokenCheck::FEATURES,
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
            'can_save' => $tokens->file() !== '',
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
        } catch (\Throwable) {
            $plans = [];
        }

        foreach ($plans as $plan) {
            $applied = $state[$plan['zone']] ?? null;
            $zones[] = [
                'zone' => $plan['zone'],
                'hosts' => $plan['hosts'],
                'expression' => $plan['expression'],
                'length' => $plan['length'],
                'rules' => $plan['rules'],
                'sources' => $plan['sources'],
                'active' => is_array($applied) && ($applied['active'] ?? false) === true,
                'applied_at' => is_array($applied) ? ($applied['applied_at'] ?? null) : null,
                'current' => is_array($applied) && ($applied['hash'] ?? null) === $plan['hash'],
            ];
        }

        return [
            'zones' => $zones,
            'user' => BypassRegistry::user(),
            'edge_ttl' => Config::rulesEdgeTtl(),
            'marketing' => Config::rulesBypassMarketing(),
            'static' => Config::rulesStatic()['enabled'],
        ];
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

        return [
            'zones' => ZoneDoctor::report($mayManage),
            'origin' => $local,
            'network' => OriginCheck::stored(),
            'templates' => is_array($scan) ? $scan : null,
        ];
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
