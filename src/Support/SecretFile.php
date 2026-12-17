<?php

namespace Elcreator\aCloudflare\Support;

use RuntimeException;

/**
 * Writes a secret (the API token, the Turnstile keys) to a file outside the web root or under core/custom/, mode 600,
 * atomically. Shared by TokenStore and TurnstileKeys so both refuse the same unsafe paths.
 *
 * Messages are lang keys `<prefix>_file_missing`, `<prefix>_file_public`, `<prefix>_write_failed`.
 */
final class SecretFile
{
    /** @throws RuntimeException when the path is unset or could be served, or the write fails */
    public static function write(string $file, #[\SensitiveParameter] string $content, string $webRoot, string $corePath, string $prefix): void
    {
        $file = self::checked($file, $webRoot, $corePath, $prefix);
        $dir = dirname($file);

        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException(Lang::get($prefix . '_write_failed'));
        }

        $temp = $dir . '/.acf-secret-' . bin2hex(random_bytes(6));
        $umask = umask(0077);

        try {
            if (@file_put_contents($temp, $content, LOCK_EX) === false) {
                throw new RuntimeException(Lang::get($prefix . '_write_failed'));
            }

            @chmod($temp, 0600);

            if (!@rename($temp, $file)) {
                throw new RuntimeException(Lang::get($prefix . '_write_failed'));
            }

            @chmod($file, 0600);
        } finally {
            umask($umask);

            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    /**
     * The file, refused when unset, relative, containing `..`, or anywhere under the web root
     * except core/custom/ (where core/custom/.env already lives; nginx sites must keep core/
     * closed, as the CMS requires anyway).
     *
     * @throws RuntimeException
     */
    public static function checked(string $file, string $webRoot, string $corePath, string $prefix): string
    {
        if ($file === '') {
            throw new RuntimeException(Lang::get($prefix . '_file_missing'));
        }

        if (!preg_match('#^(/|[A-Za-z]:[/\\\\])#', $file) || preg_match('#(^|[/\\\\])\.\.([/\\\\]|$)#', $file)) {
            throw new RuntimeException(Lang::get($prefix . '_file_public'));
        }

        $normalized = self::normalize($file);
        $root = self::normalize($webRoot) . '/';
        $custom = self::normalize(Paths::slash($corePath) . 'custom') . '/';

        if ($root !== '/' && str_starts_with($normalized, $root) && !str_starts_with($normalized, $custom)) {
            throw new RuntimeException(Lang::get($prefix . '_file_public'));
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
}
