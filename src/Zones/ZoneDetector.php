<?php

namespace Elcreator\aCloudflare\Zones;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\TokenStore;

/**
 * Fills the zone map from the zones the token can list, so nobody has to copy ids by hand.
 *
 * Only sites without an id of their own are touched: an id typed by a person stays. A site that
 * inherits the default zone keeps it unless the token sees that zone and it serves another
 * domain (several domains of one sMultisite install sit in different zones): then it gets the
 * zone that serves it, or is reported. A zone serves a host when its name is the host or a parent domain of it;
 * the longest name wins. Needs Zone -> Zone -> Read. Called from a click, never on render.
 */
final class ZoneDetector
{
    private const PER_PAGE = 50;

    /** A token meant for this site sees a few zones; an account-wide one is still bounded. */
    private const MAX_PAGES = 20;

    public function __construct(
        private ZoneMap $zones,
        private TokenStore $tokens,
        private ?Client $client = null,
    ) {
    }

    /**
     * `status`: nothing (every site has a zone that serves it), no_token, denied (no Zone Read, or a bad token),
     * failed (Cloudflare did not answer properly), ok.
     *
     * @return array{status: string, found: array<string, string>, unmatched: list<string>, visible: list<string>, error: ?string} found: site key => zone name
     * @throws \RuntimeException when the map cannot be written
     */
    public function run(): array
    {
        $answer = ['status' => 'nothing', 'found' => [], 'unmatched' => [], 'visible' => [], 'error' => null];
        $stored = $this->zones->stored();
        $open = array_values(array_filter($this->zones->entries(), static fn ($entry) => !isset($stored['zones'][$entry['key']])));

        if ($open === []) {
            return $answer;
        }

        if (!$this->tokens->has() && !Config::fakeApi()) {
            return ['status' => 'no_token'] + $answer;
        }

        try {
            $visible = $this->visible();
        } catch (ApiException $e) {
            return ['status' => $e->isAuthError() ? 'denied' : 'failed', 'error' => $e->getMessage()] + $answer;
        }

        $answer['status'] = 'ok';
        $answer['visible'] = array_column($visible, 'name');
        $ids = [];

        $default = $stored['default'] !== '' ? array_values(array_filter($visible, static fn ($zone) => $zone['id'] === $stored['default'])) : [];

        foreach ($open as $entry) {
            // Inheriting the default stays when that zone serves the site, or when the token cannot
            // see it (nothing to compare with); only a visible default for another domain is wrong.
            if ($stored['default'] !== '' && ($default === [] || self::match($entry['hosts'], $default) !== null)) {
                continue;
            }

            $zone = self::match($entry['hosts'], $visible);

            if ($zone === null) {
                $answer['unmatched'][] = $entry['hosts'][0] ?? $entry['key'];
                continue;
            }

            $ids[$entry['key']] = $zone['id'];
            $answer['found'][$entry['key']] = $zone['name'];
        }

        if ($ids !== []) {
            $this->zones->save($stored['zones'] + $ids, $stored['default']);
        }

        if ($answer['found'] === [] && $answer['unmatched'] === []) {
            $answer['status'] = 'nothing';
        }

        return $answer;
    }

    /**
     * The zone serving the first of the hosts that has one.
     *
     * @param list<string> $hosts
     * @param list<array{id: string, name: string, active: bool}> $zones
     * @return array{id: string, name: string, active: bool}|null
     */
    public static function match(array $hosts, array $zones): ?array
    {
        foreach ($hosts as $host) {
            $host = self::ascii($host);
            $best = null;

            foreach ($zones as $zone) {
                $name = self::ascii($zone['name']);

                if ($name === '' || ($host !== $name && !str_ends_with($host, '.' . $name))) {
                    continue;
                }

                // The same name can sit in two accounts while a domain moves: the active one serves.
                if ($best === null || [strlen($name), $zone['active']] > [strlen(self::ascii($best['name'])), $best['active']]) {
                    $best = $zone;
                }
            }

            if ($best !== null) {
                return $best;
            }
        }

        return null;
    }

    /**
     * @return list<array{id: string, name: string, active: bool}>
     * @throws ApiException
     */
    private function visible(): array
    {
        $client = $this->client ??= Client::make($this->tokens);
        $zones = [];
        $page = 1;

        do {
            $response = $client->get('zones', ['per_page' => self::PER_PAGE, 'page' => $page], false);

            foreach (is_array($response->result) ? $response->result : [] as $zone) {
                if (is_string($zone['id'] ?? null) && is_string($zone['name'] ?? null)) {
                    $zones[] = ['id' => $zone['id'], 'name' => strtolower($zone['name']), 'active' => ($zone['status'] ?? '') === 'active'];
                }
            }
        } while (++$page <= min(self::MAX_PAGES, $response->totalPages()));

        return $zones;
    }

    /** Punycode, so an IDN site matches however either side spells it. */
    private static function ascii(string $host): string
    {
        $host = strtolower($host);

        if (preg_match('/[^\x00-\x7f]/', $host) && function_exists('idn_to_ascii')) {
            $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

            return is_string($ascii) ? $ascii : $host;
        }

        return $host;
    }
}
