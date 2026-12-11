<?php

namespace Elcreator\aCloudflare\Analytics;

/** Number formatting shared by the dashboard widget and the Analytics tab. */
final class Format
{
    public static function count(mixed $value): string
    {
        return number_format((int) $value, 0, '.', ' ');
    }

    public static function percent(mixed $ratio): string
    {
        return $ratio === null ? '-' : rtrim(rtrim(number_format((float) $ratio * 100, 1, '.', ''), '0'), '.') . '%';
    }

    public static function bytes(mixed $bytes): string
    {
        $bytes = max(0, (float) $bytes);
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $i = 0;

        while ($bytes >= 1024 && $i < count($units) - 1) {
            $bytes /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) (int) $bytes : number_format($bytes, 1, '.', '')) . ' ' . $units[$i];
    }
}
