<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin JSON controllers: request -> one `Manager\Actions` call -> `{ok:true, ...}` or
 * `{ok:false, error, message[, errors]}` with the refusal's status.
 *
 * Every change is a POST carrying the manager's CSRF token (`X-CSRF-TOKEN` or `_token`). The
 * `mgr` middleware checks it too from core 3.5.8; this package supports 3.5.2+, so it checks
 * again, failing closed when the session holds no token.
 */
abstract class Controller
{
    /**
     * @param callable(): array<string, mixed> $action
     */
    protected function respond(callable $action): JsonResponse
    {
        try {
            return new JsonResponse(['ok' => true] + $action());
        } catch (ActionException $e) {
            $body = ['ok' => false, 'error' => $e->error, 'message' => $e->getMessage()];

            if ($e->errors !== []) {
                $body['errors'] = $e->errors;
            }

            return new JsonResponse($body, $e->status);
        }
    }

    /**
     * A POST action: the CSRF token first, then the action.
     *
     * @param callable(): array<string, mixed> $action
     */
    protected function mutate(Request $request, callable $action): JsonResponse
    {
        if (!$this->csrfValid($request)) {
            return new JsonResponse(['ok' => false, 'error' => 'csrf', 'message' => Lang::get('csrf_failed')], 419);
        }

        return $this->respond($action);
    }

    protected function csrfValid(Request $request): bool
    {
        $expected = self::sessionToken();
        $given = $request->header('X-CSRF-TOKEN') ?? $request->input('_token');

        return $expected !== '' && is_string($given) && hash_equals($expected, $given);
    }

    /** The manager session's token, without creating one (`csrf_token()` would). */
    public static function sessionToken(): string
    {
        $token = $_SESSION['_token'] ?? '';

        return is_string($token) ? $token : '';
    }

    /** For the page: the CMS helper creates the token when the session has none yet. */
    public static function csrfToken(): string
    {
        try {
            return function_exists('csrf_token') ? (string) csrf_token() : self::sessionToken();
        } catch (\Throwable) {
            return self::sessionToken();
        }
    }

    protected function actions(): Actions
    {
        return new Actions();
    }
}
