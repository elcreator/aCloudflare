<?php

namespace Elcreator\aCloudflare\Support;

use Illuminate\Support\Facades\DB;

/**
 * JSON values in `acf_state`. Internal state only: never the API token.
 */
final class State
{
    public const TABLE = 'acf_state';

    public static function get(string $key, $default = null)
    {
        try {
            $raw = DB::table(self::TABLE)->where('key', $key)->value('value');
        } catch (\Throwable) {
            return $default;
        }

        if ($raw === null) {
            return $default;
        }

        $value = json_decode((string) $raw, true);

        return json_last_error() === JSON_ERROR_NONE ? $value : $default;
    }

    public static function put(string $key, $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        DB::table(self::TABLE)->updateOrInsert(
            ['key' => $key],
            ['value' => $json, 'updated_at' => date('Y-m-d H:i:s')]
        );
    }

    public static function forget(string $key): void
    {
        try {
            DB::table(self::TABLE)->where('key', $key)->delete();
        } catch (\Throwable) {
            // No table yet: nothing to forget.
        }
    }
}
