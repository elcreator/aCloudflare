<?php

namespace Elcreator\aCloudflare\Manager;

use Elcreator\aCloudflare\Analytics\GraphQl;
use Elcreator\aCloudflare\Analytics\WebAnalytics;
use Elcreator\aCloudflare\Api\TokenCheck;
use Elcreator\aCloudflare\Doctor\OriginCheck;
use Elcreator\aCloudflare\Doctor\TemplateScan;
use Elcreator\aCloudflare\Doctor\ZoneDoctor;
use Elcreator\aCloudflare\Edge\IpActions;
use Elcreator\aCloudflare\Edge\Suggestions;
use Elcreator\aCloudflare\Listeners\DocumentEvents;
use Elcreator\aCloudflare\Purge\Purger;
use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Redirects\RedirectList;
use Elcreator\aCloudflare\Redirects\RedirectSync;
use Elcreator\aCloudflare\Redirects\Sources;
use Elcreator\aCloudflare\Redirects\NotFoundSuggestions;
use Elcreator\aCloudflare\Rules\BypassRegistry;
use Elcreator\aCloudflare\Rules\CacheRuleBuilder;
use Elcreator\aCloudflare\Rules\Overrides;
use Elcreator\aCloudflare\Rules\PathPlan;
use Elcreator\aCloudflare\Rules\RuleSync;
use Elcreator\aCloudflare\Security\Panic;
use Elcreator\aCloudflare\Security\Toggles;
use Elcreator\aCloudflare\Security\WafTemplates;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\EdgeEnvironment;
use Elcreator\aCloudflare\Support\EdgeSettings;
use Elcreator\aCloudflare\Support\Lang;
use Elcreator\aCloudflare\Support\State;
use Elcreator\aCloudflare\Support\TokenStore;
use Elcreator\aCloudflare\Support\TurnstileKeys;
use Elcreator\aCloudflare\Support\WhatSiteSees;
use Elcreator\aCloudflare\Zones\ZoneDetector;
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
     * Find the zones of sites that have none in the list the token can read (calls Cloudflare).
     *
     * @param bool $quiet along with a token check: what could not be found is no error
     * @return array{found: array<string, string>, message: ?string} found: site key => zone name
     * @throws ActionException
     */
    public function detectZones(bool $quiet = false): array
    {
        $this->authorize(self::MANAGE);

        try {
            $result = (self::bound(ZoneDetector::class) ?? new ZoneDetector($this->zones, $this->tokens))->run();
        } catch (RuntimeException) {
            if ($quiet) {
                return ['found' => [], 'message' => Lang::get('zones_write_failed')];
            }

            throw new ActionException('store', Lang::get('zones_write_failed'), 500);
        }

        $parts = [];

        if ($result['found'] !== []) {
            (new TokenCheck($this->tokens, $this->zones))->forget();
            $parts[] = Lang::get('zones_found', ['zones' => implode(', ', array_unique($result['found']))]);
        }

        if ($result['unmatched'] !== []) {
            $parts[] = Lang::get('zones_unmatched', ['hosts' => implode(', ', $result['unmatched'])]);
            $parts[] = $result['visible'] !== []
                ? Lang::get('zones_visible', ['zones' => implode(', ', array_slice($result['visible'], 0, 10))])
                : Lang::get('zones_none_visible');
        }

        if ($result['status'] !== 'ok') {
            // The check that follows reports a bad token by itself.
            $parts = $quiet ? [] : [match ($result['status']) {
                'nothing' => Lang::get('zones_detect_nothing'),
                'no_token' => Lang::get('zones_detect_no_token'),
                'denied' => Lang::get('zones_detect_denied', ['error' => (string) $result['error']]),
                default => Lang::get('zones_detect_failed', ['error' => (string) $result['error']]),
            }];
        }

        $message = $parts !== [] ? implode(' ', $parts) : null;

        if (!$quiet && $result['found'] === [] && $result['status'] !== 'nothing') {
            throw ActionException::invalid(['zones' => (string) $message]);
        }

        return ['found' => $result['found'], 'message' => $message];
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

            if (count($clean[$kind]) > 1000) {
                $errors[$kind] = Lang::get('rules_bypass_too_many', ['max' => 1000]);
            }
        }

        if ($errors !== []) {
            throw ActionException::invalid($errors);
        }

        BypassRegistry::saveUser($clean);

        return ['user' => BypassRegistry::user(), 'queued' => $this->queueRuleSync()];
    }

    /**
     * One click on a part of the HTML rule. `cache`: what `value` matches is cached by Cloudflare
     * (the person's own line goes, a line from another source is overridden). `exclude`: it is
     * not cached (an override goes, else the person's list gets the line). Paths are matched as
     * written: an exact path, or a prefix ending in `*`.
     *
     * @return array{status: string, queued: bool}
     * @throws ActionException
     */
    public function toggleRulePart(mixed $op, mixed $kind, mixed $value): array
    {
        $this->authorize(self::MANAGE);

        $op = is_string($op) ? $op : '';
        $kind = is_string($kind) ? $kind : '';

        if (!in_array($op, ['cache', 'exclude'], true) || !in_array($kind, BypassRegistry::KINDS, true)) {
            throw ActionException::invalid(['op' => Lang::get('rules_part_invalid')]);
        }

        $value = BypassRegistry::normalize($kind, $value);

        if ($value === null) {
            throw ActionException::invalid(['value' => Lang::get('rules_bypass_invalid', ['value' => '?'])]);
        }

        if ($op === 'cache' && BypassRegistry::locked($kind, $value)) {
            throw ActionException::invalid(['value' => Lang::get('rules_part_core', ['value' => $value])]);
        }

        $user = BypassRegistry::user();
        $overrides = Overrides::get();
        $slot = $kind === 'paths' ? 'cache' : $kind;

        if ($op === 'cache') {
            $user[$kind] = array_values(array_diff($user[$kind], [$value]));

            if ($this->listedElsewhere($kind, $value, $overrides[$slot], $user[$kind])) {
                $overrides[$slot][] = $value;
            }
        } else {
            $overrides[$slot] = array_values(array_diff($overrides[$slot], [$value]));

            if (!$this->listedElsewhere($kind, $value, $overrides[$slot], $user[$kind])) {
                $user[$kind][] = $value;
            }
        }

        BypassRegistry::saveUser($user);
        Overrides::put($overrides);

        return ['status' => $op === 'cache' ? 'cached' : 'not_cached', 'queued' => $this->queueRuleSync()];
    }

    /**
     * Whether Cloudflare caches a path in each zone, and the line that decides it. No API call.
     *
     * @return array{path: string, zones: list<array{zone: string, cached: bool, reason: string, entry: ?string, mode: string}>}
     * @throws ActionException
     */
    public function checkRulePath(mixed $path): array
    {
        $this->authorize(self::VIEW);

        $raw = is_string($path) ? trim($path) : '';

        if (preg_match('#^https?://#i', $raw)) {
            $raw = (string) parse_url($raw, PHP_URL_PATH);
        }

        $raw = '/' . ltrim($raw, '/');

        if (strlen($raw) > 2000 || preg_match('/[\x00-\x20\x7f"\\\\]/', $raw)) {
            throw ActionException::invalid(['path' => Lang::get('rules_bypass_invalid', ['value' => mb_substr($raw, 0, 100)])]);
        }

        $zones = [];

        foreach ($this->ruleSync()->preview() as $plan) {
            $zones[] = ['zone' => $plan['zone'], 'mode' => $plan['mode']] + PathPlan::status($plan, $raw);
        }

        return ['path' => $raw, 'zones' => $zones];
    }

    /**
     * Whether a source other than the person's list asks for this entry (or, for an exact path,
     * covers it with a prefix), not counting the entries taken out in `$overridden`. The person's
     * own lines are `$own`; their sLang twins count as listed elsewhere.
     *
     * @param list<string> $overridden
     * @param list<string> $own
     */
    private function listedElsewhere(string $kind, string $value, array $overridden, array $own): bool
    {
        try {
            $sources = $this->ruleSync()->registry()->collect()['sources'];
        } catch (\Throwable) {
            return true;
        }

        foreach ($sources as $name => $entries) {
            foreach ($entries[$kind] ?? [] as $entry) {
                if (in_array($entry, $overridden, true) || ($name === 'user' && (in_array($entry, $own, true) || in_array($entry, BypassRegistry::user()[$kind], true)))) {
                    continue;
                }

                if ($entry === $value || ($kind === 'paths' && !str_ends_with($value, '*') && CacheRuleBuilder::covers($entry, $value))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** When a rule is live, a re-sync goes through the queue. */
    private function queueRuleSync(): bool
    {
        if (array_filter(RuleSync::state(), static fn ($z) => ($z['active'] ?? false) === true) === []) {
            return false;
        }

        try {
            Dispatcher::push(RuleSync::JOB, [], RuleSync::KEY, self::userId());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The Redirects tab: sources, the rules per zone as they would be sent, what was applied, the
     * package list and 404 suggestions. No API call.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function redirects(): array
    {
        $this->authorize(self::VIEW);

        return Dashboard::redirects($this->redirectSync(), self::may(self::MANAGE));
    }

    /**
     * Add (or replace the target of) a redirect in the package list.
     *
     * @return array{id: int, queued: bool}
     * @throws ActionException
     */
    public function saveRedirect(mixed $old, mixed $target, mixed $status = 301, mixed $host = null): array
    {
        $this->authorize(self::MANAGE);

        [$path, $url, $code, $oldHost] = self::redirectInput($old, $target, $status);
        $host = self::parseHost($host) ?? $oldHost;
        $id = RedirectList::put($host, $path, $url, $code, 'manual');

        return ['id' => $id, 'queued' => $this->queueRedirects()];
    }

    /**
     * @return array{deleted: bool, queued: bool}
     * @throws ActionException
     */
    public function deleteRedirect(mixed $id): array
    {
        $this->authorize(self::MANAGE);

        if (!is_numeric($id) || (int) $id <= 0) {
            throw ActionException::invalid(['id' => Lang::get('redirects_invalid_id')]);
        }

        if (!RedirectList::delete((int) $id)) {
            throw new ActionException('nothing', Lang::get('redirects_invalid_id'), 422);
        }

        return ['deleted' => true, 'queued' => $this->queueRedirects()];
    }

    /**
     * Send the redirect rules (only the package's own) now.
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function applyRedirects(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->redirectSync()->apply(self::parseZone($zone)));
    }

    /**
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function removeRedirects(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->redirectSync()->remove(self::parseZone($zone)));
    }

    /**
     * A 404 suggestion becomes a redirect: in sSeo when it is installed, else in the package list.
     *
     * @return array{stored: string, queued: bool}
     * @throws ActionException
     */
    public function acceptRedirectSuggestion(mixed $path, mixed $target, mixed $status = 301): array
    {
        $this->authorize(self::MANAGE);

        [$old, $url, $code] = self::redirectInput($path, $target, $status);
        $stored = (new NotFoundSuggestions())->accept($old, $url, $code);

        return ['stored' => $stored, 'queued' => $this->queueRedirects()];
    }

    /** @throws ActionException */
    public function dismissRedirectSuggestion(mixed $path): void
    {
        $this->authorize(self::MANAGE);

        $address = is_string($path) ? Sources::oldAddress($path) : null;

        if ($address === null) {
            throw ActionException::invalid(['path' => Lang::get('redirects_invalid_old')]);
        }

        NotFoundSuggestions::dismiss($address['path']);
    }

    /**
     * @return array{0: string, 1: string, 2: int, 3: string} old path, target, status, old host ('' for a path)
     * @throws ActionException
     */
    private static function redirectInput(mixed $old, mixed $target, mixed $status): array
    {
        $errors = [];
        $reason = is_string($old) ? Sources::reason($old) : 'invalid';
        $address = $reason === null ? Sources::oldAddress((string) $old) : null;

        if ($address === null) {
            $key = 'redirects_reason_' . ($reason ?? 'invalid');
            $errors['old'] = Lang::get($key);
        }

        // Stored as typed (a site path stays relative to the redirect's host); only its shape is checked here.
        $url = is_string($target) && Sources::target($target, null, new UrlBuilder('https://site.invalid/')) !== null ? trim($target) : null;

        if ($url === null) {
            $errors['target'] = Lang::get('redirects_invalid_target');
        }

        $code = is_numeric($status) ? (int) $status : 0;

        if (!in_array($code, Sources::STATUSES, true)) {
            $errors['status'] = Lang::get('redirects_invalid_status', ['codes' => implode(', ', Sources::STATUSES)]);
        }

        if ($errors !== []) {
            throw ActionException::invalid($errors);
        }

        return [$address['path'], $url, $code, $address['host']];
    }

    /** Re-sync in the background when redirect rules were ever applied. */
    private function queueRedirects(): bool
    {
        if (RedirectSync::state() === []) {
            return false;
        }

        try {
            Dispatcher::push(RedirectSync::JOB, [], RedirectSync::KEY, self::userId());

            return true;
        } catch (\Throwable) {
            return false;
        }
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
     * Set one zone setting: the recommended value, or `$value` when given, which must be one of
     * `ZoneDoctor::OPTIONS` for that key (null or '' = the recommendation).
     *
     * @return array<string, mixed> the fix outcome (`status` fixed|unchanged|read_only|unavailable|failed)
     * @throws ActionException
     */
    public function fixSetting(mixed $zone, mixed $key, mixed $value = null): array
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
            return $this->doctorFor()->fix($zone, $key, $value === '' ? null : $value);
        } catch (\InvalidArgumentException $e) {
            throw ActionException::invalid(match ($e->getMessage()) {
                'zone' => ['zone' => Lang::get('doctor_invalid_zone')],
                'value' => ['value' => Lang::get('doctor_invalid_value')],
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

    /**
     * The Security tab: suggestions, active IP rules, WAF templates, panic and switches. No API call.
     *
     * @return array<string, mixed>
     * @throws ActionException
     */
    public function security(): array
    {
        $this->authorize(self::VIEW);

        return Dashboard::security($this->zones, self::may(self::MANAGE));
    }

    /**
     * Store the protection templates (nothing is sent until applied). Refuses an allowlist that
     * would shut out the person saving it, unless `confirm_lockout` is set.
     *
     * @param array<string, mixed> $input `allowlist`, `ips`, `countries`, `probes`, `login_rate`, `confirm_lockout`
     * @return array{settings: array<string, mixed>}
     * @throws ActionException
     */
    public function saveWaf(array $input): array
    {
        $this->authorize(self::MANAGE);

        [$settings, $errors] = WafTemplates::validate($input);

        if ($errors !== []) {
            throw ActionException::invalid($errors);
        }

        if (WafTemplates::coversVisitor($settings, $_SERVER) === false && !filter_var($input['confirm_lockout'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            // Its own key: the page asks and posts again with `confirm_lockout`.
            throw ActionException::invalid(['confirm_lockout' => Lang::get('waf_allowlist_lockout')]);
        }

        State::put(WafTemplates::SETTINGS, $settings);

        return ['settings' => $settings];
    }

    /**
     * Send the WAF templates and the login rate limit (only the package's rules) now.
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function applyWaf(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->waf()->apply(self::parseZone($zone)));
    }

    /**
     * Delete the package's WAF and rate limiting rules.
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function removeWaf(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        return self::ruleOutcome($this->waf()->remove(self::parseZone($zone)));
    }

    /**
     * The panic button: "I'm Under Attack" (or High) for `$hours`, reverted by itself.
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function underAttack(mixed $level = 'under_attack', mixed $hours = null, mixed $zone = null, string $by = 'manager'): array
    {
        $this->authorize(self::MANAGE);

        $level = $level === null || $level === '' ? 'under_attack' : $level;

        if (!is_string($level) || !in_array($level, Panic::LEVELS, true)) {
            throw ActionException::invalid(['level' => Lang::get('panic_invalid_level')]);
        }

        if ($hours === null || $hours === '') {
            $hours = Config::panicHours();
        } elseif (!is_scalar($hours) || !preg_match('/^\d+$/', trim((string) $hours)) || (int) $hours < 1 || (int) $hours > Config::panicMaxHours()) {
            throw ActionException::invalid(['hours' => Lang::get('panic_invalid_hours', ['max' => Config::panicMaxHours()])]);
        }

        return self::ruleOutcome($this->panic()->engage($level, (int) $hours, self::parseZone($zone), $by), ['read_only', 'failed']);
    }

    /**
     * End the panic now (the level found before is put back).
     *
     * @return array{zones: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public function calm(mixed $zone = null, string $by = 'manager'): array
    {
        $this->authorize(self::MANAGE);

        $results = $this->panic()->release(self::parseZone($zone), $by);

        if ($results === []) {
            throw new ActionException('nothing', Lang::get('panic_none'), 422);
        }

        return self::ruleOutcome($results, ['read_only', 'failed']);
    }

    /**
     * Read the security switches and level of every mapped zone (or one) now; stored.
     *
     * @return array{zones: list<array<string, mixed>>}
     * @throws ActionException
     */
    public function readToggles(mixed $zone = null): array
    {
        $this->authorize(self::MANAGE);

        if ($this->zones->zoneIds() === []) {
            throw new ActionException('nothing', Lang::get('rules_no_zone'), 422);
        }

        $this->toggles()->read(self::parseZone($zone));

        return ['zones' => Toggles::report()];
    }

    /**
     * Turn one security switch on or off.
     *
     * @return array<string, mixed> outcome with `status` set|read_only|failed
     * @throws ActionException
     */
    public function setToggle(mixed $zone, mixed $key, mixed $enabled): array
    {
        $this->authorize(self::MANAGE);

        $zone = self::parseZone($zone);
        $on = filter_var($enabled, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($zone === null) {
            throw ActionException::invalid(['zone' => Lang::get('zones_invalid_id')]);
        }

        if (!is_string($key) || !isset(Toggles::TOGGLES[$key])) {
            throw ActionException::invalid(['key' => Lang::get('toggle_invalid_key')]);
        }

        if ($on === null) {
            throw ActionException::invalid(['enabled' => Lang::get('analytics_rum_invalid')]);
        }

        try {
            return $this->toggles()->set($zone, $key, $on);
        } catch (\InvalidArgumentException) {
            throw ActionException::invalid(['zone' => Lang::get('doctor_invalid_zone')]);
        }
    }

    /**
     * Block or challenge an address on every zone, as a person (`manager`). The TTL is optional:
     * none is a permanent rule.
     *
     * @return array{rules: int}
     * @throws ActionException
     */
    public function placeIp(mixed $ip, mixed $mode, mixed $ttl = null, mixed $note = ''): array
    {
        $this->authorize(self::MANAGE);

        $ip = is_string($ip) ? trim($ip) : '';

        if (!is_string($mode) || !isset(IpActions::MODES[$mode])) {
            throw ActionException::invalid(['mode' => Lang::get('security_invalid_mode')]);
        }

        if ($ttl !== null && $ttl !== '' && (!is_scalar($ttl) || !preg_match('/^\d+$/', trim((string) $ttl)))) {
            throw ActionException::invalid(['ttl' => Lang::get('security_invalid_ttl')]);
        }

        $result = $this->ipActions()->place($ip, $mode, is_string($note) ? $note : '', $ttl === null || $ttl === '' ? null : (int) $ttl, 'manager');

        if (!$result['ok']) {
            throw ActionException::invalid(['ip' => Lang::get('security_refused', ['ip' => mb_substr($ip, 0, 60), 'reason' => (string) ($result['reason'] ?? '')])]);
        }

        Suggestions::forget((string) (EdgeEnvironment::ip($ip) ?? $ip));

        return ['rules' => $result['rules']];
    }

    /**
     * Act on a suggestion: place what aAnalytics proposed, with its expiry (default TTL when it
     * named none), as a person's decision.
     *
     * @return array{rules: int}
     * @throws ActionException
     */
    public function acceptSuggestion(mixed $ip): array
    {
        $this->authorize(self::MANAGE);

        foreach (Suggestions::list() as $item) {
            if (is_string($ip) && $item['ip'] === trim($ip)) {
                $ttl = is_numeric($item['ttl'] ?? null) && (int) $item['ttl'] > 0 ? (int) $item['ttl'] : Config::defaultTtl();
                $mode = isset(IpActions::MODES[$item['mode']]) ? $item['mode'] : 'challenge';

                return $this->placeIp($item['ip'], $mode, $ttl, (string) $item['note']);
            }
        }

        throw ActionException::invalid(['ip' => Lang::get('security_no_suggestion')]);
    }

    /** @throws ActionException */
    public function dismissSuggestion(mixed $ip): void
    {
        $this->authorize(self::MANAGE);

        Suggestions::forget(is_string($ip) ? trim($ip) : '');
    }

    /**
     * Lift every rule the package placed for an address now, whoever placed it.
     *
     * @return array{lifted: bool}
     * @throws ActionException
     */
    public function liftIp(mixed $ip): array
    {
        $this->authorize(self::MANAGE);

        $ip = is_string($ip) ? trim($ip) : '';

        if (EdgeEnvironment::ip($ip) === null) {
            throw ActionException::invalid(['ip' => Lang::get('security_invalid_ip')]);
        }

        if ($this->ipActions()->active($ip) === []) {
            throw new ActionException('nothing', Lang::get('security_nothing_to_lift'), 422);
        }

        if (!$this->ipActions()->lift($ip, null, 'manager')) {
            throw new ActionException('api', Lang::get('security_lift_failed'), 502);
        }

        return ['lifted' => true];
    }

    private function waf(): WafTemplates
    {
        return self::bound(WafTemplates::class) ?? new WafTemplates(null, $this->zones, null, $this->tokens);
    }

    private function panic(): Panic
    {
        return self::bound(Panic::class) ?? new Panic(null, $this->zones, $this->tokens);
    }

    private function toggles(): Toggles
    {
        return self::bound(Toggles::class) ?? new Toggles(null, $this->zones, $this->tokens);
    }

    private function ipActions(): IpActions
    {
        return self::bound(IpActions::class) ?? new IpActions(null, $this->zones, null, $this->tokens);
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

    private function redirectSync(): RedirectSync
    {
        try {
            $container = Container::getInstance();

            if ($container->bound(RedirectSync::class)) {
                return $container->make(RedirectSync::class);
            }
        } catch (\Throwable) {
        }

        return new RedirectSync(null, $this->zones, null, $this->tokens);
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

    /**
     * @param list<string> $failures statuses that count as failed
     * @return array{zones: list<array<string, mixed>>, failed: int}
     */
    private static function ruleOutcome(array $results, array $failures = ['failed']): array
    {
        if ($results === []) {
            throw new ActionException('nothing', Lang::get('rules_no_zone'), 422);
        }

        return ['zones' => $results, 'failed' => count(array_filter($results, static fn ($r) => in_array($r['status'], $failures, true)))];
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
