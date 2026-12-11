<?php

namespace Elcreator\aCloudflare\Analytics;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Edge\Signals;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * Cloudflare Web Analytics (RUM) for a zone: automatic beacon injection on proxied sites.
 *
 * The API is account-level (`accounts/<id>/rum/site_info`), outside the zone permissions the token
 * check probes, so nothing is probed: a toggle is attempted on click and an auth refusal is
 * remembered as `read_only` (like the settings doctor). The account comes from `GET zones/<id>`.
 *
 * UNVERIFIED against live Cloudflare: the list endpoint (`rum/site_info/list`), the item shape
 * (`site_tag`, `auto_install`, `ruleset.zone_tag`), that PUT with `auto_install: false` stops the
 * injection, and the permission (docs name "Account Settings Write").
 */
final class WebAnalytics
{
    public const STATE = 'web_analytics';

    private ?Client $client;

    public function __construct(?Client $client = null, private ?ZoneMap $zones = null, private ?TokenStore $tokens = null)
    {
        $this->client = $client;
    }

    /**
     * Turn automatic injection on or off for a mapped zone.
     *
     * @return array{zone: string, status: string, enabled: ?bool, error: ?string} status enabled|disabled|read_only|failed
     * @throws \InvalidArgumentException 'zone' when the zone is not mapped
     */
    public function toggle(string $zone, bool $on): array
    {
        if (!in_array($zone, ($this->zones ??= new ZoneMap())->zoneIds(), true)) {
            throw new \InvalidArgumentException('zone');
        }

        $client = $this->client ??= Client::make($this->tokens);
        $previous = self::stored()[$zone] ?? [];
        $entry = ['enabled' => $previous['enabled'] ?? null, 'site_tag' => $previous['site_tag'] ?? null, 'read_only' => false, 'error' => null, 'changed_at' => date(DATE_ATOM)];

        try {
            $zoneInfo = $client->get('zones/' . $zone)->result;
            $account = is_array($zoneInfo) ? (string) ($zoneInfo['account']['id'] ?? '') : '';

            if ($account === '') {
                throw new ApiException('zone answer names no account', 0);
            }

            $site = $this->findSite($client, $account, $zone);

            if ($site === null) {
                if ($on) {
                    $created = $client->post('accounts/' . $account . '/rum/site_info', ['zone_tag' => $zone, 'auto_install' => true])->result;
                    $entry['site_tag'] = is_array($created) ? ($created['site_tag'] ?? null) : null;
                }
            } else {
                $entry['site_tag'] = (string) $site['site_tag'];
                $client->put('accounts/' . $account . '/rum/site_info/' . rawurlencode((string) $site['site_tag']), ['zone_tag' => $zone, 'auto_install' => $on]);
            }

            $entry['enabled'] = $on;
            $status = $on ? 'enabled' : 'disabled';
        } catch (ApiException $e) {
            $entry['read_only'] = $e->isAuthError();
            $entry['error'] = $e->getMessage();
            $status = $entry['read_only'] ? 'read_only' : 'failed';
        }

        $this->store($zone, $entry);

        return ['zone' => $zone, 'status' => $status, 'enabled' => $entry['enabled'], 'error' => $entry['error']];
    }

    /** @return array<string, array<string, mixed>> zone id => last known state */
    public static function stored(): array
    {
        $state = State::get(self::STATE);

        return is_array($state) && is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /** aAnalytics collects Core Web Vitals itself: two beacons would measure every page twice. */
    public static function aAnalyticsCollectsVitals(): bool
    {
        return Signals::vitalsSummary() !== null;
    }

    /** @return array<string, mixed>|null */
    private function findSite(Client $client, string $account, string $zone): ?array
    {
        $result = $client->get('accounts/' . $account . '/rum/site_info/list', ['per_page' => 100])->result;

        foreach (is_array($result) ? $result : [] as $site) {
            if (is_array($site) && ($site['ruleset']['zone_tag'] ?? $site['zone_tag'] ?? null) === $zone && !empty($site['site_tag'])) {
                return $site;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $entry */
    private function store(string $zone, array $entry): void
    {
        try {
            $zones = self::stored();
            $zones[$zone] = $entry;
            State::put(self::STATE, ['zones' => $zones]);
        } catch (\Throwable) {
        }
    }
}
