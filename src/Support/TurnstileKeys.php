<?php

namespace Elcreator\aCloudflare\Support;

use RuntimeException;

/**
 * Where the Turnstile site key and secret live, kept like the API token: never the database.
 *
 * Sources, first complete pair wins:
 *   1. `turnstile.test_keys` in config: Cloudflare's dummy keys (CI, demos);
 *   2. `CLOUDFLARE_TURNSTILE_SITE_KEY` + `CLOUDFLARE_TURNSTILE_SECRET_KEY` in the environment, or
 *      read straight from core/custom/.env (the CMS caches its environment);
 *   3. the JSON file named by `turnstile.keys_file` (default core/custom/acloudflare/.turnstile.json), mode 600.
 *
 * A half-configured pair counts as none: the widget without a secret (or the reverse) would
 * lock every form.
 */
final class TurnstileKeys
{
    public const SITE_ENV = 'CLOUDFLARE_TURNSTILE_SITE_KEY';
    public const SECRET_ENV = 'CLOUDFLARE_TURNSTILE_SECRET_KEY';

    /**
     * Cloudflare's dummy keys (developers.cloudflare.com/turnstile/troubleshooting/testing/):
     * `pass` passes, `fail` shows a passing widget whose token the secret refuses, `challenge`
     * asks for a click. Test site keys produce the token `XXXX.DUMMY.TOKEN.XXXX`.
     */
    public const TEST_KEYS = [
        'pass' => ['1x00000000000000000000AA', '1x0000000000000000000000000000000AA'],
        'fail' => ['1x00000000000000000000AA', '2x0000000000000000000000000000000AA'],
        'challenge' => ['3x00000000000000000000FF', '1x0000000000000000000000000000000AA'],
    ];

    /** What the dummy site keys put into the form; the dummy secrets accept it. */
    public const DUMMY_TOKEN = 'XXXX.DUMMY.TOKEN.XXXX';

    /** @var callable(string): ?string */
    private $env;

    public function __construct(
        private ?string $envFile = null,
        private ?string $file = null,
        private ?string $webRoot = null,
        private ?string $corePath = null,
        ?callable $env = null,
        private ?string $testKeys = null,
    ) {
        $this->envFile ??= Paths::core() . 'custom/.env';
        $this->file ??= Config::turnstileKeysFile();
        $this->webRoot ??= Paths::base();
        $this->corePath ??= Paths::core();
        $this->testKeys ??= Config::turnstileTestKeys();
        $this->env = $env ?? static function (string $name): ?string {
            $value = getenv($name);

            return is_string($value) ? $value : (isset($_ENV[$name]) && is_string($_ENV[$name]) ? $_ENV[$name] : null);
        };
    }

    public function siteKey(): ?string
    {
        return $this->resolve()[1];
    }

    public function secret(): ?string
    {
        return $this->resolve()[2];
    }

    /** `test`, `env`, `file`, or null when no complete pair is configured. */
    public function source(): ?string
    {
        return $this->resolve()[0];
    }

    public function has(): bool
    {
        return $this->source() !== null;
    }

    public function file(): string
    {
        return (string) $this->file;
    }

    /**
     * Write both keys to `turnstile.keys_file` (JSON, mode 600, atomically).
     *
     * @throws RuntimeException when a key is malformed or the file is unset, public or not writable
     */
    public function save(string $siteKey, #[\SensitiveParameter] string $secret): void
    {
        $siteKey = trim($siteKey);
        $secret = trim($secret);

        if (!self::valid($siteKey) || !self::valid($secret)) {
            throw new RuntimeException(Lang::get('turnstile_keys_invalid'));
        }

        $json = json_encode(['site_key' => $siteKey, 'secret_key' => $secret], JSON_UNESCAPED_SLASHES) . "\n";

        SecretFile::write($this->file(), $json, (string) $this->webRoot, (string) $this->corePath, 'turnstile_keys');
    }

    /** Remove the keys file (keys in .env are left alone). */
    public function forget(): void
    {
        if ($this->file() !== '' && is_file($this->file())) {
            @unlink($this->file());
        }
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string} */
    private function resolve(): array
    {
        if ($this->testKeys !== '' && isset(self::TEST_KEYS[$this->testKeys])) {
            return ['test', ...self::TEST_KEYS[$this->testKeys]];
        }

        $site = self::clean(($this->env)(self::SITE_ENV)) ?? self::clean(self::fromEnvFile((string) $this->envFile, self::SITE_ENV));
        $secret = self::clean(($this->env)(self::SECRET_ENV)) ?? self::clean(self::fromEnvFile((string) $this->envFile, self::SECRET_ENV));

        if ($site !== null && $secret !== null) {
            return ['env', $site, $secret];
        }

        $file = $this->file();

        if ($file !== '' && is_file($file) && is_readable($file)) {
            $data = json_decode((string) file_get_contents($file), true);
            $site = self::clean(is_array($data) ? ($data['site_key'] ?? null) : null);
            $secret = self::clean(is_array($data) ? ($data['secret_key'] ?? null) : null);

            if ($site !== null && $secret !== null) {
                return ['file', $site, $secret];
            }
        }

        return [null, null, null];
    }

    private static function valid(string $key): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_.\-]{8,200}$/', $key);
    }

    private static function fromEnvFile(string $file, string $name): ?string
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return null;
        }

        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?' . $name . '\s*=\s*(.*)$/', $line, $match)) {
                $value = trim($match[1]);

                if (preg_match('/^(["\'])(.*)\1/', $value, $quoted)) {
                    return $quoted[2];
                }

                return trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
        }

        return null;
    }

    private static function clean(#[\SensitiveParameter] $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }
}
