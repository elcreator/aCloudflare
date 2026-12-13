<?php

namespace Elcreator\aCloudflare\Security;

use Elcreator\aCloudflare\Support\Paths;
use Elcreator\aCloudflare\Api\ApiException;
use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Rules\PhaseRules;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeRanges;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;

/**
 * Manager protection templates as WAF custom rules, plus the login rate limiting rule.
 *
 * Templates (chosen on the Security tab, stored in acf_state `waf_settings`): a country / IP
 * allowlist for `/manager`, a block of common probes, and the login rate limit. A skip rule always
 * goes first for the paths third parties call (package adapters and
 * `aCloudflare.CollectBypass` listeners of the bypass registry; never the core's `/manager`, the
 * documents or the person's list, and never cookies or query strings a visitor could send), so
 * webhooks and SSO keep working behind the allowlist, the rate limit and "I'm Under Attack".
 *
 * `preview()` builds the rules locally (no API call); `apply()` sends exactly those through
 * {@see PhaseRules}, which only ever touches rules carrying one of {@see REFS}.
 */
class WafTemplates
{
    public const SETTINGS = 'waf_settings';

    public const STATE = 'waf_templates';

    public const PHASE_CUSTOM = 'http_request_firewall_custom';

    /** Rate limiting phase (UNVERIFIED name on Free). */
    public const PHASE_RATELIMIT = 'http_ratelimit';

    public const REF_SKIP = 'acloudflare_skip';

    public const REF_ALLOW = 'acloudflare_manager_allow';

    public const REF_PROBES = 'acloudflare_probes';

    public const REF_LOGIN = 'acloudflare_login_rate';

    /** phase => refs the package owns there. */
    public const REFS = [
        self::PHASE_CUSTOM => [self::REF_SKIP, self::REF_ALLOW, self::REF_PROBES],
        self::PHASE_RATELIMIT => [self::REF_LOGIN],
    ];

    public const TEMPLATES = ['allowlist', 'probes', 'login_rate'];

    /** Exact paths, or prefixes with a trailing `*`. */
    public const PROBES = ['/wp-login.php', '/xmlrpc.php', '/.env*', '/.git*'];

    /** Visitor country field (older name `ip.geoip.country`; UNVERIFIED which one Free takes). */
    public const COUNTRY_FIELD = 'ip.src.country';

    /**
     * What the skip rule skips besides the rest of the custom rules: rate limiting, and the
     * legacy products behind security level ("I'm Under Attack"), browser integrity check,
     * user-agent blocking, hotlink protection and zone lockdown. UNVERIFIED against the API.
     */
    public const SKIP_PARAMETERS = [
        'ruleset' => 'current',
        'phases' => ['http_ratelimit'],
        'products' => ['securityLevel', 'bic', 'uaBlock', 'hot', 'zoneLockdown'],
    ];

    /** The login POST path (default login.tpl posts to `?a=0` relative to the manager folder, `MGR_DIR`); other manager POSTs go to index.php. */
    public static function loginPath(): string
    {
        return Paths::managerUri() . '/';
    }

    /** The manager itself, exactly: a bare prefix would also match /management or /managers.html. */
    public static function managerClause(): string
    {
        $manager = Paths::managerUri();

        return '(http.request.uri.path eq ' . CacheRuleBuilder::quote($manager) . ' or starts_with(http.request.uri.path, ' . CacheRuleBuilder::quote($manager . '/') . '))';
    }

    /** Bypass registry sources that are not third parties calling in. */
    private const NOT_THIRD_PARTY = ['core', 'marketing', 'user'];

    public function __construct(
        private ?Client $client = null,
        private ?ZoneMap $zones = null,
        private ?BypassRegistry $registry = null,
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
     * The chosen templates; everything off until a person turns it on.
     *
     * @return array{allowlist: array{enabled: bool, ips: list<string>, countries: list<string>}, probes: array{enabled: bool}, login_rate: array{enabled: bool}}
     */
    public static function settings(): array
    {
        $stored = State::get(self::SETTINGS, []);
        $stored = is_array($stored) ? $stored : [];
        $allow = is_array($stored['allowlist'] ?? null) ? $stored['allowlist'] : [];

        return [
            'allowlist' => [
                'enabled' => ($allow['enabled'] ?? false) === true,
                'ips' => array_values(array_filter(array_map(self::network(...), (array) ($allow['ips'] ?? [])))),
                'countries' => array_values(array_filter(array_map(self::country(...), (array) ($allow['countries'] ?? [])))),
            ],
            'probes' => ['enabled' => ($stored['probes']['enabled'] ?? false) === true],
            'login_rate' => ['enabled' => ($stored['login_rate']['enabled'] ?? false) === true],
        ];
    }

    /**
     * Validate the templates (the caller stores them under {@see SETTINGS}). Nothing is sent.
     *
     * @param array<string, mixed> $input `allowlist` (bool), `ips` / `countries` (text or list), `probes`, `login_rate` (bool)
     * @return array{0: array<string, mixed>|null, 1: array<string, string>} the clean settings, or the errors
     */
    public static function validate(array $input): array
    {
        $errors = [];
        $lists = [];

        foreach (['ips' => self::network(...), 'countries' => self::country(...)] as $kind => $clean) {
            $value = $input[$kind] ?? [];
            $items = is_string($value) ? (preg_split('/[\s,]+/', $value) ?: []) : (is_array($value) ? $value : []);
            $lists[$kind] = [];

            foreach ($items as $item) {
                if (is_string($item) && trim($item) === '') {
                    continue;
                }

                $normal = is_scalar($item) ? $clean((string) $item) : null;

                if ($normal === null) {
                    $errors[$kind] = Lang::get($kind === 'ips' ? 'waf_ip_invalid' : 'waf_country_invalid', ['value' => is_scalar($item) ? mb_substr((string) $item, 0, 60) : '?']);
                    continue 2;
                }

                $lists[$kind][] = $normal;
            }

            $lists[$kind] = array_values(array_unique($lists[$kind]));

            if (count($lists[$kind]) > 100) {
                $errors[$kind] = Lang::get('rules_bypass_too_many', ['max' => 100]);
            }
        }

        $on = static fn (string $key): bool => filter_var($input[$key] ?? false, FILTER_VALIDATE_BOOLEAN);

        if ($on('allowlist') && $errors === [] && $lists['ips'] === [] && $lists['countries'] === []) {
            $errors['allowlist'] = Lang::get('waf_allowlist_empty');
        }

        if ($errors !== []) {
            return [null, $errors];
        }

        return [[
            'allowlist' => ['enabled' => $on('allowlist'), 'ips' => $lists['ips'], 'countries' => $lists['countries']],
            'probes' => ['enabled' => $on('probes')],
            'login_rate' => ['enabled' => $on('login_rate')],
        ], []];
    }

    /**
     * What apply() would send, per zone and phase. No API call.
     *
     * @return list<array{zone: string, hosts: list<string>, phases: array<string, list<array<string, mixed>>>, skip_paths: list<string>, hash: string}>
     */
    public function preview(?string $zone = null): array
    {
        $settings = self::settings();
        $rate = Config::loginRate();
        $plans = [];

        foreach ($this->sync()->zoneHosts() as $id => $hosts) {
            if ($zone !== null && $zone !== $id) {
                continue;
            }

            $custom = [];
            $limit = [];

            if ($settings['allowlist']['enabled'] && ($settings['allowlist']['ips'] !== [] || $settings['allowlist']['countries'] !== [])) {
                $custom[] = self::allowRule($hosts, $settings['allowlist']['ips'], $settings['allowlist']['countries']);
            }

            if ($settings['probes']['enabled']) {
                $custom[] = self::probesRule($hosts);
            }

            if ($settings['login_rate']['enabled']) {
                $limit[] = self::loginRule($rate['requests'], $rate['period'], $rate['timeout']);
            }

            // Always, not only with a template: the skip also exempts these paths from "I'm Under Attack".
            $skip = $this->thirdPartyPaths($id, $hosts);

            if ($skip !== []) {
                array_unshift($custom, self::skipRule($hosts, $skip));
            }

            $phases = [self::PHASE_CUSTOM => $custom, self::PHASE_RATELIMIT => $limit];
            $plans[] = ['zone' => $id, 'hosts' => $hosts, 'phases' => $phases, 'skip_paths' => $skip, 'hash' => self::hash($phases)];
        }

        return $plans;
    }

    /**
     * Send the previewed rules to every mapped zone (or one); only the package's rules change.
     *
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string}>
     */
    public function apply(?string $zone = null): array
    {
        $results = [];

        foreach ($this->preview($zone) as $plan) {
            $results[] = $this->applyZone($plan['zone'], $plan['phases'], $plan['hash']);
        }

        return $results;
    }

    /**
     * Delete the package's WAF and rate limiting rules (never anyone else's).
     *
     * @return list<array{zone: string, status: string, changes: array<string, string>, error?: string}>
     */
    public function remove(?string $zone = null): array
    {
        $results = [];

        foreach (array_keys($this->sync()->zoneHosts()) as $id) {
            if ($zone === null || $zone === $id) {
                $results[] = $this->applyZone($id, [self::PHASE_CUSTOM => [], self::PHASE_RATELIMIT => []], null);
            }
        }

        return $results;
    }

    /** @return array<string, array<string, mixed>> zone id => what was applied */
    public static function state(): array
    {
        $state = State::get(self::STATE);

        return is_array($state['zones'] ?? null) ? $state['zones'] : [];
    }

    /**
     * Whether the current visitor would still reach /manager under the allowlist: false = they
     * would lock themselves out, null = cannot tell (no request address, or a country list
     * without a known visitor country).
     *
     * Behind Cloudflare without the real-IP override the peer is an edge address: then the
     * visitor is `CF-Connecting-IP` (believed only from a peer inside the ranges).
     *
     * @param array<string, mixed> $server
     * @param list<string>|null $ranges Cloudflare ranges (test seam)
     */
    public static function coversVisitor(array $settings, array $server, ?array $ranges = null): ?bool
    {
        $allow = $settings['allowlist'] ?? [];

        if (($allow['enabled'] ?? false) !== true) {
            return true;
        }

        $ip = EdgeEnvironment::ip((string) ($server['REMOTE_ADDR'] ?? ''));

        if ($ip !== null && !isset($server['CF_PEER_ADDR']) && EdgeEnvironment::inRanges($ip, $ranges ?? EdgeRanges::load())) {
            $ip = EdgeEnvironment::ip((string) ($server['HTTP_CF_CONNECTING_IP'] ?? ''));
        }

        if ($ip !== null && EdgeEnvironment::inRanges($ip, (array) ($allow['ips'] ?? []))) {
            return true;
        }

        $country = strtoupper(trim((string) ($server['HTTP_CF_IPCOUNTRY'] ?? '')));

        if (($allow['countries'] ?? []) !== [] && preg_match('/^[A-Z]{2}$/', $country) && $country !== 'XX') {
            return in_array($country, $allow['countries'], true);
        }

        if ($ip === null || ($allow['countries'] ?? []) !== []) {
            return null;
        }

        return false;
    }

    /** @param array<string, list<array<string, mixed>>> $phases */
    public static function hash(array $phases): string
    {
        $flat = [];

        foreach ($phases as $phase => $rules) {
            $flat[$phase] = array_map([PhaseRules::class, 'comparable'], $rules);
        }

        return substr(sha1((string) json_encode($flat)), 0, 16);
    }

    /**
     * @param list<string> $hosts
     * @param list<string> $paths
     * @return array<string, mixed>
     */
    public static function skipRule(array $hosts, array $paths): array
    {
        return [
            'ref' => self::REF_SKIP,
            'description' => CacheRuleBuilder::DESCRIPTION_PREFIX . 'skip security for paths third parties call, managed by the aCloudflare package',
            'expression' => '(' . self::hostClause($hosts) . ' and ' . self::pathClause($paths) . ')',
            'action' => 'skip',
            'action_parameters' => self::SKIP_PARAMETERS,
            'enabled' => true,
        ];
    }

    /**
     * @param list<string> $hosts
     * @param list<string> $ips validated addresses / CIDR ranges
     * @param list<string> $countries validated ISO codes
     * @return array<string, mixed>
     */
    public static function allowRule(array $hosts, array $ips, array $countries): array
    {
        $allowed = [];

        if ($ips !== []) {
            $allowed[] = 'ip.src in {' . implode(' ', $ips) . '}';
        }

        if ($countries !== []) {
            $allowed[] = self::COUNTRY_FIELD . ' in ' . self::set($countries);
        }

        return [
            'ref' => self::REF_ALLOW,
            'description' => CacheRuleBuilder::DESCRIPTION_PREFIX . 'manager allowlist, managed by the aCloudflare package',
            'expression' => '(' . self::hostClause($hosts) . ' and ' . self::managerClause() . ' and not (' . implode(' or ', $allowed) . '))',
            'action' => 'block',
            'enabled' => true,
        ];
    }

    /**
     * @param list<string> $hosts
     * @return array<string, mixed>
     */
    public static function probesRule(array $hosts): array
    {
        return [
            'ref' => self::REF_PROBES,
            'description' => CacheRuleBuilder::DESCRIPTION_PREFIX . 'block common probes, managed by the aCloudflare package',
            'expression' => '(' . self::hostClause($hosts) . ' and ' . self::pathClause(self::PROBES) . ')',
            'action' => 'block',
            'enabled' => true,
        ];
    }

    /**
     * Zone-wide, path and method only: the fields a Free rate limiting rule can match on are
     * narrow (UNVERIFIED that `http.request.method` is among them).
     *
     * @return array<string, mixed>
     */
    public static function loginRule(int $requests, int $period, int $timeout): array
    {
        return [
            'ref' => self::REF_LOGIN,
            'description' => CacheRuleBuilder::DESCRIPTION_PREFIX . 'manager login rate limit, managed by the aCloudflare package',
            'expression' => '(http.request.method eq "POST" and http.request.uri.path eq ' . CacheRuleBuilder::quote(self::loginPath()) . ')',
            'action' => 'block',
            'ratelimit' => [
                'characteristics' => ['cf.colo.id', 'ip.src'],
                'period' => $period,
                'requests_per_period' => $requests,
                'mitigation_timeout' => $timeout,
            ],
            'enabled' => true,
        ];
    }

    /** An IPv4/IPv6 address or CIDR range in canonical text, or null. */
    public static function network(mixed $value): ?string
    {
        $value = trim((string) $value);
        $parsed = EdgeEnvironment::parseCidr($value);

        if ($parsed === null) {
            return null;
        }

        [$packed, $bits] = $parsed;
        $address = (string) inet_ntop($packed);

        return str_contains($value, '/') ? $address . '/' . $bits : $address;
    }

    /** An ISO 3166-1 alpha-2 code, upper case, or null. */
    public static function country(mixed $value): ?string
    {
        $value = strtoupper(trim((string) $value));

        return preg_match('/^[A-Z]{2}$/', $value) && $value !== 'XX' ? $value : null;
    }

    /**
     * Paths from bypass sources that are third parties calling in.
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    public function thirdPartyPaths(string $zone, array $hosts): array
    {
        $paths = [];

        foreach ($this->registry()->collect($zone, $hosts)['sources'] as $name => $entries) {
            if (!in_array((string) $name, self::NOT_THIRD_PARTY, true)) {
                $paths = [...$paths, ...$entries['paths']];
            }
        }

        // A third party may not claim the manager (or a prefix covering it): the skip would cancel the allowlist.
        $manager = Paths::managerUri();
        $inManager = static fn (string $p): bool => $p === $manager || str_starts_with($p, $manager . '/');
        $paths = array_filter(array_unique($paths), static fn ($p) => str_ends_with($p, '*')
            ? !str_starts_with($manager . '/', substr($p, 0, -1)) && !$inManager(substr($p, 0, -1))
            : !$inManager($p));
        sort($paths);

        return array_values($paths);
    }

    /** @param array<string, list<array<string, mixed>>> $phases */
    private function applyZone(string $zone, array $phases, ?string $hash): array
    {
        $writer = new PhaseRules($this->client());
        $changes = [];
        $errors = [];
        $foreign = 0;

        foreach ($phases as $phase => $rules) {
            try {
                $result = $writer->sync($zone, $phase, $rules, self::REFS[$phase]);
                $changes += $result['changes'];

                if ($phase === self::PHASE_RATELIMIT) {
                    $foreign = $result['foreign'];
                }
            } catch (ApiException $e) {
                $errors[] = $e->getMessage();
            }
        }

        $refs = [];

        foreach ($phases as $rules) {
            foreach ($rules as $rule) {
                $refs[] = $rule['ref'];
            }
        }

        $state = State::get(self::STATE);
        $state = is_array($state) ? $state : [];
        $state['zones'] = is_array($state['zones'] ?? null) ? $state['zones'] : [];
        $previous = $state['zones'][$zone] ?? [];
        // A failed phase leaves the hash unknown, so the page shows "out of date" and offers another try.
        $state['zones'][$zone] = [
            'hash' => $errors === [] ? $hash : null,
            'refs' => $errors === [] ? $refs : ($previous['refs'] ?? []),
            'foreign_ratelimit' => $foreign,
            'error' => $errors === [] ? null : implode(' ', $errors),
            'applied_at' => date(DATE_ATOM),
        ];
        State::put(self::STATE, $state);

        $result = ['zone' => $zone, 'status' => $errors !== [] ? 'failed' : ($changes !== [] ? 'changed' : 'unchanged'), 'changes' => $changes];

        return $errors !== [] ? $result + ['error' => implode(' ', $errors)] : $result;
    }

    /** @param list<string> $paths */
    private static function pathClause(array $paths): string
    {
        $exact = [];
        $parts = [];

        foreach ($paths as $path) {
            if (str_ends_with($path, '*')) {
                $parts[] = 'starts_with(http.request.uri.path, ' . CacheRuleBuilder::quote(substr($path, 0, -1)) . ')';
            } else {
                $exact[] = $path;
            }
        }

        if ($exact !== []) {
            array_unshift($parts, count($exact) === 1 ? 'http.request.uri.path eq ' . CacheRuleBuilder::quote($exact[0]) : 'http.request.uri.path in ' . self::set($exact));
        }

        return count($parts) === 1 ? $parts[0] : '(' . implode(' or ', $parts) . ')';
    }

    /** @param list<string> $hosts */
    private static function hostClause(array $hosts): string
    {
        return count($hosts) === 1 ? 'http.host eq ' . CacheRuleBuilder::quote($hosts[0]) : 'http.host in ' . self::set($hosts);
    }

    /** @param list<string> $values */
    private static function set(array $values): string
    {
        return '{' . implode(' ', array_map([CacheRuleBuilder::class, 'quote'], $values)) . '}';
    }

    private function sync(): RuleSync
    {
        return new RuleSync($this->client(), $this->zones(), $this->registry(), null, $this->tokens);
    }

    private function client(): Client
    {
        return $this->client ??= Client::make($this->tokens);
    }

    private function zones(): ZoneMap
    {
        return $this->zones ??= new ZoneMap();
    }

    private function registry(): BypassRegistry
    {
        return $this->registry ??= new BypassRegistry();
    }
}
