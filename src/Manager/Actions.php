<?php

namespace Elcreator\aCloudflare\Manager;

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Analytics\WebAnalytics;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\TemplateScan;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Support\TurnstileKeys;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\Zones\ZoneMap;
use Illuminate\Container\Container;
use RuntimeException;

/**
 * Everything the module page and the eMCP tools may do, each behind its permission:
 * `acloudflare` to look, `acloudflare_manage` to purge or change anything. The page controllers
 * and the agent tools are thin mappings onto these methods, so both get the same rules.
 *
 * Permissions are asked of `evo()->hasPermission()`, i.e. the manager session (eMCP runs a call
 * as the token owner's session).
 */
final class Actions
{
    public const VIEW = 'acloudflare';

    public const MANAGE = 'acloudflare_manage';

    /** URLs one manual purge may name; more is a mistake, not a purge (use Purge Everything). */
    public const MAX_URLS = 500;

    private TokenStore $tokens;

    private ZoneMap $zones;

    public function __construct(?TokenStore $tokens = null, ?ZoneMap $zones = null, private ?Purger $purger = null)
    {
        $this->tokens = $tokens ?? self::resolve(TokenStore::class);
        $this->zones = $zones ?? self::resolve(ZoneMap::class);
    }

    public static function may(string $permission): bool
    {
        try {
            return function_exists('evo') && (bool) evo()->hasPermission($permission);
        } catch (\Throwable) {
            return false;
        }
    }

    /** @throws ActionException */
    public function authorize(string $permission): void
    {
        if (!self::may($permission)) {
            throw ActionException::forbidden();
        }
    }

    /**
     * What the page shows. Never calls Cloudflare: the token check is the cached one.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function status(int $jobs = 20): array
    {
        $this->authorize(self::VIEW);

        return Dashboard::build($this->tokens, $this->zones, $jobs) + ['may_manage' => self::may(self::MANAGE)];
    }

    /**
     * Purge URLs (absolute, or paths on the site / on `$host`) now, ignoring the merge window.
     *
     * @param mixed $urls a list, or text with one URL per line (any whitespace separates)
     * @return array{outcomes: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function purgeUrls(mixed $urls, ?string $host = null, string $reason = 'manager'): array
    {
        $this->authorize(self::MANAGE);

        $list = self::parseUrls($urls);
        $host = self::parseHost($host);

        return $this->send([['reason' => $reason, 'host' => $host, 'urls' => $list]]);
    }

    /**
     * Purge one document's URL now.
     *
     * @return array{outcomes: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function purgeDocument(mixed $id, string $reason = 'manager'): array
    {
        $this->authorize(self::MANAGE);

        $id = is_scalar($id) && preg_match('/^\d+$/', trim((string) $id)) ? (int) $id : 0;

        if ($id <= 0) {
            throw ActionException::invalid(['document' => Lang::get('purge_document_invalid')]);
        }

        $url = (new UrlBuilder())->forDocument($id);

        if ($url === null) {
            throw ActionException::invalid(['document' => Lang::get('cli_doc_no_url', ['id' => $id])]);
        }

        return $this->send([['reason' => $reason, 'document_id' => $id, 'urls' => [$url]]]);
    }

    /**
     * Purge Everything in every mapped zone, or in the zone of `$host`. Answers a pending
     * "layout changed" prompt too.
     *
     * @return array{outcomes: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function purgeEverything(?string $host = null, string $reason = 'manager'): array
    {
        $this->authorize(self::MANAGE);

        $result = $this->send([['reason' => $reason, 'host' => self::parseHost($host), 'everything' => true]]);
        State::forget(DocumentEvents::STATE_LAYOUT_PENDING);

        return $result;
    }

    /** @throws ActionException */
    public function dismissLayoutPending(): void
    {
        $this->authorize(self::MANAGE);
        State::forget(DocumentEvents::STATE_LAYOUT_PENDING);
    }

    /**
     * Write the token to `token.file` (mode 600) and drop the cached check. The answer carries
     * only the masked form.
     *
     * @return array<string, mixed> the new token block of the page
     * @throws ActionException
     */
    public function saveToken(mixed $token): array
    {
        $this->authorize(self::MANAGE);

        if (!is_string($token) || trim($token) === '') {
            throw ActionException::invalid(['token' => Lang::get('token_invalid_format')]);
        }

        try {
            $this->tokens->save($token);
        } catch (RuntimeException $e) {
            throw ActionException::invalid(['token' => $e->getMessage()]);
        }

        (new TokenCheck($this->tokens, $this->zones))->forget();

        return Dashboard::token($this->tokens);
    }

    /**
     * Save the Turnstile site key and secret to `turnstile.keys_file` (never the database).
     *
     * @return array<string, mixed> the Turnstile state as the page shows it
     * @throws ActionException
     */
    public function saveTurnstileKeys(mixed $siteKey, mixed $secret, ?TurnstileKeys $keys = null): array
    {
        $this->authorize(self::MANAGE);

        if (!is_string($siteKey) || !is_string($secret) || trim($siteKey) === '' || trim($secret) === '') {
            throw ActionException::invalid(['turnstile' => Lang::get('turnstile_keys_invalid')]);
        }

        $keys ??= new TurnstileKeys();

        try {
            $keys->save($siteKey, $secret);
        } catch (RuntimeException $e) {
            throw ActionException::invalid(['turnstile' => $e->getMessage()]);
        }

        return Dashboard::turnstile($keys);
    }

    /**
     * Verify the token and probe its permissions now (calls Cloudflare).
     *
     * @return array<string, mixed>|null the check as the page shows it
     * @throws ActionException
     */
    public function checkToken(): ?array
    {
        $this->authorize(self::MANAGE);

        return Dashboard::check((new TokenCheck($this->tokens, $this->zones))->run());
    }

    /**
     * Replace the zone map. Keys must be sites the map knows; ids are 32 hex characters or empty.
     *
     * @param mixed $zones site key => zone id
     * @param mixed $default zone id for unmapped hosts; null keeps the current one
     * @return list<array{key: string, hosts: list<string>, zone_id: string, explicit: string}>
     * @throws ActionException
     */
    public function saveZones(mixed $zones, mixed $default = null): array
    {
        $this->authorize(self::MANAGE);

        $stored = $this->zones->stored();
        // Not posted: keep the default the map has.
        $default ??= $stored['default'];

        $zones = is_array($zones) ? $zones : [];
        $known = array_column($this->zones->sites(), 'key');
        $errors = [];
        $clean = [];

        foreach ($zones as $key => $zone) {
            if (!in_array((string) $key, $known, true)) {
                $errors['zones.' . $key] = Lang::get('zones_unknown_site', ['site' => (string) $key]);
                continue;
            }

            if (!self::zoneIdOk($zone)) {
                $errors['zones.' . $key] = Lang::get('zones_invalid_id');
                continue;
            }

            $clean[(string) $key] = strtolower(trim((string) $zone));
        }

        if (!self::zoneIdOk($default)) {
            $errors['default'] = Lang::get('zones_invalid_id');
        }

        if ($errors !== []) {
            throw ActionException::invalid($errors);
        }

        // Hand-written keys the page does not list (extra hosts) survive a save from the page.
        foreach ($stored['zones'] as $key => $zone) {
            if (!in_array((string) $key, $known, true)) {
                $clean[(string) $key] = $zone;
            }
        }

        try {
            $this->zones->save($clean, strtolower(trim((string) $default)));
        } catch (RuntimeException) {
            throw new ActionException('store', Lang::get('zones_write_failed'), 500);
        }

        (new TokenCheck($this->tokens, $this->zones))->forget();

        return Dashboard::zoneEntries($this->zones);
    }

    /**
     * Turn the real visitor IP override on or off (core/custom/config/aCloudflare/realip.php).
     *
     * @return array<string, mixed> what the site sees after the change
     * @throws ActionException
     */
    public function setRealIp(mixed $enabled): array
    {
        $this->authorize(self::MANAGE);

        try {
            EdgeSettings::setEnabled(filter_var($enabled, FILTER_VALIDATE_BOOLEAN));
        } catch (RuntimeException) {
            throw new ActionException('store', Lang::get('realip_write_failed'), 500);
        }

        return WhatSiteSees::current();
    }

    /**
     * The cache rules as they would be sent, what was applied, and the person's own exclusions.
     * No API call.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function rules(): array
    {
        $this->authorize(self::VIEW);

        return Dashboard::rules($this->ruleSync());
    }

    /**
     * Create or update the package's cache rules now (calls Cloudflare).
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function applyRules(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->ruleSync()->apply(self::parseZone($zone)));
    }

    /**
     * Delete the package's cache rules (never anyone else's).
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function removeRules(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->ruleSync()->remove(self::parseZone($zone)));
    }

    /**
     * Replace the person's exclusions. When a rule is live, a re-sync is queued.
     *
     * @param mixed $paths, $cookies, $queryParams text (one per line) or lists
     * @return array{user: array<string, list<string>>, queued: bool}
     * @throws ActionException
     */
    public function saveBypass(mixed $paths, mixed $cookies, mixed $queryParams): array
    {
        $this->authorize(self::MANAGE);

        $input = ['paths' => $paths, 'cookies' => $cookies, 'query_params' => $queryParams];
        $clean = [];
        $errors = [];

        foreach ($input as $kind => $value) {
            $list = is_string($value) ? (preg_split('/[\r\n,]+/', $value) ?: []) : (is_array($value) ? $value : []);
            $clean[$kind] = [];

            foreach ($list as $item) {
                if (is_string($item) && trim($item) === '') {
                    continue;
                }

                $normal = BypassRegistry::normalize($kind, $item);

                if ($normal === null) {
                    $errors[$kind] = Lang::get('rules_bypass_invalid', ['value' => is_scalar($item) ? mb_substr((string) $item, 0, 100) : '?']);
                    continue 2;
                }

                $clean[$kind][] = $normal;
            }

            if (count($clean[$kind]) > 100) {
                $errors[$kind] = Lang::get('rules_bypass_too_many', ['max' => 100]);
            }
        }

        if ($errors !== []) {
            throw ActionException::invalid($errors);
        }

        BypassRegistry::saveUser($clean);

        $queued = false;

        if (array_filter(RuleSync::state(), static fn ($z) => ($z['active'] ?? false) === true) !== []) {
            try {
                Dispatcher::push(RuleSync::JOB, [], RuleSync::KEY, self::userId());
                $queued = true;
            } catch (\Throwable) {
                $queued = false;
            }
        }

        return ['user' => BypassRegistry::user(), 'queued' => $queued];
    }

    /**
     * The Doctor tab: the stored zone report, local origin checks and the stored network and
     * template results. No API or network call.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function doctor(): array
    {
        $this->authorize(self::VIEW);

        return Dashboard::doctor(self::may(self::MANAGE));
    }

    /**
     * Read every mapped zone's settings now (GET only) and store the report.
     *
     * @return array{zones: list<array<string, mixed>>}
     * @throws ActionException
     */
    public function runDoctor(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        $zone = self::parseZone($zone);

        if ($this->zones->zoneIds() === []) {
            throw new ActionException('nothing', Lang::get('rules_no_zone'), 422);
        }

        $this->doctorFor()->run($zone);

        return ['zones' => ZoneDoctor::report(true)];
    }

    /**
     * Set one recommended zone setting. Only the key is taken from the caller; the value is the
     * doctor's own.
     *
     * @return array<string, mixed> the fix outcome (`status` fixed|unchanged|read_only|unavailable|failed)
     * @throws ActionException
     */
    public function fixSetting(mixed $zone, mixed $key): array
    {
        $this->authorize(self::MANAGE);

        $zone = self::parseZone($zone);

        if ($zone === null) {
            throw ActionException::invalid(['zone' => Lang::get('zones_invalid_id')]);
        }

        if (!is_string($key) || !isset(ZoneDoctor::RECOMMENDATIONS[$key])) {
            throw ActionException::invalid(['key' => Lang::get('doctor_invalid_key')]);
        }

        try {
            return $this->doctorFor()->fix($zone, $key);
        } catch (\InvalidArgumentException $e) {
            throw ActionException::invalid(match ($e->getMessage()) {
                'zone' => ['zone' => Lang::get('doctor_invalid_zone')],
                'unchecked' => ['key' => Lang::get('doctor_invalid_unchecked')],
                default => ['key' => Lang::get('doctor_invalid_key')],
            });
        }
    }

    /**
     * Fetch the site through Cloudflare and look up the www name now; the outcome is stored.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function checkOrigin(): array
    {
        $this->authorize(self::MANAGE);

        return OriginCheck::make()->network();
    }

    /**
     * Scan templates, chunks and snippets for output that must not be edge-cached; stored.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function scanTemplates(): array
    {
        $this->authorize(self::MANAGE);

        $scan = (new TemplateScan())->scan() + ['checked_at' => date(DATE_ATOM)];
        State::put(Dashboard::TEMPLATE_SCAN, $scan);

        return $scan;
    }

    /**
     * Fetch the GraphQL Analytics figures of every mapped zone (or one) now and store them.
     *
     * @return array{zones: list<array<string, mixed>>, analytics: array<string, mixed>}
     * @throws ActionException
     */
    public function refreshAnalytics(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        $zone = self::parseZone($zone);

        if ($this->zones->zoneIds() === []) {
            throw new ActionException('nothing', Lang::get('rules_no_zone'), 422);
        }

        $results = $this->graphql()->refresh($zone, true);

        return ['zones' => $results, 'analytics' => Dashboard::analytics($this->zones)];
    }

    /**
     * Turn Cloudflare Web Analytics (automatic RUM beacon) on or off for a zone.
     *
     * @return array<string, mixed> outcome with `status` enabled|disabled|read_only|failed
     * @throws ActionException
     */
    public function setWebAnalytics(mixed $zone, mixed $enabled): array
    {
        $this->authorize(self::MANAGE);

        $zone = self::parseZone($zone);

        if ($zone === null) {
            throw ActionException::invalid(['zone' => Lang::get('zones_invalid_id')]);
        }

        $on = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($on === null) {
            throw ActionException::invalid(['enabled' => Lang::get('analytics_rum_invalid')]);
        }

        try {
            $web = self::bound(WebAnalytics::class) ?? new WebAnalytics(null, $this->zones, $this->tokens);

            return $web->toggle($zone, $on) + ['vitals' => WebAnalytics::aAnalyticsCollectsVitals()];
        } catch (\InvalidArgumentException) {
            throw ActionException::invalid(['zone' => Lang::get('doctor_invalid_zone')]);
        }
    }

    private function graphql(): GraphQl
    {
        return self::bound(GraphQl::class) ?? new GraphQl(null, $this->zones, $this->tokens);
    }

    /** A test seam: the container's instance when one is bound. */
    private static function bound(string $class): ?object
    {
        try {
            $container = Container::getInstance();

            return $container->bound($class) ? $container->make($class) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function doctorFor(): ZoneDoctor
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(ZoneDoctor::class)) {
                return $container->make(ZoneDoctor::class);
            }
        } catch (\Throwable) {
        }

        return new ZoneDoctor(null, $this->zones, $this->tokens);
    }

    private function ruleSync(): RuleSync
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(RuleSync::class)) {
                return $container->make(RuleSync::class);
            }
        } catch (\Throwable) {
        }

        return new RuleSync(null, $this->zones, null, null, $this->tokens);
    }

    /** @return array{zones: list<array<string, mixed>>, failed: int} */
    private static function ruleOutcome(array $results): array
    {
        if ($results === []) {
            throw new ActionException('nothing', Lang::get('rules_no_zone'), 422);
        }

        return ['zones' => $results, 'failed' => count(array_filter($results, static fn ($r) => $r['status'] === 'failed'))];
    }

    /** @throws ActionException */
    private static function parseZone(mixed $zone): ?string
    {
        if ($zone === null || $zone === '') {
            return null;
        }

        if (!is_string($zone) || !preg_match('/^[a-f0-9]{32}$/i', trim($zone))) {
            throw ActionException::invalid(['zone' => Lang::get('zones_invalid_id')]);
        }

        return strtolower(trim($zone));
    }

    private static function userId(): int
    {
        try {
            return function_exists('evo') ? (int) evo()->getLoginUserID('mgr') : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * @param list<array<string, mixed>> $requests
     * @return array{outcomes: list<array<string, mixed>>, failed: int}
     */
    private function send(array $requests): array
    {
        $purger = $this->purger ?? self::resolve(Purger::class);
        $outcomes = $purger->purge($requests, true);

        if ($outcomes === []) {
            throw new ActionException('nothing', Lang::get('cli_nothing_purged'), 422);
        }

        $failed = count(array_filter($outcomes, static fn (array $o) => $o['status'] === 'failed'));

        return ['outcomes' => $outcomes, 'failed' => $failed];
    }

    /**
     * @return list<string>
     * @throws ActionException
     */
    public static function parseUrls(mixed $input): array
    {
        if (is_string($input)) {
            $input = preg_split('/\s+/', $input) ?: [];
        }

        if (!is_array($input)) {
            throw ActionException::invalid(['urls' => Lang::get('purge_urls_required')]);
        }

        $urls = [];

        foreach ($input as $url) {
            if (!is_scalar($url)) {
                throw ActionException::invalid(['urls' => Lang::get('purge_url_invalid', ['url' => '?'])]);
            }

            $url = trim((string) $url);

            if ($url === '') {
                continue;
            }

            if (!preg_match('#^(/|https?://[^/\s?\#]+)#i', $url) || preg_match('/[\x00-\x20\x7f]/', $url)) {
                throw ActionException::invalid(['urls' => Lang::get('purge_url_invalid', ['url' => mb_substr($url, 0, 200)])]);
            }

            $urls[] = $url;
        }

        $urls = array_values(array_unique($urls));

        if ($urls === []) {
            throw ActionException::invalid(['urls' => Lang::get('purge_urls_required')]);
        }

        if (count($urls) > self::MAX_URLS) {
            throw ActionException::invalid(['urls' => Lang::get('purge_too_many', ['max' => self::MAX_URLS])]);
        }

        return $urls;
    }

    /** @throws ActionException */
    private static function parseHost(mixed $host): ?string
    {
        if ($host === null || $host === '') {
            return null;
        }

        $clean = is_string($host) ? ZoneMap::host($host) : '';

        if ($clean === '' || !preg_match('/^[a-z0-9.-]+$/', $clean)) {
            throw ActionException::invalid(['host' => Lang::get('purge_host_invalid')]);
        }

        return $clean;
    }

    private static function zoneIdOk(mixed $zone): bool
    {
        if (!is_scalar($zone) && $zone !== null) {
            return false;
        }

        $zone = trim((string) $zone);

        return $zone === '' || (bool) preg_match('/^[a-f0-9]{32}$/i', $zone);
    }

    /**
     * @template T
     * @param class-string<T> $class
     * @return T
     */
    private static function resolve(string $class): object
    {
        try {
            $container = Container::getInstance();

            if ($container->bound($class)) {
                return $container->make($class);
            }
        } catch (\Throwable) {
            // No container: a plain instance below.
        }

        return new $class();
    }
}
