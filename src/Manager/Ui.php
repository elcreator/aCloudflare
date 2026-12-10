<?php

namespace Elcreator\aCloudflare\Manager;

/**
 * Whether the manager offers evo-ui (Evolution 3.6+: shared shell and theme). The page renders
 * the same body either way; with evo-ui it only adds the shell's assets and theme classes.
 */
final class Ui
{
    /** Test seam: forces the answer of hasEvoUi(). */
    public static ?bool $evoUi = null;

    public static function hasEvoUi(): bool
    {
        if (self::$evoUi !== null) {
            return self::$evoUi;
        }

        try {
            return class_exists('EvoUI\Support\ManagerContext')
                && function_exists('view') && view()->exists('evo::partials.assets');
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array{classes: string, mode: string}|null evo-ui's theme for the current manager */
    public static function evoTheme(): ?array
    {
        if (!self::hasEvoUi()) {
            return null;
        }

        try {
            $manager = app('EvoUI\Support\ManagerContext');
            $theme = (string) $manager->theme();

            return ['classes' => (string) $manager->themeClasses($theme), 'mode' => (string) $manager->themeMode($theme)];
        } catch (\Throwable) {
            return ['classes' => '', 'mode' => ''];
        }
    }
}
