<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Edge\EdgeService;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * Keeps the package's cache rules in each mapped zone in line with the registry.
 *
 * `preview()` builds the rules locally (no API call); `apply()` sends exactly those rules. Only
 * rules carrying one of {@see CacheRuleBuilder::REFS} are ever changed or deleted: when the
 * zone's entrypoint ruleset exists, every write is a per-rule POST/PATCH/DELETE, so rules a
 * person made are never part of a request. The whole-ruleset PUT is used only when there is no
 * entrypoint yet (nothing to overwrite). New rules go first, so a person's later rules win. The
 * writes themselves are {@see PhaseRules}.
 *
 * The outcome lands in acf_state `html_cache_rule` (`{zones: {<id>: {active: bool, ...}}}`),
 * which {@see EdgeService::htmlEdgeCached()} reads.
 */
class RuleSync
{
    public const JOB = 'rules_sync';

    public const KEY = 'acloudflare:rules';

    public const STATE = EdgeService::CACHE_RULE_STATE;

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?BypassRegistry $registry = null,
        private ?CacheRuleBuilder $builder = null,
        private ?TokenStore $tokens = null,
    ) {
    }

    /** The container's instance when one is bound (tests), else a default one. */
    public static function make(): self
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(self::class)) {
                return $container->make(self::class);
            }
        } catch (\Throwable) {
        }

        return new self();
    }

    /**
     * Mapped zones with the hosts the site serves in each (both www forms).
     *
     * @return array<string, list<string>>
     */
    public function zoneHosts(): array
    {
        $zones = $this->zones();
        $map = [];

        foreach ($zones->entries() as $entry) {
            if ($entry['zone_id'] !== '') {
                $map[$entry['zone_id']] = [...($map[$entry['zone_id']] ?? []), ...$entry['hosts']];
            }
        }

        // Host keys written by hand in zones.php (extra hosts the site answers on).
        $known = array_column($zones->sites(), 'key');

        foreach ($zones->stored()['zones'] as $key => $zone) {
            if (!in_array((string) $key, $known, true) && str_contains((string) $key, '.')) {
                $map[$zone] = [...($map[$zone] ?? []), (string) $key];
            }
        }

        foreach ($map as $zone => $hosts) {
            $map[$zone] = self::withWww($hosts);

            if ($map[$zone] === []) {
                unset($map[$zone]);
            }
        }

        ksort($map);

        return $map;
    }

    /**
     * What apply() would send, per zone. No API call.
     *
     * @return list<array{zone: string, hosts: list<string>, rules: list<array<string, mixed>>, expression: string, length: int, hash: string, sources: array<string, mixed>, mode: string, allow: list<string>|null, alternative: array<string, mixed>, page_owners: list<string>, bypass: array<string, list<string>>, removed: array<string, list<string>>, keep: list<string>, max_length: int, too_long: bool}>
     */
    public function preview(?string $zone = null): array
    {
        $plans = [];
        $registry = $this->registry();
        $registry->migrateDocuments(array_filter(self::state(), static fn ($z) => ($z['active'] ?? false) === true) !== []);
        $max = Config::rulesMaxExpression();

        foreach ($this->zoneHosts() as $id => $hosts) {
            if ($zone !== null && $zone !== $id) {
                continue;
            }

            $collected = $registry->collect($id, $hosts);
            $owners = $collected['page_owners'];
            $path = PathPlan::choose(
                $this->builder(),
                $hosts,
                $collected,
                static fn () => $registry->pageCount(),
                static fn (int $limit) => $registry->pagePaths($limit),
                Config::rulesPathMode(),
                Config::rulesPagesLimit(),
                $owners,
            );
            $rules = [$this->builder()->html($hosts, $collected, Config::rulesEdgeTtl(), $path['expression'])];
            $static = Config::rulesStatic();

            if ($static['enabled']) {
                $rules[] = $this->builder()->staticFiles($hosts, $static['extensions'], $static['edge_ttl'], $static['browser_ttl']);
            }

            $responseRules = Config::rulesUncachedHeader() ? [$this->builder()->uncached()] : [];

            $plans[] = [
                'zone' => $id,
                'hosts' => $hosts,
                'rules' => $rules,
                'response_rules' => $responseRules,
                'expression' => $path['expression'],
                'length' => $path['length'],
                'hash' => self::hash([...$rules, ...$responseRules]),
                'sources' => $collected['sources'],
                'mode' => $path['mode'],
                'allow' => $path['allow'],
                'alternative' => $path['alternative'],
                'page_owners' => $owners,
                'bypass' => ['paths' => $collected['paths'], 'cookies' => $collected['cookies'], 'query_params' => $collected['query_params']],
                'removed' => $collected['removed'],
                'keep' => $collected['keep'],
                'max_length' => $max,
                'too_long' => $path['length'] > $max,
            ];
        }

        return $plans;
    }

    /**
     * Create, update or leave the package's rules in each zone (or one), as previewed. A zone whose
     * expression is longer than Cloudflare takes is not sent: its live rule stays as it was.
     *
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string}>
     */
    public function apply(?string $zone = null): array
    {
        $results = [];

        foreach ($this->preview($zone) as $plan) {
            if ($plan['too_long']) {
                $results[] = ['zone' => $plan['zone'], 'status' => 'failed', 'changes' => [], 'error' => Lang::get('rules_too_long', ['length' => $plan['length'], 'max' => $plan['max_length']])];
                continue;
            }

            $results[] = $this->applyZone($plan['zone'], $plan['rules'], $plan['hash'], $plan['mode'], $plan['response_rules']);
        }

        return $results;
    }

    /**
     * When a live rule lists the cached pages, a page that appears, disappears or moves changes
     * the rule: queue a re-sync (deduplicated while queued). Editing a page changes nothing here.
     */
    public static function queueForPages(): void
    {
        $listing = array_filter(self::state(), static fn ($z) => ($z['active'] ?? false) === true && ($z['mode'] ?? PathPlan::DENY) === PathPlan::ALLOW);

        if ($listing === []) {
            return;
        }

        try {
            Dispatcher::push(self::JOB, [], self::KEY);
        } catch (\Throwable) {
            // The next Apply or save tries again.
        }
    }

    /**
     * Delete the package's rules (only those) from each zone, or one.
     *
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string}>
     */
    public function remove(?string $zone = null): array
    {
        $results = [];

        foreach (array_keys($this->zoneHosts()) as $id) {
            if ($zone === null || $zone === $id) {
                $results[] = $this->applyZone($id, [], null, null, []);
            }
        }

        return $results;
    }

    /** @return array<string, array<string, mixed>> zone id => recorded state */
    public static function state(): array
    {
        $state = State::get(self::STATE);

        return is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /** A stable digest of the rules, to tell whether what is applied matches the preview. */
    public static function hash(array $rules): string
    {
        return substr(sha1((string) json_encode(array_map([CacheRuleBuilder::class, 'comparable'], $rules))), 0, 16);
    }

    /**
     * The request rules, then the response rule. The response phase is read only when there is a
     * rule to send or one was sent before. A failed response rule leaves the zone outdated.
     *
     * @param list<array<string, mixed>> $desired
     * @param list<array<string, mixed>> $response
     * @return array{zone: string, status: string, changes: array<string, string>, error?: string}
     */
    private function applyZone(string $zone, array $desired, ?string $hash, ?string $mode, array $response): array
    {
        $phases = new PhaseRules($this->client());

        try {
            $sync = $phases->sync($zone, CacheRuleBuilder::PHASE, $desired, CacheRuleBuilder::REFS);
        } catch (ApiException $e) {
            return ['zone' => $zone, 'status' => 'failed', 'changes' => [], 'error' => $e->getMessage()];
        }

        $changes = $sync['changes'];
        $error = null;
        $uncached = false;

        if ($response !== [] || (self::state()[$zone]['uncached'] ?? false) === true) {
            try {
                $changes += $phases->sync($zone, CacheRuleBuilder::RESPONSE_PHASE, $response, CacheRuleBuilder::RESPONSE_REFS)['changes'];
                $uncached = $response !== [];
            } catch (ApiException $e) {
                $error = Lang::get('rules_uncached_failed', ['error' => $e->getMessage()]);
                $uncached = (self::state()[$zone]['uncached'] ?? false) === true;
            }
        }

        $this->record($zone, $desired, $sync['ruleset'], $error === null ? $hash : null, $mode, $uncached);

        $status = $error !== null ? 'failed' : ($changes !== [] ? 'changed' : 'unchanged');

        return ['zone' => $zone, 'status' => $status, 'changes' => $changes] + ($error !== null ? ['error' => $error] : []);
    }

    /** @param list<array<string, mixed>> $desired */
    private function record(string $zone, array $desired, array $ruleset, ?string $hash, ?string $mode, bool $uncached = false): void
    {
        $ruleId = PhaseRules::idOf($ruleset, CacheRuleBuilder::REF_HTML);

        $html = null;

        foreach ($desired as $rule) {
            if ($rule['ref'] === CacheRuleBuilder::REF_HTML) {
                $html = $rule;
            }
        }

        $state = State::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $state['zones'] = is_array($state['zones'] ?? null) ? $state['zones'] : [];
        $state['zones'][$zone] = [
            'active' => $html !== null && ($html['enabled'] ?? false) === true,
            'rule_id' => $ruleId !== '' ? $ruleId : null,
            'ruleset_id' => isset($ruleset['id']) ? (string) $ruleset['id'] : null,
            'hash' => $hash,
            'static' => count($desired) > 1,
            'mode' => $mode,
            'uncached' => $uncached,
            'applied_at' => date(DATE_ATOM),
        ];

        State::put(self::STATE, $state);
    }

    /** @return list<string> */
    public static function withWww(array $hosts): array
    {
        $all = [];

        foreach ($hosts as $host) {
            $host = ZoneMap::host((string) $host);

            if ($host === '' || !preg_match('/^[a-z0-9.-]+$/', $host)) {
                continue;
            }

            $all[] = $host;

            if (substr_count($host, '.') >= 1) {
                $all[] = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.' . $host;
            }
        }

        $all = array_values(array_unique($all));
        sort($all);

        return $all;
    }

    private function client(): Client
    {
        return $this->client ??= Client::make($this->tokens);
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }

    public function registry(): BypassRegistry
    {
        return $this->registry ??= new BypassRegistry();
    }

    private function builder(): CacheRuleBuilder
    {
        return $this->builder ??= new CacheRuleBuilder();
    }
}
