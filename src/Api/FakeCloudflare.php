<?php

namespace Elcreator\aCloudflare\Api;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response as HttpResponse;
use Psr\Http\Message\RequestInterface;

/**
 * A Guzzle handler answering like Cloudflare API v4, for the demo and CI (`api.fake_api`).
 *
 * Being a handler, not a client double, it sends every call through the real `Client` code. It
 * knows the endpoints the package uses, keeps purges in memory and refuses with Cloudflare's own
 * codes: 1000 for a bearer containing "invalid", 10000 for a permission it was built without,
 * 7003 for an unknown zone, 7000 for an unknown route.
 */
final class FakeCloudflare
{
    public const ZONE_ID = '0123456789abcdef0123456789abcdef';

    public const ACCOUNT_ID = 'fedcba9876543210fedcba9876543210';

    public const ALL_PERMISSIONS = ['zone_read', 'cache_purge', 'cache_rules', 'zone_settings', 'waf', 'firewall_services', 'analytics', 'single_redirect', 'bot_management'];

    /** Rule phases kept in {@see $phaseRulesets}, with the permission each needs. */
    private const PHASES = ['http_request_firewall_custom' => 'waf', 'http_ratelimit' => 'waf', 'http_request_dynamic_redirect' => 'single_redirect', 'http_response_cache_settings' => 'cache_rules'];

    /** @var list<array{method: string, path: string, body: mixed}> */
    public array $requests = [];

    /** @var list<array{zone: string, body: mixed}> */
    public array $purges = [];

    /** @var array<string, array<string, mixed>> rule id => IP Access Rule */
    public array $accessRules = [];

    /** @var array<string, array{id: string, phase: string, rules: list<array<string, mixed>>}> zone id => cache phase entrypoint */
    public array $cacheRulesets = [];

    /** @var array<string, array<string, array{id: string, phase: string, rules: list<array<string, mixed>>}>> phase => zone id => entrypoint (WAF custom, rate limiting) */
    public array $phaseRulesets = [];

    /**
     * Rules a redirect phase entrypoint may hold (Single Redirects quota; null = no limit). Over
     * it, a create is refused the way Cloudflare words it (wording UNVERIFIED).
     */
    public ?int $redirectLimit = null;

    /** @var array<string, array<string, mixed>> zone id => Bot Fight Mode / AI bots config (UNVERIFIED shape) */
    public array $botManagement = [];

    /**
     * Zone settings as a fresh Free zone has them (values are illustrative). Shared by every zone.
     *
     * @var array<string, mixed>
     */
    public array $settings = [
        'ssl' => 'full',
        'always_use_https' => 'off',
        'min_tls_version' => '1.0',
        'tls_1_3' => 'on',
        'http3' => 'on',
        '0rtt' => 'off',
        'early_hints' => 'off',
        'brotli' => 'on',
        'always_online' => 'off',
        'browser_cache_ttl' => 14400,
        'rocket_loader' => 'off',
        'tiered_cache_smart_topology_enable' => 'off',
        'security_level' => 'medium',
        'hotlink_protection' => 'off',
        'email_obfuscation' => 'on',
    ];

    /** @var array<string, array<string, mixed>> site tag => Web Analytics site */
    public array $rumSites = [];

    /** @var array<string, string> zone id => name */
    private array $zones;

    /**
     * @param list<string>|null $permissions granted permissions; null grants all
     * @param array<string, string>|null $zones zone id => zone name
     */
    public function __construct(private ?array $permissions = null, ?array $zones = null)
    {
        $this->permissions ??= self::ALL_PERMISSIONS;
        $this->zones = $zones ?? [self::ZONE_ID => 'example.com'];
    }

    public function __invoke(RequestInterface $request, array $options = []): PromiseInterface
    {
        $path = trim(preg_replace('#^.*?/client/v4#', '', $request->getUri()->getPath()) ?? '', '/');
        $method = strtoupper($request->getMethod());
        $body = json_decode((string) $request->getBody(), true);
        $this->requests[] = ['method' => $method, 'path' => $path, 'body' => $body];

        if (str_contains($request->getHeaderLine('Authorization'), 'invalid')) {
            return Create::promiseFor(self::error(401, 1000, 'Invalid API Token'));
        }

        parse_str($request->getUri()->getQuery(), $query);

        return Create::promiseFor($this->route($method, $path, is_array($query) ? $query : [], $body));
    }

    private function route(string $method, string $path, array $query, mixed $body): HttpResponse
    {
        if ($method === 'GET' && $path === 'ips') {
            $bundled = require dirname(__DIR__, 2) . '/resources/cloudflare-ips.php';

            return self::ok(['ipv4_cidrs' => $bundled['ipv4'], 'ipv6_cidrs' => $bundled['ipv6'], 'etag' => 'fake']);
        }

        if ($method === 'GET' && $path === 'user/tokens/verify') {
            return self::ok(['id' => 'f0e1d2c3b4a5968778695a4b3c2d1e0f', 'status' => 'active']);
        }

        if ($path === 'graphql') {
            $zone = (string) ($body['variables']['zone'] ?? '');

            if (!$this->allows('analytics')) {
                return self::json(200, ['data' => null, 'errors' => [['message' => 'not authorized for that account', 'extensions' => ['code' => 'authz']]]]);
            }

            if (!isset($this->zones[$zone])) {
                return self::json(200, ['data' => ['viewer' => ['zones' => []]], 'errors' => null]);
            }

            return self::json(200, ['data' => ['viewer' => ['zones' => [$this->analytics($zone, (string) ($body['query'] ?? ''), (array) ($body['variables'] ?? []))]]], 'errors' => null]);
        }

        if (preg_match('#^accounts/([^/]+)/rum/site_info(?:/(.*))?$#', $path, $rum)) {
            return $this->rum($method, $rum[2] ?? '', $body);
        }

        if ($method === 'GET' && $path === 'zones') {
            return $this->allows('zone_read') ? $this->zoneList($query) : self::denied();
        }

        if (!preg_match('#^zones/([^/]+)(?:/(.*))?$#', $path, $match)) {
            return self::error(404, 7000, 'No route for that URI');
        }

        $zone = $match[1];
        $rest = $match[2] ?? '';

        if (!isset($this->zones[$zone])) {
            return self::error(400, 7003, 'Could not route to /zones/' . $zone . ', perhaps your object identifier is invalid?');
        }

        return match (true) {
            $rest === '' && $method === 'GET' => $this->allows('zone_read') ? self::ok($this->zone($zone)) : self::denied(),
            $rest === 'purge_cache' && $method === 'POST' => $this->purge($zone, $body),
            str_starts_with($rest, 'rulesets/phases/http_request_cache_settings'),
            isset($this->cacheRulesets[$zone]) && str_starts_with($rest, 'rulesets/' . $this->cacheRulesets[$zone]['id'] . '/rules')
                => $this->allows('cache_rules') ? $this->cacheRules($zone, $method, $rest, $body) : self::denied(),
            ($phase = $this->wafPhase($zone, $rest)) !== null => $this->allows(self::PHASES[$phase]) ? $this->wafRules($phase, $zone, $method, $rest, $body) : self::denied(),
            $rest === 'bot_management' => $this->allows('bot_management') ? $this->bots($zone, $method, $body) : self::denied(),
            $rest === 'settings' || str_starts_with($rest, 'settings/'), $rest === 'cache/tiered_cache_smart_topology_enable'
                => $this->settings($zone, $method, $rest, $body),
            str_starts_with($rest, 'firewall/access_rules') => $this->allows('firewall_services') ? $this->accessRules($zone, $method, $rest, $body) : self::denied(),
            default => self::error(404, 7000, 'No route for that URI'),
        };
    }

    private function purge(string $zone, mixed $body): HttpResponse
    {
        if (!$this->allows('cache_purge')) {
            return self::denied();
        }

        $body = is_array($body) ? $body : [];
        $files = $body['files'] ?? null;
        $prefixes = $body['prefixes'] ?? null;

        if (is_array($prefixes) && $prefixes !== []) {
            if (count($prefixes) > 100) {
                return self::error(400, 1004, 'Purge requests are limited to 100 prefixes per request');
            }

            foreach ($prefixes as $prefix) {
                if (!is_string($prefix) || str_contains($prefix, '://') || strpbrk($prefix, '?#') !== false) {
                    return self::error(400, 1012, 'Do not include a scheme, query string, or fragment in a prefix');
                }
            }

            $this->purges[] = ['zone' => $zone, 'body' => $body];

            return self::ok(['id' => bin2hex(random_bytes(16))]);
        }

        if (empty($body['purge_everything']) && (!is_array($files) || $files === [])) {
            return self::error(400, 1012, 'Request must contain one of "purge_everything", "files", "tags", "hosts" or "prefixes"');
        }

        if (is_array($files) && count($files) > 30) {
            return self::error(400, 1004, 'You may purge a maximum of 30 files per request');
        }

        $this->purges[] = ['zone' => $zone, 'body' => $body];

        return self::ok(['id' => bin2hex(random_bytes(16))]);
    }

    /**
     * Zone settings: the list, one setting, and PATCH of one (`zone_settings` covers read and
     * edit here; a read-only token is simulated in tests with a MockHandler). Smart Tiered Cache
     * lives under `cache/`, not `settings/`.
     */
    private function settings(string $zone, string $method, string $rest, mixed $body): HttpResponse
    {
        if (!$this->allows('zone_settings')) {
            return self::denied();
        }

        $one = static fn (string $id, mixed $value) => ['id' => $id, 'value' => $value, 'editable' => true, 'modified_on' => null];

        if ($rest === 'settings') {
            $list = [];

            foreach ($this->settings as $id => $value) {
                if ($id !== 'tiered_cache_smart_topology_enable') {
                    $list[] = $one($id, $value);
                }
            }

            return $method === 'GET' ? self::ok($list) : self::error(404, 7000, 'No route for that URI');
        }

        $id = basename($rest);

        if (!array_key_exists($id, $this->settings)) {
            return self::error(404, 1003, 'Invalid or missing zone setting');
        }

        if ($method === 'PATCH') {
            $this->settings[$id] = is_array($body) && array_key_exists('value', $body) ? $body['value'] : $this->settings[$id];
        } elseif ($method !== 'GET') {
            return self::error(404, 7000, 'No route for that URI');
        }

        return self::ok($one($id, $this->settings[$id]));
    }

    /** IP Access Rules: list (the token probe), create, change mode/notes, delete. */
    private function accessRules(string $zone, string $method, string $rest, mixed $body): HttpResponse
    {
        $id = preg_match('#^firewall/access_rules/rules/([^/]+)$#', $rest, $m) ? $m[1] : null;
        $body = is_array($body) ? $body : [];

        if ($id === null && $method === 'GET') {
            $rules = array_values(array_filter($this->accessRules, static fn ($r) => $r['zone'] === $zone));

            return self::ok($rules, ['page' => 1, 'per_page' => max(1, count($rules)), 'count' => count($rules), 'total_count' => count($rules), 'total_pages' => 1]);
        }

        if ($id === null && $method === 'POST') {
            $value = (string) ($body['configuration']['value'] ?? '');

            foreach ($this->accessRules as $rule) {
                if ($rule['zone'] === $zone && $rule['configuration']['value'] === $value) {
                    return self::error(400, 10009, 'firewallaccessrules.api.duplicate_of_existing');
                }
            }

            $rule = [
                'id' => bin2hex(random_bytes(16)),
                'zone' => $zone,
                'mode' => (string) ($body['mode'] ?? ''),
                'configuration' => ['target' => (string) ($body['configuration']['target'] ?? ''), 'value' => $value],
                'notes' => (string) ($body['notes'] ?? ''),
            ];
            $this->accessRules[$rule['id']] = $rule;

            return self::ok($rule);
        }

        if ($id === null || !isset($this->accessRules[$id])) {
            return self::error(404, 10001, 'firewallaccessrules.api.not_found');
        }

        if ($method === 'PATCH') {
            $this->accessRules[$id] = array_merge($this->accessRules[$id], array_intersect_key($body, ['mode' => 1, 'notes' => 1]));

            return self::ok($this->accessRules[$id]);
        }

        if ($method === 'DELETE') {
            unset($this->accessRules[$id]);

            return self::ok(['id' => $id]);
        }

        return self::error(404, 7000, 'No route for that URI');
    }

    private function cacheRules(string $zone, string $method, string $rest, mixed $body): HttpResponse
    {
        $ruleset = $this->cacheRulesets[$zone] ?? null;
        $answer = self::rulesetCall('http_request_cache_settings', $ruleset, $method, $rest, $body);

        if ($ruleset !== null) {
            $this->cacheRulesets[$zone] = $ruleset;
        }

        return $answer;
    }

    /** The WAF or redirect phase a path addresses: by phase name, or by the id of a stored entrypoint. */
    private function wafPhase(string $zone, string $rest): ?string
    {
        foreach (array_keys(self::PHASES) as $phase) {
            $id = $this->phaseRulesets[$phase][$zone]['id'] ?? null;

            if (str_starts_with($rest, 'rulesets/phases/' . $phase . '/') || ($id !== null && str_starts_with($rest, 'rulesets/' . $id . '/rules'))) {
                return $phase;
            }
        }

        return null;
    }

    private function wafRules(string $phase, string $zone, string $method, string $rest, mixed $body): HttpResponse
    {
        $ruleset = $this->phaseRulesets[$phase][$zone] ?? null;

        if ($phase === 'http_request_dynamic_redirect' && $this->redirectLimit !== null) {
            $after = match (true) {
                $method === 'PUT' => count(is_array($body['rules'] ?? null) ? $body['rules'] : []),
                $method === 'POST' => count($ruleset['rules'] ?? []) + 1,
                default => 0,
            };

            if ($after > $this->redirectLimit) {
                return self::error(400, 20217, 'exceeded maximum number of rules in the phase http_request_dynamic_redirect: ' . min($after, $this->redirectLimit + 1) . ' out of ' . $this->redirectLimit);
            }
        }

        $answer = self::rulesetCall($phase, $ruleset, $method, $rest, $body);

        if ($ruleset !== null) {
            $this->phaseRulesets[$phase][$zone] = $ruleset;
        }

        return $answer;
    }

    /**
     * A phase entrypoint: 404 until created, PUT replaces it, per-rule POST (first with
     * `position.before = ""`, after a rule with `position.after`, else last) / PATCH / DELETE.
     * Every answer is the whole ruleset.
     */
    private static function rulesetCall(string $phase, ?array &$ruleset, string $method, string $rest, mixed $body): HttpResponse
    {
        $body = is_array($body) ? $body : [];

        if (str_starts_with($rest, 'rulesets/phases/')) {
            if ($method === 'PUT') {
                $ruleset = ['id' => $ruleset['id'] ?? bin2hex(random_bytes(16)), 'phase' => $phase, 'kind' => 'zone', 'rules' => []];

                foreach (is_array($body['rules'] ?? null) ? $body['rules'] : [] as $rule) {
                    $ruleset['rules'][] = self::stored($rule);
                }

                return self::ok($ruleset);
            }

            return $ruleset === null ? self::noRuleset() : self::ok($ruleset);
        }

        $ruleId = preg_match('#/rules/([^/]+)$#', $rest, $m) ? $m[1] : null;

        if ($ruleId === null && $method === 'POST') {
            $position = is_array($body['position'] ?? null) ? $body['position'] : [];
            unset($body['position']);
            $rule = self::stored($body);
            $at = count($ruleset['rules']);

            if (($position['before'] ?? null) === '') {
                $at = 0;
            } elseif (isset($position['after'])) {
                foreach ($ruleset['rules'] as $i => $existing) {
                    if ($existing['id'] === $position['after']) {
                        $at = $i + 1;
                    }
                }
            }

            array_splice($ruleset['rules'], $at, 0, [$rule]);
        } else {
            $index = null;

            foreach ($ruleset['rules'] as $i => $rule) {
                if ($rule['id'] === $ruleId) {
                    $index = $i;
                }
            }

            if ($index === null) {
                return self::error(404, 10006, 'rule not found');
            }

            if ($method === 'PATCH') {
                unset($body['position']);
                $ruleset['rules'][$index] = self::stored(['id' => $ruleId] + $body);
            } elseif ($method === 'DELETE') {
                array_splice($ruleset['rules'], $index, 1);
            } else {
                return self::error(404, 7000, 'No route for that URI');
            }
        }

        return self::ok($ruleset);
    }

    /** Bot Fight Mode and AI bot blocking (Free fields only; endpoint and shape UNVERIFIED). */
    private function bots(string $zone, string $method, mixed $body): HttpResponse
    {
        $current = ($this->botManagement[$zone] ?? []) + ['fight_mode' => false, 'ai_bots_protection' => 'disabled', 'enable_js' => false];

        if ($method === 'PUT') {
            $current = array_merge($current, array_intersect_key(is_array($body) ? $body : [], $current));
            $this->botManagement[$zone] = $current;
        } elseif ($method !== 'GET') {
            return self::error(404, 7000, 'No route for that URI');
        }

        return self::ok($current);
    }

    /** A rule as Cloudflare keeps it: an id, a ref (the id when none was given), a version. */
    private static function stored(array $rule): array
    {
        $rule['id'] = (string) ($rule['id'] ?? bin2hex(random_bytes(16)));
        $rule['ref'] = (string) ($rule['ref'] ?? $rule['id']);
        $rule['version'] = '1';
        $rule['enabled'] = (bool) ($rule['enabled'] ?? true);

        return $rule;
    }

    private function zoneList(array $query): HttpResponse
    {
        $perPage = max(1, (int) ($query['per_page'] ?? 20));
        $page = max(1, (int) ($query['page'] ?? 1));
        $all = array_map(fn ($id) => $this->zone($id), array_keys($this->zones));

        if (isset($query['name'])) {
            $all = array_values(array_filter($all, static fn ($z) => $z['name'] === $query['name']));
        }

        return self::ok(array_slice($all, ($page - 1) * $perPage, $perPage), [
            'page' => $page,
            'per_page' => $perPage,
            'count' => count(array_slice($all, ($page - 1) * $perPage, $perPage)),
            'total_count' => count($all),
            'total_pages' => max(1, (int) ceil(count($all) / $perPage)),
        ]);
    }

    /** @return array<string, mixed> */
    /**
     * GraphQL Analytics rows for the token probe and the analytics queries, generated from the
     * dates asked so the demo shows a plausible month (deterministic, not real traffic).
     *
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function analytics(string $zone, string $query, array $variables): array
    {
        $answer = ['zoneTag' => $zone];
        $sum = static function (int $seed, int $scale): array {
            $requests = $scale * (800 + ($seed * 37) % 400);
            $cached = (int) ($requests * (0.55 + (($seed * 13) % 30) / 100));

            return ['sum' => [
                'requests' => $requests,
                'cachedRequests' => $cached,
                'bytes' => $requests * 42000,
                'cachedBytes' => $cached * 45000,
                'threats' => ($seed * 7) % 5 * $scale,
                'pageViews' => (int) ($requests * 0.3),
            ]];
        };
        $hours = static function (string $since, string $until) use ($sum): array {
            $rows = [];

            for ($t = strtotime($since); $t < strtotime($until) && count($rows) < 100; $t += 3600) {
                $rows[] = ['dimensions' => ['datetime' => gmdate('Y-m-d\\TH:i:s\\Z', $t)]] + $sum((int) gmdate('G', $t) + 1, 1);
            }

            return $rows;
        };
        $days = static function (string $from, string $to) use ($sum): array {
            $rows = [];

            for ($t = strtotime($from . ' 00:00:00 UTC'); $t <= strtotime($to . ' 00:00:00 UTC') && count($rows) < 400; $t += 86400) {
                $rows[] = ['dimensions' => ['date' => gmdate('Y-m-d', $t)]] + $sum((int) gmdate('j', $t), 24);
            }

            return $rows;
        };

        if (str_contains($query, 'hours: httpRequests1hGroups')) {
            $answer['hours'] = $hours((string) $variables['since'], (string) $variables['until']);
            $answer['days'] = $days((string) $variables['dateFrom'], (string) $variables['dateTo']);
        } elseif (str_contains($query, 'httpRequests1hGroups')) {
            $answer['rows'] = $hours((string) $variables['since'], (string) $variables['until']);
        } elseif (str_contains($query, 'httpRequests1dGroups')) {
            $answer['rows'] = $days((string) $variables['dateFrom'], (string) $variables['dateTo']);
        } elseif (str_contains($query, 'httpRequestsAdaptiveGroups')) {
            $answer['paths'] = [];

            foreach (['/' => [900, 100], '/blog' => [400, 150], '/blog/first-post' => [300, 60], '/about' => [120, 40], '/assets/site.css' => [2000, 20], '/assets/logo.webp' => [1500, 10], '/manager/' => [0, 30]] as $path => [$hit, $miss]) {
                foreach (['hit' => $hit, 'miss' => $miss] as $status => $count) {
                    if ($count > 0) {
                        $answer['paths'][] = ['count' => $count, 'dimensions' => ['clientRequestPath' => $path, 'cacheStatus' => $status]];
                    }
                }
            }
        }

        return $answer;
    }

    /** Web Analytics sites of the (single) account, kept in memory. */
    private function rum(string $method, string $rest, mixed $body): HttpResponse
    {
        $body = is_array($body) ? $body : [];

        if ($method === 'GET' && $rest === 'list') {
            return self::ok(array_values($this->rumSites));
        }

        if ($method === 'POST' && $rest === '') {
            $tag = substr(md5((string) ($body['zone_tag'] ?? '') . count($this->rumSites)), 0, 32);
            $this->rumSites[$tag] = ['site_tag' => $tag, 'auto_install' => (bool) ($body['auto_install'] ?? false), 'ruleset' => ['zone_tag' => (string) ($body['zone_tag'] ?? ''), 'enabled' => true]];

            return self::ok($this->rumSites[$tag]);
        }

        if ($method === 'PUT' && isset($this->rumSites[$rest])) {
            $this->rumSites[$rest]['auto_install'] = (bool) ($body['auto_install'] ?? false);

            return self::ok($this->rumSites[$rest]);
        }

        return self::error(404, 7000, 'No route for that URI');
    }

    private function zone(string $id): array
    {
        return ['id' => $id, 'name' => $this->zones[$id], 'status' => 'active', 'plan' => ['name' => 'Free Website'], 'account' => ['id' => self::ACCOUNT_ID, 'name' => 'Demo account']];
    }

    private function allows(string $permission): bool
    {
        return in_array($permission, (array) $this->permissions, true);
    }

    private static function noRuleset(): HttpResponse
    {
        return self::error(404, 10003, 'Could not find entrypoint ruleset in the given phase');
    }

    private static function denied(): HttpResponse
    {
        return self::error(403, 10000, 'Authentication error');
    }

    private static function ok(mixed $result, ?array $info = null): HttpResponse
    {
        $body = ['success' => true, 'errors' => [], 'messages' => [], 'result' => $result];

        if ($info !== null) {
            $body['result_info'] = $info;
        }

        return self::json(200, $body);
    }

    private static function error(int $status, int $code, string $message): HttpResponse
    {
        return self::json($status, ['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'messages' => [], 'result' => null]);
    }

    private static function json(int $status, array $body): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }
}
