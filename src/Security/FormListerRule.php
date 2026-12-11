<?php

namespace Elcreator\aCloudflare\Security;

/**
 * FormLister custom validator for forms carrying the widget:
 *
 *     'rules' => ['cf-turnstile-response' => ['custom' => [
 *         'function' => '\Elcreator\aCloudflare\Security\FormListerRule::validate',
 *         'message' => 'Please confirm you are human.',
 *     ]]]
 *
 * Passes while Turnstile is off. Parameters are untyped: FormLister passes its controller first,
 * then the field value (signature unverified against FormLister).
 */
final class FormListerRule
{
    public static function validate($fl = null, $value = null): bool
    {
        try {
            return Turnstile::make()->verify($value ?? Turnstile::posted(), Turnstile::ip());
        } catch (\Throwable) {
            return false;
        }
    }
}
