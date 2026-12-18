<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Security\Toggles;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The page's JSON endpoints. The HTTP contract is described in AGENTS.md.
 */
final class ApiController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->actions()->status());
    }

    /** `urls` (text or list) and optional `host`, or `document` (id). */
    public function purge(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $document = $request->input('document');

            if ($document !== null && $document !== '') {
                return $this->actions()->purgeDocument($document);
            }

            return $this->actions()->purgeUrls($request->input('urls'), $this->host($request));
        }, 'purge');
    }

    /** Needs `confirm` = true: a stray POST must not empty the whole edge cache. */
    public function purgeEverything(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $actions = $this->actions();
            $actions->authorize($actions::MANAGE);

            if (!filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN)) {
                throw ActionException::invalid(['confirm' => Lang::get('purge_everything_confirm')]);
            }

            return $actions->purgeEverything($this->host($request));
        }, 'purge');
    }

    public function dismissLayout(Request $request): JsonResponse
    {
        return $this->mutate($request, function () {
            $this->actions()->dismissLayoutPending();

            return [];
        });
    }

    public function saveToken(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['token' => $this->actions()->saveToken($request->input('token'))]);
    }

    /** `site_key` and `secret_key`. */
    public function saveTurnstileKeys(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => [
            'turnstile' => $this->actions()->saveTurnstileKeys($request->input('site_key'), $request->input('secret_key')),
        ]);
    }

    /** Also fills sites without a zone, first: the probes then run on the site's own zone. */
    public function checkToken(Request $request): JsonResponse
    {
        return $this->mutate($request, function () {
            $detect = $this->actions()->detectZones(true);

            return ['check' => $this->actions()->checkToken(), 'detect' => $detect];
        });
    }

    public function detectZones(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['detect' => $this->actions()->detectZones()], 'zones');
    }

    /** `zones` (site key => zone id) and `default`. */
    public function saveZones(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => [
            'entries' => $this->actions()->saveZones($request->input('zones', []), $request->input('default')),
        ]);
    }

    public function realIp(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['site' => $this->actions()->setRealIp($request->input('enabled'))]);
    }

    /** Optional `zone` (id); else every mapped zone. */
    public function applyRules(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->applyRules($this->zone($request)), 'cache_rules');
    }

    /** Needs `confirm` = true, like Purge Everything. */
    public function removeRules(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $actions = $this->actions();
            $actions->authorize($actions::MANAGE);

            if (!filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN)) {
                throw ActionException::invalid(['confirm' => Lang::get('rules_remove_confirm')]);
            }

            return $actions->removeRules($this->zone($request));
        }, 'cache_rules');
    }

    /** `paths`, `cookies`, `query_params`: text with one entry per line. */
    public function saveBypass(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->saveBypass(
            $request->input('paths', ''),
            $request->input('cookies', ''),
            $request->input('query_params', ''),
        ), 'cache_rules');
    }

    /** `op` (cache|exclude), `kind` (paths|cookies|query_params), `value`. */
    public function toggleRulePart(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->toggleRulePart($request->input('op'), $request->input('kind'), $request->input('value')), 'cache_rules');
    }

    /** `path` (or a full URL). Reads the preview only. */
    public function checkRulePath(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['check' => $this->actions()->checkRulePath($request->input('path'))]);
    }

    /** Optional `zone` (id). Reads settings only. */
    public function runDoctor(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->runDoctor($this->zone($request)), 'settings_doctor');
    }

    /** `zone`, `key` and optional `value` (one of the doctor's allowed values; absent = the recommendation). */
    public function fixSetting(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['fix' => $this->actions()->fixSetting($this->zone($request), $request->input('key'), $request->input('value'))], 'settings_doctor');
    }

    public function checkOrigin(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['origin' => $this->actions()->checkOrigin()]);
    }

    public function scanTemplates(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['templates' => $this->actions()->scanTemplates()]);
    }

    /** Optional `zone` (id). Reads GraphQL Analytics now. */
    public function refreshAnalytics(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->refreshAnalytics($this->zone($request)), 'analytics');
    }

    /** `zone` and `enabled` (1/0): Cloudflare Web Analytics automatic beacon. */
    public function webAnalytics(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['rum' => $this->actions()->setWebAnalytics($this->zone($request), $request->input('enabled'))], 'rum');
    }

    /** `allowlist`, `ips`, `countries`, `probes`, `login_rate` (1/0), `confirm_lockout`. Stored only. */
    public function saveWaf(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->saveWaf([
            'allowlist' => $request->input('allowlist'),
            'ips' => $request->input('ips', ''),
            'countries' => $request->input('countries', ''),
            'probes' => $request->input('probes'),
            'login_rate' => $request->input('login_rate'),
            'confirm_lockout' => $request->input('confirm_lockout'),
        ]), 'waf');
    }

    /** Optional `zone` (id). */
    public function applyWaf(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->applyWaf($this->zone($request)), 'waf');
    }

    /** Needs `confirm` = true. */
    public function removeWaf(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $actions = $this->actions();
            $actions->authorize($actions::MANAGE);

            if (!filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN)) {
                throw ActionException::invalid(['confirm' => Lang::get('waf_remove_confirm')]);
            }

            return $actions->removeWaf($this->zone($request));
        }, 'waf');
    }

    /** `level` (under_attack|high), `hours`, optional `zone`. */
    public function underAttack(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->underAttack($request->input('level'), $request->input('hours'), $this->zone($request)), 'settings_doctor');
    }

    /** Optional `zone`. */
    public function calm(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->calm($this->zone($request)), 'settings_doctor');
    }

    /** Optional `zone`. Reads the switches from Cloudflare. */
    public function readToggles(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->readToggles($this->zone($request)), 'settings_doctor');
    }

    /** `zone`, `key`, `enabled` (1/0). */
    public function setToggle(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['toggle' => $this->actions()->setToggle($this->zone($request), $request->input('key'), $request->input('enabled'))], self::toggleRow($request->input('key')));
    }

    /** Bot switches need Bot Management; the others are zone settings. */
    private static function toggleRow(mixed $key): string
    {
        return is_string($key) && (Toggles::TOGGLES[$key]['path'] ?? '') === 'bot_management' ? 'bots' : 'settings_doctor';
    }

    /** `ip`, `mode` (block|challenge), optional `ttl` (seconds) and `note`. */
    public function placeIp(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->placeIp($request->input('ip'), $request->input('mode'), $request->input('ttl'), $request->input('note', '')), 'ip_actions');
    }

    /** `ip`. */
    public function liftIp(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->liftIp($request->input('ip')), 'ip_actions');
    }

    /** `ip`: place what the suggestion proposed. */
    public function acceptSuggestion(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->acceptSuggestion($request->input('ip')), 'ip_actions');
    }

    /** `ip`. */
    public function dismissSuggestion(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $this->actions()->dismissSuggestion($request->input('ip'));

            return [];
        });
    }

    /** `old`, `target`, `status` (301 by default), optional `host`. */
    public function saveRedirect(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->saveRedirect(
            $request->input('old'),
            $request->input('target'),
            $request->input('status', 301),
            $request->input('host'),
        ), 'redirects');
    }

    /** `id` of a package-list entry. */
    public function deleteRedirect(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->deleteRedirect($request->input('id')), 'redirects');
    }

    /** Optional `zone` (id). */
    public function applyRedirects(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->applyRedirects($this->zone($request)), 'redirects');
    }

    /** Needs `confirm` = true. */
    public function removeRedirects(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $actions = $this->actions();
            $actions->authorize($actions::MANAGE);

            if (!filter_var($request->input('confirm'), FILTER_VALIDATE_BOOLEAN)) {
                throw ActionException::invalid(['confirm' => Lang::get('redirects_remove_confirm')]);
            }

            return $actions->removeRedirects($this->zone($request));
        }, 'redirects');
    }

    /** `path`, `target`, `status`. */
    public function acceptRedirectSuggestion(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->acceptRedirectSuggestion(
            $request->input('path'),
            $request->input('target'),
            $request->input('status', 301),
        ), 'redirects');
    }

    /** `path`. */
    public function dismissRedirectSuggestion(Request $request): JsonResponse
    {
        return $this->mutate($request, function () use ($request) {
            $this->actions()->dismissRedirectSuggestion($request->input('path'));

            return [];
        });
    }

    /** Raw: Actions validates it (a non-string is refused, not read as "every zone"). */
    private function zone(Request $request): mixed
    {
        return $request->input('zone');
    }

    private function host(Request $request): ?string
    {
        $host = $request->input('host');

        if ($host !== null && !is_string($host)) {
            throw ActionException::invalid(['host' => Lang::get('purge_host_invalid')]);
        }

        return $host === null || trim($host) === '' ? null : trim($host);
    }
}
