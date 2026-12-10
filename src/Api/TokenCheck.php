<?php

namespace Elcreator\aCloudflare\Api;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * Verifies the token and finds out which features it can serve.
 *
 * `GET /user/tokens/verify` says whether the token is active; it says nothing about permissions,
 * so each permission gets a probe. Probes never change anything: reads, plus one purge with an
 * empty file list, which Cloudflare rejects as invalid. A probe answered with an auth refusal
 * (401/403, codes 9109/10000...) means the permission is missing; success, or the refusal the
 * probe expects (400 for the empty purge, 404 for a missing ruleset entrypoint), means granted,
 * since Cloudflare authorizes before validating; anything else (wrong zone id, outage, rate
 * limit) leaves it unknown (null). Inconclusive results are not cached.
 *
 * Zone-level probes run on every mapped zone (tokens can be scoped per zone); a permission counts
 * as granted only when every zone grants it. The result is cached in `acf_state` with a short
 * fingerprint of the token, so a new token is checked afresh.
 */
final class TokenCheck
{
    public const STATE_KEY = 'token_check';

    /** Permission => its name in Cloudflare's token editor. All are zone-level. */
    public const PERMISSIONS = [
        'zone_read' => 'Zone Read',
        'cache_purge' => 'Cache Purge',
        'cache_rules' => 'Cache Rules',
        'zone_settings' => 'Zone Settings',
        'waf' => 'Zone WAF',
        'firewall_services' => 'Firewall Services',
        'analytics' => 'Analytics',
        'single_redirect' => 'Single Redirect',
    ];

    /**
     * The HTTP status of a refusal that still proves the permission, per probe. Codes in
     * NOT_PROOF never do: a wrong zone id (7003) or an unknown route (7000) proves nothing.
     */
    private const EXPECTED_REFUSALS = [
        'cache_purge' => 400,
        'cache_rules' => 404,
        'waf' => 404,
        'single_redirect' => 404,
    ];

    private const NOT_PROOF = [7000, 7003];

    /** Feature => permissions it needs. */
    public const FEATURES = [
        'zones' => ['zone_read'],
        'purge' => ['cache_purge'],
        'cache_rules' => ['cache_rules'],
        'settings_doctor' => ['zone_settings'],
        'waf' => ['waf'],
        'ip_actions' => ['firewall_services'],
        'analytics' => ['analytics'],
        'redirects' => ['single_redirect'],
    ];

    private ?Client $client;

    public function __construct(
        private ?TokenStore $tokens = null,
        private ?ZoneMap $zones = null,
        ?Client $client = null,
    ) {
        $this->tokens ??= new TokenStore();
        $this->zones ??= new ZoneMap();
        $this->client = $client;
    }

    /**
     * The cached result when it is fresh and for the current token, else a new check. It holds
     * no part of the token (not even the masked form): show `TokenStore::masked()` live.
     *
     * @return array<string, mixed>
     */
    public function status(bool $refresh = false): array
    {
        if (!$refresh) {
            $cached = $this->cached();

            if ($cached !== null) {
                return $cached;
            }
        }

        return $this->run();
    }

    /** @return array<string, mixed>|null */
    public function cached(): ?array
    {
        $cached = State::get(self::STATE_KEY);

        if (!is_array($cached) || ($cached['fingerprint'] ?? null) !== $this->tokens->fingerprint()) {
            return null;
        }

        if (time() - (int) ($cached['checked_at'] ?? 0) > Config::tokenCheckTtl()) {
            return null;
        }

        return $cached;
    }

    public function forget(): void
    {
        State::forget(self::STATE_KEY);
    }

    /**
     * Verify and probe now, and cache the result.
     *
     * @return array<string, mixed>
     */
    public function run(): array
    {
        $result = $this->check();
        $result['fingerprint'] = $this->tokens->fingerprint();
        $result['checked_at'] = time();

        // An outage or rate limit must not switch features off for a whole TTL.
        $inconclusive = $result['status'] === 'unreachable'
            || ($result['ok'] && in_array(null, $result['permissions'], true));

        try {
            $inconclusive ? $this->forget() : State::put(self::STATE_KEY, $result);
        } catch (\Throwable) {
            // No acf_state yet (not migrated): the result is still returned.
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function check(): array
    {
        $result = [
            'ok' => false,
            'source' => $this->tokens->source(),
            'status' => '',
            'expires_on' => null,
            'error' => null,
            'error_code' => null,
            'zones' => [],
            'permissions' => array_fill_keys(array_keys(self::PERMISSIONS), null),
            'features' => array_fill_keys(array_keys(self::FEATURES), false),
        ];

        if (!$this->tokens->has() && !Config::fakeApi()) {
            $result['status'] = 'missing';

            return $result;
        }

        $client = $this->client ??= Client::make($this->tokens);

        try {
            $verify = $client->get('user/tokens/verify');
            $info = is_array($verify->result) ? $verify->result : [];
            $result['status'] = (string) ($info['status'] ?? '');
            $result['expires_on'] = $info['expires_on'] ?? null;
        } catch (ApiException $e) {
            $result['status'] = $e->isAuthError() ? 'invalid' : 'unreachable';
            $result['error'] = $e->getMessage();
            $result['error_code'] = $e->getCode();

            return $result;
        }

        if ($result['status'] !== 'active') {
            return $result;
        }

        $result['ok'] = true;
        $zoneIds = $this->zones->zoneIds();

        if ($zoneIds === []) {
            $zoneIds = $this->discoverZone($client);
        }

        $perZone = [];

        foreach ($zoneIds as $zone) {
            foreach (array_keys(self::PERMISSIONS) as $permission) {
                $perZone[$zone][$permission] = $this->probe($client, $permission, $zone);
            }
        }

        $result['zones'] = $perZone;
        $result['permissions'] = self::combine($perZone);
        $result['features'] = self::features($result['permissions']);

        return $result;
    }

    /**
     * No zone mapped yet: the first zone the token can list, so the probes have a target.
     *
     * @return list<string>
     */
    private function discoverZone(Client $client): array
    {
        try {
            $list = $client->get('zones', ['per_page' => 1], false)->result;
            $id = is_array($list) ? (string) ($list[0]['id'] ?? '') : '';

            return $id !== '' ? [$id] : [];
        } catch (ApiException) {
            return [];
        }
    }

    private function probe(Client $client, string $permission, string $zone): ?bool
    {
        try {
            match ($permission) {
                'zone_read' => $client->get('zones/' . $zone, [], false),
                'cache_purge' => $client->post('zones/' . $zone . '/purge_cache', ['files' => []], false),
                'cache_rules' => $client->get('zones/' . $zone . '/rulesets/phases/http_request_cache_settings/entrypoint', [], false),
                'zone_settings' => $client->get('zones/' . $zone . '/settings/ssl', [], false),
                'waf' => $client->get('zones/' . $zone . '/rulesets/phases/http_request_firewall_custom/entrypoint', [], false),
                'firewall_services' => $client->get('zones/' . $zone . '/firewall/access_rules/rules', ['per_page' => 1], false),
                'single_redirect' => $client->get('zones/' . $zone . '/rulesets/phases/http_request_dynamic_redirect/entrypoint', [], false),
                'analytics' => null,
            };

            if ($permission === 'analytics') {
                $data = $client->graphql(
                    'query($zone: String!) { viewer { zones(filter: {zoneTag: $zone}) { zoneTag } } }',
                    ['zone' => $zone],
                    false
                );

                // An unknown zone answers with an empty list: that proves nothing.
                return !empty($data['viewer']['zones']) ? true : null;
            }

            return true;
        } catch (ApiException $e) {
            if ($e->isAuthError()) {
                return false;
            }

            if ($e->isTransient()) {
                Client::log($e);

                return null;
            }

            $expected = self::EXPECTED_REFUSALS[$permission] ?? null;

            return $expected === $e->httpStatus && !in_array($e->getCode(), self::NOT_PROOF, true) ? true : null;
        }
    }

    /**
     * Across zones: false if any zone refuses, null if any is unknown, else true.
     *
     * @param array<string, array<string, ?bool>> $perZone
     * @return array<string, ?bool>
     */
    public static function combine(array $perZone): array
    {
        $combined = [];

        foreach (array_keys(self::PERMISSIONS) as $permission) {
            $values = [];

            foreach ($perZone as $permissions) {
                $values[] = $permissions[$permission] ?? null;
            }

            $combined[$permission] = match (true) {
                $values === [] => null,
                in_array(false, $values, true) => false,
                in_array(null, $values, true) => null,
                default => true,
            };
        }

        return $combined;
    }

    /**
     * @param array<string, ?bool> $permissions
     * @return array<string, bool>
     */
    public static function features(array $permissions): array
    {
        $features = [];

        foreach (self::FEATURES as $feature => $needs) {
            $features[$feature] = array_reduce($needs, static fn ($ok, $p) => $ok && ($permissions[$p] ?? null) === true, true);
        }

        return $features;
    }
}
