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

    /**
     * The look the page takes: evo-ui's theme when it is installed (its script then follows the
     * manager's switch), else the core's mode. Only `darkness` is dark there: the core's `dark`
     * darkens the header and the tree and leaves pages light.
     *
     * @return array{classes: string, theme: string, mode: string}
     */
    public static function theme(): array
    {
        try {
            if (self::hasEvoUi()) {
                $manager = app('EvoUI\Support\ManagerContext');
                $theme = (string) $manager->theme();

                return [
                    'classes' => (string) $manager->themeClasses($theme),
                    'theme' => $theme,
                    'mode' => (string) $manager->themeMode($theme),
                ];
            }

            if (app('ManagerTheme')->getThemeStyle() === 'darkness') {
                return ['classes' => 'darkness', 'theme' => '', 'mode' => 'dark'];
            }
        } catch (\Throwable) {
        }

        return ['classes' => '', 'theme' => '', 'mode' => 'light'];
    }
}
