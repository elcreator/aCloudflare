<?php

namespace Elcreator\aCloudflare\Http\Controllers;

use Elcreator\aCloudflare\Api\Client;
use Elcreator\aCloudflare\Api\TokenPermissions;
use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Support\Lang;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin JSON controllers: request -> one `Manager\Actions` call -> `{ok:true, ...}` or
 * `{ok:false, error, message[, errors]}` with the refusal's status.
 *
 * An action that calls Cloudflare names the token row it needs. When Cloudflare refused it a
 * permission (or the outcome says read-only / denied), the answer carries `permission`
 * {key, label, edit, create, message}: the page offers to add that row to the token.
 *
 * Every change is a POST carrying the manager's CSRF token (`X-CSRF-TOKEN` or `_token`). The
 * `mgr` middleware checks it too from core 3.5.8; this package supports 3.5.2+, so it checks
 * again, failing closed when the session holds no token.
 */
abstract class Controller
{
    /**
     * @param callable(): array<string, mixed> $action
     * @param string|null $permission the token row the action needs ({@see TokenPermissions::ROWS})
     */
    protected function respond(callable $action, ?string $permission = null): JsonResponse
    {
        Client::refusals();

        try {
            $body = ['ok' => true] + $action();
            $status = 200;
        } catch (ActionException $e) {
            $body = ['ok' => false, 'error' => $e->error, 'message' => $e->getMessage()];
            $status = $e->status;

            if ($e->errors !== []) {
                $body['errors'] = $e->errors;
            }
        }

        $refused = Client::refusals();

        if ($permission !== null && ($fix = self::missingRow($permission, $refused, $body)) !== null) {
            $body['permission'] = $fix + ['message' => Lang::get('perm_refused', ['row' => $fix['label']])];
        }

        return new JsonResponse($body, $status);
    }

    /**
     * The row to add: the one the refused path needs when the path tells, else the action's own.
     *
     * @param list<string> $refused
     * @param array<string, mixed> $body
     * @return array{key: string, label: string, edit: string, create: string}|null
     */
    private static function missingRow(string $permission, array $refused, array $body): ?array
    {
        if ($refused !== []) {
            return TokenPermissions::fix(TokenPermissions::forPath($refused[0]) ?? $permission);
        }

        return self::saysRefused($body) ? TokenPermissions::fix($permission) : null;
    }

    /** An outcome that reports read-only or denied without a call now (a remembered refusal). */
    private static function saysRefused(mixed $value, int $depth = 0): bool
    {
        if (!is_array($value) || $depth > 3) {
            return false;
        }

        if (in_array($value['status'] ?? null, ['read_only', 'denied'], true)) {
            return true;
        }

        foreach ($value as $item) {
            if (is_array($item) && self::saysRefused($item, $depth + 1)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A POST action: the CSRF token first, then the action.
     *
     * @param callable(): array<string, mixed> $action
     * @param string|null $permission the token row the action needs
     */
    protected function mutate(Request $request, callable $action, ?string $permission = null): JsonResponse
    {
        if (!$this->csrfValid($request)) {
            return new JsonResponse(['ok' => false, 'error' => 'csrf', 'message' => Lang::get('csrf_failed')], 419);
        }

        return $this->respond($action, $permission);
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
