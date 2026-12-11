<?php

namespace Elcreator\aCloudflare\Security;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;

/**
 * Wires Turnstile into the CMS and, softly, into other packages. Registration does no IO: keys
 * are looked up when a login, form or template needs them, and with no keys everything passes.
 */
final class TurnstileHooks
{
    public const LATTE_ENGINE = 'Elcreator\aLatteX\LattexEngine';
    public const SCOMMERCE_RULES = 'sCommerce.CheckoutValidationRules';
    public const SNIPPET = 'cfTurnstile';

    /**
     * Append the pipe to `cms.auth.pipeline.login`, once. A flat list means "every stage" to the
     * core, so it is moved under `*` first: adding a `login` key to it would make the core read
     * it as keyed and silently drop the site's own pipes.
     */
    public static function addPipe(): void
    {
        try {
            $pipeline = config('cms.auth.pipeline', []);
        } catch (\Throwable) {
            return;
        }

        $pipeline = is_array($pipeline) ? $pipeline : [];

        if ($pipeline !== [] && array_is_list($pipeline)) {
            $pipeline = ['*' => $pipeline];
        }

        $login = array_values((array) ($pipeline['login'] ?? []));

        foreach ([...(array) ($pipeline['*'] ?? []), ...$login] as $pipe) {
            if (is_string($pipe) && ltrim($pipe, '\\') === TurnstilePipe::class) {
                return;
            }
        }

        $login[] = TurnstilePipe::class;
        $pipeline['login'] = $login;

        try {
            config(['cms.auth.pipeline' => $pipeline]);
        } catch (\Throwable) {
            // No config repository: nothing to protect either.
        }
    }

    /** Listeners (manager login form, sCommerce rules), the Blade directive and the Latte tag. */
    public static function register($app, $events): void
    {
        $events->listen('evolution.OnManagerLoginFormRender', [self::class, 'loginForm']);
        $events->listen(self::SCOMMERCE_RULES, [self::class, 'checkoutRules']);

        self::bladeDirective($app);
        self::latteTag($app);
    }

    /**
     * OnManagerLoginFormRender: the widget plus a script that adds the token to the login POST.
     * Both core login.tpl files build the body by hand (`ajax=1&username=...`) and would drop the
     * field; their `form.onsubmit` is set after this markup, so only XMLHttpRequest#send can be
     * wrapped. The token is single-use: the widget is reset after every answer that is not the
     * redirect. Null (never false, which stops the dispatch) while Turnstile is off.
     */
    public static function loginForm($params = []): ?string
    {
        try {
            $widget = Turnstile::make()->widget('login');
        } catch (\Throwable) {
            return null;
        }

        if ($widget === '') {
            return null;
        }

        $field = Turnstile::FIELD;
        $script = <<<JS
<script>(function () {
    var send = XMLHttpRequest.prototype.send;
    if (send.acfTurnstile) { return; }
    var patched = function (body) {
        if (typeof body === 'string' && body.indexOf('ajax=1&username=') === 0 && body.indexOf('{$field}=') < 0) {
            var input = document.querySelector('#loginfrm input[name="{$field}"]');
            body += '&{$field}=' + encodeURIComponent(input ? input.value : '');
            this.addEventListener('loadend', function () {
                var text = String(this.response || '');
                if (text.slice(0, 9).toLowerCase() !== 'location:' && window.turnstile) { window.turnstile.reset(); }
            });
        }
        return send.call(this, body);
    };
    patched.acfTurnstile = true;
    XMLHttpRequest.prototype.send = patched;
})();</script>
JS;

        return '<div class="acf-turnstile" style="margin:1rem 0">' . $widget . '</div>' . $script;
    }

    /**
     * sCommerce.CheckoutValidationRules (payload `{data, rules: &array, context}`): require a
     * genuine token on checkout and quick order, opt-in through `turnstile.forms.scommerce`.
     * `rules` is a reference inside the payload array, so writing to it changes the caller's.
     */
    public static function checkoutRules($payload = null): void
    {
        try {
            if (!is_array($payload) || !array_key_exists('rules', $payload) || !is_array($payload['rules'])) {
                return;
            }

            if (!Config::turnstileForm('scommerce') || !Turnstile::make()->enabled()) {
                return;
            }

            $payload['rules'][Turnstile::FIELD] = ['required', 'string', static function ($attribute, $value, $fail): void {
                if (!Turnstile::make()->verify($value, Turnstile::ip())) {
                    $fail(Lang::get('turnstile_failed'));
                }
            }];
        } catch (\Throwable) {
            // Checkout keeps its own rules.
        }
    }

    /** `@turnstile` / `@turnstile('action')`. */
    private static function bladeDirective($app): void
    {
        $add = static function ($blade): void {
            if (is_object($blade) && method_exists($blade, 'directive')) {
                $blade->directive('turnstile', static fn ($expression) => '<?php echo \\' . Turnstile::class . '::render(' . trim((string) $expression) . '); ?>');
            }
        };

        try {
            $app->afterResolving('blade.compiler', $add);

            if ($app->resolved('blade.compiler')) {
                $add($app->make('blade.compiler'));
            }
        } catch (\Throwable) {
        }
    }

    /** `{turnstile}` in aLatteX, added when its engine is resolved from the container. */
    private static function latteTag($app): void
    {
        try {
            $app->afterResolving(self::LATTE_ENGINE, static function ($engine): void {
                try {
                    if (is_object($engine) && method_exists($engine, 'addExtension') && class_exists(LatteExtension::class)) {
                        $engine->addExtension(new LatteExtension());
                    }
                } catch (\Throwable) {
                }
            });
        } catch (\Throwable) {
        }
    }
}
