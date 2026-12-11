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

    public static function slash(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/') . '/';
    }
}
