<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Integrations\ADataForSeo;
use Elcreator\aCloudflare\Integrations\SCommerce;
use Elcreator\aCloudflare\Mcp\Registration;
use Elcreator\aCloudflare\Zones\ZoneMap;

/**
 * Bypass entries for packages that do not (yet) answer `aCloudflare.CollectBypass` themselves.
 * Soft: each package is detected by a class name kept as a string, inside try/catch. When a
 * package starts answering the event, its entries merge with these (duplicates collapse).
 *
 * Paths are the ones the roadmap names. Class names and config keys marked "guess" are not
 * confirmed against the packages; a wrong guess only means the adapter stays silent, and
 * an extra bypass only means a page is not edge-cached.
 */
class Adapters
{
    /** @param (\Closure(string): bool)|null $exists class detection (tests pass a stand-in) */
    public function __construct(private ?\Closure $exists = null)
    {
    }

    /** @return array<string, array{class: list<string>, paths?: list<string>, cookies?: list<string>, query_params?: list<string>, pages?: bool}> */
    public function table(): array
    {
        return [
            // pages: serves front-end pages that are not documents (products)
            'sCommerce' => ['class' => [SCommerce::CLASS_NAME], 'paths' => ['/scommerce/*'], 'pages' => true],
            // guess: class; prefix from config `aSocialAuth.routes.prefix` (default asocialauth)
            'aSocial' => ['class' => ['Elcreator\aSocial\aSocialServiceProvider', 'Elcreator\aSocialAuth\aSocialAuthServiceProvider'], 'paths' => ['/' . self::aSocialPrefix() . '/*']],
            'sMultisite' => ['class' => [ZoneMap::SMULTISITE], 'paths' => ['/_ms-run', '/_ms-sso', '/_ms-sso-logout', '/_ms-run-logout']],
            // guess: class
            'aMount' => ['class' => ['Elcreator\aMount\aMountServiceProvider'], 'paths' => ['/amount-mesh/v1/*', '/amount/lendspare-return']],
            // guess: class (same as the purge adapter); pingback/gateway paths unknown, none listed yet
            'aDataForSeo' => ['class' => [ADataForSeo::CLASS_NAME], 'paths' => []],
            // guess: class; base path from config `sapi.base_path` (default api)
            'sApi' => ['class' => ['Seiger\sApi\sApi'], 'paths' => ['/' . self::sApiBase() . '/*']],
            'eMCP' => ['class' => [Registration::REGISTRY], 'paths' => ['/mcp/*']],
            // guess: class; aFina will register itself on the event (K30)
            'aFina' => ['class' => ['Elcreator\aFina\aFinaServiceProvider'], 'paths' => ['/afina/finance/webhooks/*', '/afina/webhooks/*']],
            // guess: class; aVoucher will register itself on the event (V08)
            'aVoucher' => ['class' => ['Elcreator\aVoucher\aVoucherServiceProvider'], 'paths' => ['/avoucher/*']],
        ];
    }

    /**
     * Entries of the installed packages, per package.
     *
     * @return array<string, array{paths: list<string>, cookies: list<string>, query_params: list<string>}>
     */
    public function collect(): array
    {
        $found = [];

        foreach ($this->table() as $name => $entry) {
            if (!$this->installed($entry['class'])) {
                continue;
            }

            $found[$name] = [
                'paths' => $entry['paths'] ?? [],
                'cookies' => $entry['cookies'] ?? [],
                'query_params' => $entry['query_params'] ?? [],
            ];
        }

        return $found;
    }

    /**
     * Installed packages that serve front-end pages which are not documents.
     *
     * @return list<string>
     */
    public function pageOwners(): array
    {
        $owners = [];

        foreach ($this->table() as $name => $entry) {
            if (($entry['pages'] ?? false) === true && $this->installed($entry['class'])) {
                $owners[] = $name;
            }
        }

        return $owners;
    }

    /** @param list<string> $classes */
    private function installed(array $classes): bool
    {
        foreach ($classes as $class) {
            try {
                if ($this->exists !== null ? ($this->exists)($class) : class_exists($class)) {
                    return true;
                }
            } catch (\Throwable) {
                // An autoloader that throws: not installed.
            }
        }

        return false;
    }

    private static function aSocialPrefix(): string
    {
        return self::segment(self::config(['aSocialAuth.routes.prefix', 'cms.settings.aSocialAuth.routes.prefix']), 'asocialauth');
    }

    private static function sApiBase(): string
    {
        return self::segment(self::config(['sapi.base_path', 'cms.settings.sApi.base_path']), 'api');
    }

    /** @param list<string> $keys */
    private static function config(array $keys): string
    {
        foreach ($keys as $key) {
            try {
                $value = config($key);
            } catch (\Throwable) {
                $value = null;
            }

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function segment(string $value, string $default): string
    {
        $value = trim($value, " /\t");

        return $value !== '' && preg_match('#^[A-Za-z0-9._~/-]+$#', $value) ? $value : $default;
    }
}
