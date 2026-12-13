<?php

namespace Elcreator\aCloudflare\Support;

/**
 * The CMS directories, with a fallback when the constants are not defined (unit tests, early
 * bootstrap). Both end with a slash.
 */
final class Paths
{
    public static function core(): string
    {
        if (defined('EVO_CORE_PATH')) {
            return self::slash((string) constant('EVO_CORE_PATH'));
        }

        // Installed as core/vendor/elcreator/acloudflare/src/Support.
        return self::slash(dirname(__DIR__, 5));
    }

    public static function base(): string
    {
        foreach (['EVO_BASE_PATH', 'MODX_BASE_PATH'] as $name) {
            if (defined($name)) {
                return self::slash((string) constant($name));
            }
        }

        return self::slash(dirname(self::core()));
    }

    /** The manager's folder, `MGR_DIR` (a site may rename it), without slashes. */
    public static function managerDir(): string
    {
        $dir = defined('MGR_DIR') ? (string) constant('MGR_DIR') : (string) (getenv('MGR_DIR') ?: 'manager');
        $dir = trim(str_replace('\\', '/', $dir), '/');

        return preg_match('#^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $dir) ? $dir : 'manager';
    }

    /** The site's base URL path (`/`, or `/shop/` for a site in a folder), with both slashes. */
    public static function baseUri(): string
    {
        foreach (['EVO_BASE_URL', 'MODX_BASE_URL'] as $name) {
            if (defined($name) && is_string(constant($name))) {
                $path = '/' . trim((string) constant($name), '/');

                return preg_match('#^[A-Za-z0-9._~/-]*$#', $path) ? rtrim($path, '/') . '/' : '/';
            }
        }

        return '/';
    }

    /** The manager's URL path without a trailing slash: `/manager`, `/admin`, `/shop/manager`. */
    public static function managerUri(): string
    {
        return self::baseUri() . self::managerDir();
    }

    public static function slash(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/') . '/';
    }
}
