<?php

namespace Elcreator\aCloudflare\Security;

use Elcreator\aCloudflare\Purge\UrlBuilder;
use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\TurnstileKeys;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Container\Container;
use Psr\Http\Message\RequestInterface;

/**
 * Cloudflare Turnstile: the widget markup and the server-side `siteverify` check.
 *
 * On only with the package and `turnstile.enabled` on and a complete key pair; otherwise every
 * check passes and every widget is empty, so a site without keys behaves as before.
 *
 * `siteverify` goes through a plain Guzzle client (handler: the constructor, else a binding named
 * `aCloudflare.turnstile.handler`, else a local fake under `api.fake_api`, else the network),
 * never `Api\Client`: the API token must not travel to another endpoint.
 */
final class Turnstile
{
    public const FIELD = 'cf-turnstile-response';
    public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';
    public const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
    public const HANDLER = 'aCloudflare.turnstile.handler';

    /** Test seam for the manager-request check (`IN_MANAGER_MODE` is a constant). */
    public static ?bool $managerRequest = null;

    /**
     * Tokens are single-use: a second siteverify of the same token fails, so the answer is kept
     * for the request (a form validated twice, a pipe and a rule on one POST).
     *
     * @var array<string, bool>
     */
    private static array $verified = [];

    private static bool $scriptPrinted = false;

    private TurnstileKeys $keys;

    /** @var callable|null */
    private $handler;

    public function __construct(?TurnstileKeys $keys = null, ?callable $handler = null)
    {
        $this->keys = $keys ?? new TurnstileKeys();
        $this->handler = $handler;
    }

    public static function make(): self
    {
        return new self();
    }

    public function keys(): TurnstileKeys
    {
        return $this->keys;
    }

    public function enabled(): bool
    {
        try {
            return Config::isEnabled() && Config::turnstileEnabled() && $this->keys->has();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether a widget token is genuine. Always true while Turnstile is off. When siteverify
     * cannot be reached, `turnstile.fail_open` decides (logged either way); a refused token is
     * always false. The token and the secret are never logged.
     */
    public function verify(mixed $token, ?string $ip = null): bool
    {
        if (!$this->enabled()) {
            return true;
        }

        if (!is_string($token) || ($token = trim($token)) === '' || strlen($token) > 2048) {
            return false;
        }

        $memo = hash('sha256', $this->keys->secret() . '|' . $token);

        if (isset(self::$verified[$memo])) {
            return self::$verified[$memo];
        }

        $params = ['secret' => (string) $this->keys->secret(), 'response' => $token];

        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
            $params['remoteip'] = $ip;
        }

        try {
            $response = $this->http()->post(self::VERIFY_URL, ['form_params' => $params]);
            $status = $response->getStatusCode();
            $body = json_decode((string) $response->getBody(), true);
        } catch (\Throwable $e) {
            return self::$verified[$memo] = self::unreachable('transport ' . get_class($e));
        }

        if ($status >= 500 || !is_array($body) || !array_key_exists('success', $body)) {
            return self::$verified[$memo] = self::unreachable('HTTP ' . $status);
        }

        if ($body['success'] === true) {
            return self::$verified[$memo] = true;
        }

        $codes = array_filter((array) ($body['error-codes'] ?? []), 'is_string');

        // A wrong or missing secret is the site's fault, not the visitor's: say so in the log.
        if (array_intersect($codes, ['missing-input-secret', 'invalid-input-secret']) !== []) {
            self::log(3, 'Turnstile refused the secret key: ' . implode(', ', $codes));
        }

        return self::$verified[$memo] = false;
    }

    /**
     * The widget: a `cf-turnstile` div plus the Cloudflare script (once per request). Empty while
     * Turnstile is off. Carries no `[+`, `[[`, `{{` so manager/CMS parsers leave it alone.
     */
    public function widget(?string $action = null): string
    {
        if (!$this->enabled()) {
            return '';
        }

        $attributes = [
            'class' => 'cf-turnstile',
            'data-sitekey' => (string) $this->keys->siteKey(),
            'data-theme' => Config::turnstileTheme(),
            'data-response-field-name' => self::FIELD,
        ];

        if ($action !== null && preg_match('/^[A-Za-z0-9_-]{1,32}$/', $action)) {
            $attributes['data-action'] = $action;
        }

        $html = '<div';

        foreach ($attributes as $name => $value) {
            $html .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
        }

        $html .= '></div>';

        if (!self::$scriptPrinted) {
            self::$scriptPrinted = true;
            $html .= '<script src="' . self::SCRIPT_URL . '" async defer></script>';
        }

        return $html;
    }

    /** For templates (snippet, Blade, Latte): never throws, empty while off. */
    public static function render(?string $action = null): string
    {
        try {
            return self::make()->widget($action);
        } catch (\Throwable) {
            return '';
        }
    }

    /** The `[[cfTurnstile? &action=`login`]]` snippet. */
    public static function snippet($params = []): string
    {
        $action = is_array($params) && isset($params['action']) && is_string($params['action']) ? $params['action'] : null;

        return self::render($action);
    }

    /** The token a form posted, from the given data or else `$_POST`. */
    public static function posted(array $data = []): mixed
    {
        return $data[self::FIELD] ?? $_POST[self::FIELD] ?? null;
    }

    /** The visitor address (the real one when the real-IP toggle is on). */
    public static function ip(): ?string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
    }

    public static function managerRequest(): bool
    {
        if (self::$managerRequest !== null) {
            return self::$managerRequest;
        }

        return defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true && !UrlBuilder::inConsole();
    }

    /** Forget per-request memory (tests, worker mode). */
    public static function reset(): void
    {
        self::$verified = [];
        self::$scriptPrinted = false;
        self::$managerRequest = null;
    }

    private static function unreachable(string $why): bool
    {
        $open = Config::turnstileFailOpen();
        self::log(2, 'Turnstile siteverify unavailable (' . $why . '): ' . ($open ? 'let through (turnstile.fail_open)' : 'refused'));

        return $open;
    }

    private static function log(int $type, string $message): void
    {
        try {
            evo()->logEvent(0, $type, $message, 'aCloudflare');
        } catch (\Throwable) {
        }
    }

    private function http(): Guzzle
    {
        $handler = $this->handler;

        if ($handler === null) {
            try {
                $container = Container::getInstance();

                if ($container->bound(self::HANDLER)) {
                    $handler = $container->make(self::HANDLER);
                }
            } catch (\Throwable) {
            }
        }

        if (!is_callable($handler) && Config::fakeApi()) {
            $handler = self::fakeHandler(...);
        }

        $options = [
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout' => min(5.0, Config::turnstileTimeout()),
            'timeout' => Config::turnstileTimeout(),
            'headers' => ['Accept' => 'application/json'],
        ];

        if (is_callable($handler)) {
            $options['handler'] = HandlerStack::create($handler);
        }

        return new Guzzle($options);
    }

    /** Demo without network: any token passes unless the dummy "fail" secret is in use. */
    private static function fakeHandler(RequestInterface $request): \GuzzleHttp\Promise\PromiseInterface
    {
        parse_str((string) $request->getBody(), $form);
        $ok = ($form['response'] ?? '') !== '' && ($form['secret'] ?? '') !== TurnstileKeys::TEST_KEYS['fail'][1];
        $body = $ok ? ['success' => true, 'error-codes' => []] : ['success' => false, 'error-codes' => ['invalid-input-response']];

        return Create::promiseFor(new Response(200, ['Content-Type' => 'application/json'], (string) json_encode($body)));
    }
}
