<?php

namespace Elcreator\aCloudflare\Images;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Paths;

/**
 * Rough monthly count of unique transformations: raster images in `images.dirs` times the srcset
 * widths (plus one for the plain `src`). Run by the doctor on request, never while rendering.
 */
final class Quota
{
    /** Files counted at most: a huge media folder must not stall the doctor. */
    public const SCAN_LIMIT = 50000;

    /**
     * @param list<string>|null $dirs relative to the site root
     * @return array{images: int, widths: int, estimate: int, quota: int, percent: int, status: string, capped: bool}
     *     status: ok | warn (80 % or more) | bad (over the quota)
     */
    public static function estimate(?array $dirs = null, ?string $base = null): array
    {
        $base = Paths::slash($base ?? Paths::base());
        $images = 0;
        $capped = false;

        foreach ($dirs ?? Config::imagesDirs() as $dir) {
            $dir = trim(str_replace('\\', '/', (string) $dir), '/');

            if ($dir === '' || in_array('..', explode('/', $dir), true) || !is_dir($base . $dir)) {
                continue;
            }

            try {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base . $dir, \FilesystemIterator::SKIP_DOTS));

                foreach ($files as $file) {
                    if ($file->isFile() && in_array(strtolower($file->getExtension()), CfImage::RASTER, true)) {
                        if (++$images >= self::SCAN_LIMIT) {
                            $capped = true;
                            break 2;
                        }
                    }
                }
            } catch (\Throwable) {
                // An unreadable folder counts as empty.
            }
        }

        $widths = count(Config::imagesWidths()) + 1;
        $quota = Config::imagesFreeQuota();
        $estimate = $images * $widths;
        $percent = (int) floor($estimate * 100 / $quota);

        return [
            'images' => $images,
            'widths' => $widths,
            'estimate' => $estimate,
            'quota' => $quota,
            'percent' => $percent,
            'status' => $percent >= 100 ? 'bad' : ($percent >= 80 ? 'warn' : 'ok'),
            'capped' => $capped,
        ];
    }
}
