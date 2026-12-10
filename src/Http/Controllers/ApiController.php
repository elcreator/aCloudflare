<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Elcreator\aCloudflare\Manager\ActionException;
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
        });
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
        });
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

    public function checkToken(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['check' => $this->actions()->checkToken()]);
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
        return $this->mutate($request, fn () => $this->actions()->applyRules($this->zone($request)));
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
        });
    }

    /** `paths`, `cookies`, `query_params`: text with one entry per line. */
    public function saveBypass(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->saveBypass(
            $request->input('paths', ''),
            $request->input('cookies', ''),
            $request->input('query_params', ''),
        ));
    }

    /** Optional `zone` (id). Reads settings only. */
    public function runDoctor(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => $this->actions()->runDoctor($this->zone($request)));
    }

    /** `zone` and `key` (a recommendation); the value is the doctor's, never posted. */
    public function fixSetting(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['fix' => $this->actions()->fixSetting($this->zone($request), $request->input('key'))]);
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
        return $this->mutate($request, fn () => $this->actions()->refreshAnalytics($this->zone($request)));
    }

    /** `zone` and `enabled` (1/0): Cloudflare Web Analytics automatic beacon. */
    public function webAnalytics(Request $request): JsonResponse
    {
        return $this->mutate($request, fn () => ['rum' => $this->actions()->setWebAnalytics($this->zone($request), $request->input('enabled'))]);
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
