<?php

namespace Elcreator\aCloudflare\Security;

use Closure;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use EvolutionCMS\Exceptions\ServiceActionException;

/**
 * Login pipe (`cms.auth.pipeline.login`, added by the provider's register()) that vetoes a login
 * without a genuine Turnstile token. A pipe, not an OnManagerAuthentication listener: that event
 * is an OR gate and cannot refuse.
 *
 * `UserManager::login()` is shared by every caller, so the check is scoped:
 *   - the manager login is always checked (whatever it posts, `social` included);
 *   - elsewhere, aSocial social callbacks (`social === true`) pass: the provider did the human
 *     check and there is no form;
 *   - aSocial's password form (`social === false`) is checked only with `turnstile.forms.asocial`;
 *   - anything else (API, console, other front ends) passes.
 *
 * Does not implement the core LoginPipe interface on purpose: it appeared within 3.5.x and the
 * pipeline needs only `handle()`. Never logs the attempt (it carries the password).
 */
final class TurnstilePipe
{
    /** @param Turnstile|null $turnstile untyped so the container never tries to build one */
    public function __construct(private $turnstile = null)
    {
    }

    public function handle($attempt, Closure $next)
    {
        if (!$this->applies($attempt)) {
            return $next($attempt);
        }

        $turnstile = $this->turnstile instanceof Turnstile ? $this->turnstile : Turnstile::make();

        if (!$turnstile->enabled()) {
            return $next($attempt);
        }

        $data = is_object($attempt) && isset($attempt->data) && is_array($attempt->data) ? $attempt->data : [];

        if (!$turnstile->verify(Turnstile::posted($data), Turnstile::ip())) {
            throw new ServiceActionException(Lang::get('turnstile_failed'));
        }

        return $next($attempt);
    }

    private function applies($attempt): bool
    {
        // First: the manager login hands raw $_POST to UserManager::login(), so a posted
        // `social` field must not switch the check off there.
        if (Turnstile::managerRequest()) {
            return true;
        }

        $social = is_object($attempt) && method_exists($attempt, 'get') ? $attempt->get('social') : null;

        // aSocial marks with real booleans; a form can only deliver strings.
        return $social === false && Config::turnstileForm('asocial');
    }
}
