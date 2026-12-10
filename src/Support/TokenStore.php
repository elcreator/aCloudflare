<?php

namespace Elcreator\aCloudflare\Support;

use RuntimeException;

/**
 * Where the Cloudflare API token lives, and the only code that reads or writes it.
 *
 * Sources, first match wins:
 *   1. `CLOUDFLARE_API_TOKEN` in the environment (the CMS loads core/custom/.env into it);
 *   2. the same line read straight from core/custom/.env (the CMS caches its environment, so a
 *      line added later is still found);
 *   3. the file named by `token.file` in config, outside the web root.
 *
 * Never the database, system settings or plugin properties: system settings store unknown POSTed
 * names as plain rows, and plugin properties are a DB column. A token saved from the manager goes
 * to the `token.file` file with mode 600; a token in .env shadows it, which `source()` reveals.
 */
final class TokenStore
{
    public const ENV = 'CLOUDFLARE_API_TOKEN';

    /** @var callable(string): ?string */
    private $env;

    public function __construct(
        private ?string $envFile = null,
        private ?string $file = null,
        private ?string $webRoot = null,
        private ?string $corePath = null,
        ?callable $env = null,
    ) {
        $this->envFile ??= Paths::core() . 'custom/.env';
        $this->file ??= Config::tokenFile();
        $this->webRoot ??= Paths::base();
        $this->corePath ??= Paths::core();
        $this->env = $env ?? self::processEnv(...);
    }

    public function get(): ?string
    {
        return $this->resolve()[1];
    }

    /** `env`, `file`, or null when no token is configured. */
    public function source(): ?string
    {
        return $this->resolve()[0];
    }

    public function has(): bool
    {
        return $this->get() !== null;
    }

    /** The token as it may be shown: its first and last four characters at most. */
    public function masked(): string
    {
        return self::mask($this->get());
    }

    /**
     * A short one-way tag of the current token, so cached results can tell that the token
     * changed without keeping the token. Truncated on purpose: never a full digest.
     */
    public function fingerprint(): string
    {
        $token = $this->get();

        return $token === null ? '' : substr(hash('sha256', 'aCloudflare|' . $token), 0, 12);
    }

    public static function mask(#[\SensitiveParameter] ?string $token): string
    {
        $token = (string) $token;
        $length = strlen($token);

        if ($length === 0) {
            return '';
        }

        if ($length < 16) {
            return str_repeat('*', $length);
        }

        return substr($token, 0, 4) . str_repeat('*', 8) . substr($token, -4);
    }

    /** The file a token saved from the manager goes to, or '' when none is configured. */
    public function file(): string
    {
        return (string) $this->file;
    }

    /**
     * Write the token to the configured file, mode 600, atomically.
     *
     * @throws RuntimeException when no file is configured, it is inside the web root, or the write fails
     */
    public function save(#[\SensitiveParameter] string $token): void
    {
        $token = trim($token);

        if ($token === '' || preg_match('/\s/', $token)) {
            throw new RuntimeException(Lang::get('token_invalid_format'));
        }

        $file = $this->writableFile();
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(Lang::get('token_write_failed'));
        }

        $temp = $dir . '/.acf-token-' . bin2hex(random_bytes(6));
        $umask = umask(0077);

        try {
            if (@file_put_contents($temp, $token . "\n", LOCK_EX) === false) {
                throw new RuntimeException(Lang::get('token_write_failed'));
            }

            @chmod($temp, 0600);

            if (!@rename($temp, $file)) {
                throw new RuntimeException(Lang::get('token_write_failed'));
            }

            @chmod($file, 0600);
        } finally {
            umask($umask);

            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /** Remove the token file written from the manager (a .env token is left alone). */
    public function forget(): void
    {
        $file = $this->file();

        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
    }

    /** @return array{0: ?string, 1: ?string} */
    private function resolve(): array
    {
        $token = self::clean(($this->env)(self::ENV));

        if ($token !== null) {
            return ['env', $token];
        }

        $token = self::clean(self::fromEnvFile((string) $this->envFile));

        if ($token !== null) {
            return ['env', $token];
        }

        $file = $this->file();
        $token = $file !== '' && is_file($file) && is_readable($file) ? self::clean((string) file_get_contents($file)) : null;

        return $token !== null ? ['file', $token] : [null, null];
    }

    /**
     * The configured token file, refused when relative or when it could be served: anything
     * under the web root except core/custom/ (where core/custom/.env already lives; nginx sites
     * must keep core/ closed, as the CMS requires anyway).
     */
    private function writableFile(): string
    {
        $file = $this->file();

        if ($file === '') {
            throw new RuntimeException(Lang::get('token_file_missing'));
        }

        if (!preg_match('#^(/|[A-Za-z]:[/\\\\])#', $file) || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $file)) {
            throw new RuntimeException(Lang::get('token_file_public'));
        }

        $normalized = self::normalize($file);
        $root = self::normalize((string) $this->webRoot) . '/';
        $custom = self::normalize(Paths::slash((string) $this->corePath) . 'custom') . '/';

        if ($root !== '/' && str_starts_with($normalized, $root) && !str_starts_with($normalized, $custom)) {
            throw new RuntimeException(Lang::get('token_file_public'));
        }

        return $file;
    }

    /**
     * The canonical path for prefix comparison, without a trailing slash: the nearest existing
     * ancestor is resolved (symlinks, `..`) and the missing rest appended, since the first save
     * creates the directory. Lowercased on Windows.
     */
    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $rest = [];

        while (($real = realpath($path)) === false) {
            $parent = dirname($path);

            if ($parent === $path) {
                break;
            }

            array_unshift($rest, basename($path));
            $path = $parent;
        }

        $base = $real !== false ? str_replace('\\', '/', $real) : $path;
        $full = rtrim($base . ($rest !== [] ? '/' . implode('/', $rest) : ''), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($full) : $full;
    }

    private static function fromEnvFile(string $file): ?string
    {
        if ($file === '' || !is_file($file) || !is_readable($file)) {
            return null;
        }

        foreach (preg_split('/\R/', (string) file_get_contents($file)) ?: [] as $line) {
            if (preg_match('/^\s*(?:export\s+)?' . self::ENV . '\s*=\s*(.*)$/', $line, $match)) {
                $value = trim($match[1]);

                if (preg_match('/^(["\'])(.*)\1/', $value, $quoted)) {
                    return $quoted[2];
                }

                return trim((string) preg_replace('/\s+#.*$/', '', $value));
            }
        }

        return null;
    }

    private static function processEnv(string $name): ?string
    {
        foreach ([$_ENV[$name] ?? null, $_SERVER[$name] ?? null, getenv($name)] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        try {
            $value = function_exists('env') ? env($name) : null;
        } catch (\Throwable) {
            $value = null;
        }

        return is_string($value) ? $value : null;
    }

    private static function clean(#[\SensitiveParameter] $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' ? $value : null;
    }
}
