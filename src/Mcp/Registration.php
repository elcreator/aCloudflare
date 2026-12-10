<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Support\Config;
use Illuminate\Contracts\Container\Container;

/**
 * Offers the tools to eMCP (evolution-cms/emcp) when it is installed: a soft dependency. The
 * names are strings, so nothing of eMCP is autoloaded on a site without it, and the tool
 * classes (which extend Laravel MCP's Tool) are only ever loaded by eMCP itself.
 */
final class Registration
{
    public const REGISTRY = 'EvolutionCMS\eMCP\Services\ToolRegistry';

    public const CONTRACT = 'EvolutionCMS\eMCP\Contracts\ToolProvider';

    /**
     * @param string $registry, $contract, $provider seams for tests (a fake registry)
     * @return bool whether the provider was registered
     */
    public static function register(
        Container $app,
        string $registry = self::REGISTRY,
        string $contract = self::CONTRACT,
        string $provider = ToolProvider::class,
    ): bool {
        if (!Config::mcpEnabled()) {
            return false;
        }

        try {
            if (!interface_exists($contract) || !class_exists($registry)) {
                return false;
            }

            $app->make($registry)->register(new $provider());

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
