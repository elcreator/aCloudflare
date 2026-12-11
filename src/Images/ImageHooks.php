<?php

namespace Elcreator\aCloudflare\Images;

/**
 * `@cfImage(...)` for Blade and `{cfImage ...}` for aLatteX, added when their compilers are
 * resolved. Registration does no IO; the snippet is added by the service provider.
 */
final class ImageHooks
{
    public const LATTE_ENGINE = 'Elcreator\aLatteX\LattexEngine';

    public static function register($app): void
    {
        self::bladeDirective($app);
        self::latteExtension($app);
    }

    /** `@cfImage('assets/images/a.jpg', ['w' => 600, 'alt' => $title])` */
    private static function bladeDirective($app): void
    {
        $add = static function ($blade): void {
            if (is_object($blade) && method_exists($blade, 'directive')) {
                $blade->directive('cfImage', static fn ($expression) => '<?php echo \\' . CfImage::class . '::render(' . trim((string) $expression) . '); ?>');
            }
        };

        try {
            $app->afterResolving('blade.compiler', $add);

            if ($app->resolved('blade.compiler')) {
                $add($app->make('blade.compiler'));
            }
        } catch (\Throwable) {
        }
    }

    private static function latteExtension($app): void
    {
        try {
            $app->afterResolving(self::LATTE_ENGINE, static function ($engine): void {
                try {
                    if (is_object($engine) && method_exists($engine, 'addExtension') && class_exists(LatteExtension::class)) {
                        $engine->addExtension(new LatteExtension());
                    }
                } catch (\Throwable) {
                }
            });
        } catch (\Throwable) {
        }
    }
}
