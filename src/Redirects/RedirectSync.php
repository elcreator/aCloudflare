<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Rules\PhaseRules;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * Evo-side redirects as Cloudflare Single Redirects, one rule per redirect, so the edge answers
 * them without reaching the origin.
 *
 * `preview()` is local; `apply()` sends exactly the previewed rules through {@see PhaseRules}
 * with the ref prefix {@see REF_PREFIX}: only rules carrying it are ever changed or deleted,
 * redirect rules a person made in the dashboard are never part of a request.
 *
 * Limits are not hardcoded. When Cloudflare refuses a rule over the plan's quota, the number it
 * names is stored per zone (acf_state `redirect_limits`), the list is cut to what fits next to
 * the rules made elsewhere (priority order of {@see Sources}) and sent once more. The preview
 * then shows which redirects stay at the origin.
 */
class RedirectSync
{
    public const PHASE = 'http_request_dynamic_redirect';

    public const REF_PREFIX = 'acloudflare_redirect_';

    public const JOB = 'redirects_sync';

    public const KEY = 'acloudflare:redirects';

    /** acf_state: `{zones: {<id>: {hash, wanted, live, over, limit, foreign, error, ruleset_id, applied_at}}}` */
    public const STATE = 'redirect_rules';

    /** acf_state: `{<zone id>: int}` rule limits Cloudflare named in a refusal. */
    public const LIMITS = 'redirect_limits';

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?Sources $sources = null,
        private ?TokenStore $tokens = null,
    ) {
    }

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
     * Rules per zone plus what could not become a rule. No API call.
     *
     * @return array{plans: list<array<string, mixed>>, skipped: list<array<string, string>>, sseo: bool}
     */
    public function build(?string $zone = null): array
    {
        $zoneHosts = (new RuleSync(null, $this->zones(), null, null, $this->tokens))->zoneHosts();
        $sites = [];
        $known = [];

        foreach ($this->zones()->entries() as $entry) {
            $known[$entry['key']] = true;

            if ($entry['zone_id'] !== '') {
                $sites[$entry['key']] = ['zone' => $entry['zone_id'], 'hosts' => RuleSync::withWww($entry['hosts'])];
            }
        }

        $collected = $this->sources()->collect();
        $skipped = $collected['skipped'];

        $byZone = [];
        $seen = [];

        foreach ($collected['items'] as $item) {
            $scopes = $this->scopes($item, $sites, $zoneHosts, $known);

            if ($scopes === []) {
                $skipped[] = ['source' => $item['source'], 'key' => $item['key'], 'value' => $item['path'], 'reason' => 'no_zone'];
                continue;
            }

            foreach ($scopes as $scope) {
                $item = ['target' => self::targetOn($item['target'], $item['host'] !== '' ? $item['host'] : self::mainHost($scope['hosts']))] + $item;

                if (self::loops($item, $scope['hosts'])) {
                    $skipped[] = ['source' => $item['source'], 'key' => $item['key'], 'value' => $item['path'], 'reason' => 'loop'];
                    continue;
                }

                $ref = self::ref($scope['hosts'], $item['path']);

                // The same old address from a lower-priority source.
                if (isset($seen[$scope['zone']][$ref])) {
                    $skipped[] = ['source' => $item['source'], 'key' => $item['key'], 'value' => $item['path'], 'reason' => 'duplicate'];
                    continue;
                }

                $seen[$scope['zone']][$ref] = true;
                $byZone[$scope['zone']][] = $item + ['ref' => $ref, 'hosts' => $scope['hosts'], 'rule' => self::rule($ref, $item, $scope['hosts'])];
            }
        }

        $limits = self::limits();
        $state = self::state();
        $plans = [];

        foreach (array_keys($zoneHosts) as $id) {
            if ($zone !== null && $zone !== $id) {
                continue;
            }

            $items = $byZone[$id] ?? [];
            $limit = $limits[$id] ?? null;
            $foreign = (int) ($state[$id]['foreign'] ?? 0);
            $capacity = $limit !== null ? max(0, $limit - $foreign) : count($items);
            $sent = array_slice($items, 0, $capacity);
            $rules = array_column($sent, 'rule');

            $plans[] = [
                'zone' => $id,
                'items' => $sent,
                'over' => array_slice($items, $capacity),
                'rules' => $rules,
                'limit' => $limit,
                'foreign' => $foreign,
                'hash' => self::hash($rules),
            ];
        }

        return ['plans' => $plans, 'skipped' => $skipped, 'sseo' => $collected['sseo']];
    }

    /** @return list<array<string, mixed>> */
    public function preview(?string $zone = null): array
    {
        return $this->build($zone)['plans'];
    }

    /**
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string, live?: int, over?: int}>
     */
    public function apply(?string $zone = null): array
    {
        $results = [];

        foreach ($this->preview($zone) as $plan) {
            $results[] = $this->applyZone($plan['zone'], array_merge($plan['items'], $plan['over']), $plan['limit']);
        }

        return $results;
    }

    /**
     * Delete the package's redirect rules (only those) from each zone, or one.
     *
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string}>
     */
    public function remove(?string $zone = null): array
    {
        $results = [];

        foreach (array_keys((new RuleSync(null, $this->zones(), null, null, $this->tokens))->zoneHosts()) as $id) {
            if ($zone !== null && $zone !== $id) {
                continue;
            }

            try {
                $sync = $this->phase()->sync($id, self::PHASE, [], self::REF_PREFIX);
            } catch (ApiException $e) {
                $this->recordError($id, $e->getMessage());
                $results[] = ['zone' => $id, 'status' => 'failed', 'changes' => [], 'error' => $e->getMessage()];
                continue;
            }

            $this->record($id, [], 0, null, $sync['foreign'], $sync['ruleset']);
            $results[] = ['zone' => $id, 'status' => $sync['changes'] !== [] ? 'changed' : 'unchanged', 'changes' => $sync['changes']];
        }

        return $results;
    }

    /** @return array<string, array<string, mixed>> zone id => recorded state */
    public static function state(): array
    {
        $state = State::get(self::STATE);

        return is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /** @return array<string, int> */
    public static function limits(): array
    {
        $limits = State::get(self::LIMITS);

        return is_array($limits) ? array_map('intval', $limits) : [];
    }

    public static function hash(array $rules): string
    {
        return substr(sha1((string) json_encode(array_map([PhaseRules::class, 'comparable'], $rules))), 0, 16);
    }

    /** One ref per (hosts, old path): a new target for the same address is a PATCH, not a new rule. */
    public static function ref(array $hosts, string $path): string
    {
        return self::REF_PREFIX . substr(sha1(implode(',', $hosts) . '|' . $path), 0, 16);
    }

    /**
     * The Single Redirect rule. The target travels in `action_parameters`, never in the
     * expression; the old path was validated by {@see Sources::reason()}.
     *
     * Field names follow Cloudflare's Single Redirects docs (UNVERIFIED against a live zone).
     *
     * @param array{source: string, path: string, target: string, status: int} $item
     * @param list<string> $hosts
     * @return array<string, mixed>
     */
    public static function rule(string $ref, array $item, array $hosts): array
    {
        $quoted = implode(' ', array_map(static fn ($h) => '"' . $h . '"', $hosts));

        return [
            'ref' => $ref,
            'description' => mb_substr('[aCloudflare] ' . $item['source'] . ': ' . $item['path'], 0, 500),
            'expression' => '(http.host in {' . $quoted . '} and http.request.uri.path eq "' . $item['path'] . '")',
            'action' => 'redirect',
            'action_parameters' => [
                'from_value' => [
                    'status_code' => $item['status'],
                    'target_url' => ['value' => $item['target']],
                    'preserve_query_string' => Config::redirectsPreserveQuery(),
                ],
            ],
            'enabled' => true,
        ];
    }

    /**
     * The quota Cloudflare named when it refused a rule, or null when the refusal is something
     * else. Reads the number from the message only ("maximum of 10 rules", "10 out of 10").
     */
    public static function limitFrom(ApiException $e): ?int
    {
        if ($e->isAuthError() || $e->isTransient()) {
            return null;
        }

        $limit = $e->limit();

        if ($limit !== null) {
            return $limit;
        }

        foreach ($e->errors as $error) {
            $message = (string) ($error['message'] ?? '');

            if (preg_match('/\b(\d+)\s+out\s+of\s+(\d+)\b/i', $message, $m)) {
                return (int) $m[2];
            }

            if (preg_match('/\b(?:quota|limit|maximum|exceed\w*)\b\D{0,80}?\b(\d+)\b/i', $message, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $items every wanted item in priority order
     * @return array{zone: string, status: string, changes: array<string, string>, error?: string, live?: int, over?: int}
     */
    private function applyZone(string $zone, array $items, ?int $limit): array
    {
        $foreign = (int) (self::state()[$zone]['foreign'] ?? 0);
        $send = $limit !== null ? array_slice($items, 0, max(0, $limit - $foreign)) : $items;

        try {
            $sync = $this->phase()->sync($zone, self::PHASE, array_column($send, 'rule'), self::REF_PREFIX);
        } catch (ApiException $e) {
            $learned = self::limitFrom($e);

            if ($learned === null) {
                $error = Lang::get('redirects_refused', ['error' => $e->getMessage()]);
                $this->recordError($zone, $error);

                return ['zone' => $zone, 'status' => 'failed', 'changes' => [], 'error' => $error];
            }

            return $this->retryWithin($zone, $items, $learned, $e);
        }

        $this->record($zone, $send, count($items), $limit, $sync['foreign'], $sync['ruleset']);
        $over = count($items) - count($send);

        return ['zone' => $zone, 'status' => $over > 0 ? 'limited' : ($sync['changes'] !== [] ? 'changed' : 'unchanged'), 'changes' => $sync['changes'], 'live' => count($send), 'over' => $over]
            + ($over > 0 ? ['error' => self::limitMessage($limit ?? 0, $sync['foreign'], count($send), count($items))] : []);
    }

    /**
     * Cloudflare named a quota: remember it, cut the list to what fits next to the rules made
     * elsewhere and send once more.
     *
     * @param list<array<string, mixed>> $items
     */
    private function retryWithin(string $zone, array $items, int $limit, ApiException $refusal): array
    {
        $limits = self::limits();
        $limits[$zone] = $limit;
        State::put(self::LIMITS, $limits);

        try {
            $ruleset = $this->phase()->entrypoint($zone, self::PHASE);
            $foreign = 0;

            foreach (is_array($ruleset['rules'] ?? null) ? $ruleset['rules'] : [] as $rule) {
                $foreign += PhaseRules::owned($rule, self::REF_PREFIX) ? 0 : 1;
            }

            $send = array_slice($items, 0, max(0, $limit - $foreign));
            $sync = $this->phase()->sync($zone, self::PHASE, array_column($send, 'rule'), self::REF_PREFIX);
        } catch (ApiException $e) {
            $error = Lang::get('redirects_limit_failed', ['limit' => $limit, 'error' => $e->getMessage()]);
            $this->recordError($zone, $error);

            return ['zone' => $zone, 'status' => 'failed', 'changes' => [], 'error' => $error];
        }

        $error = self::limitMessage($limit, $sync['foreign'], count($send), count($items));
        $this->record($zone, $send, count($items), $limit, $sync['foreign'], $sync['ruleset'], $error);

        return ['zone' => $zone, 'status' => 'limited', 'changes' => $sync['changes'], 'live' => count($send), 'over' => count($items) - count($send), 'error' => $error];
    }

    private static function limitMessage(int $limit, int $foreign, int $live, int $wanted): string
    {
        return Lang::get('redirects_limited', ['limit' => $limit, 'foreign' => $foreign, 'live' => $live, 'wanted' => $wanted, 'over' => $wanted - $live]);
    }

    /**
     * Every zone (with its site's hosts) an item applies to: the sSeo site, the old URL's host,
     * else every mapped zone with all its hosts.
     *
     * @param array<string, array{zone: string, hosts: list<string>}> $sites
     * @param array<string, list<string>> $zoneHosts
     * @param array<string, true> $known every site key, zone or not
     * @return list<array{zone: string, hosts: list<string>}>
     */
    private function scopes(array $item, array $sites, array $zoneHosts, array $known = []): array
    {
        // A known site without a zone gets nothing: falling through would publish its redirect on every other site.
        if ($item['site'] !== '' && (isset($sites[$item['site']]) || isset($known[$item['site']]))) {
            return isset($sites[$item['site']]) && $sites[$item['site']]['hosts'] !== [] ? [$sites[$item['site']]] : [];
        }

        if ($item['host'] !== '') {
            $zone = $this->zones()->zoneForHost($item['host']);

            $hosts = RuleSync::withWww([$item['host']]);

            return $hosts !== [] && $zone !== null && isset($zoneHosts[$zone]) ? [['zone' => $zone, 'hosts' => $hosts]] : [];
        }

        $scopes = [];

        foreach ($zoneHosts as $zone => $hosts) {
            $scopes[] = ['zone' => $zone, 'hosts' => $hosts];
        }

        return $scopes;
    }

    /** A site-path target on the rule's host (https: the edge serves it whatever the origin's scheme). */
    public static function targetOn(string $target, string $host): string
    {
        return str_starts_with($target, '/') ? 'https://' . $host . $target : $target;
    }

    /** The host a host-less redirect points to: the first without `www.` (hosts are sorted). */
    private static function mainHost(array $hosts): string
    {
        foreach ($hosts as $host) {
            if (!str_starts_with($host, 'www.')) {
                return $host;
            }
        }

        return (string) ($hosts[0] ?? '');
    }

    /** The target is the old address itself on one of the rule's hosts. */
    private static function loops(array $item, array $hosts): bool
    {
        $target = Sources::oldAddress((string) preg_replace('/[?#].*$/', '', $item['target']));

        return $target !== null && $target['path'] === $item['path'] && in_array($target['host'], $hosts, true);
    }

    /**
     * @param list<array<string, mixed>> $sent
     */
    private function record(string $zone, array $sent, int $wanted, ?int $limit, int $foreign, array $ruleset, ?string $error = null): void
    {
        $state = State::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $state['zones'] = is_array($state['zones'] ?? null) ? $state['zones'] : [];
        $state['zones'][$zone] = [
            'hash' => self::hash(array_column($sent, 'rule')),
            'wanted' => $wanted,
            'live' => count($sent),
            'over' => $wanted - count($sent),
            'limit' => $limit ?? (self::limits()[$zone] ?? null),
            'foreign' => $foreign,
            'error' => $error ?? ($wanted > count($sent) ? self::limitMessage($limit ?? 0, $foreign, count($sent), $wanted) : null),
            'ruleset_id' => isset($ruleset['id']) ? (string) $ruleset['id'] : null,
            'applied_at' => date(DATE_ATOM),
        ];

        State::put(self::STATE, $state);
    }

    /** A failed zone keeps what was live; only the error changes. */
    private function recordError(string $zone, string $error): void
    {
        $state = State::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $state['zones'] = is_array($state['zones'] ?? null) ? $state['zones'] : [];
        $state['zones'][$zone] = is_array($state['zones'][$zone] ?? null) ? $state['zones'][$zone] : ['hash' => null, 'live' => 0, 'foreign' => 0];
        $state['zones'][$zone]['error'] = $error;
        $state['zones'][$zone]['failed_at'] = date(DATE_ATOM);
        State::put(self::STATE, $state);
    }

    private function phase(): PhaseRules
    {
        return new PhaseRules($this->client ??= Client::make($this->tokens));
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= ZoneMap::make();
    }

    private function sources(): Sources
    {
        return $this->sources ??= new Sources();
    }
}
