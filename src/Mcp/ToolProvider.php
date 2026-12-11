<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Mcp\Tools\PurgeTool;
use Elcreator\aCloudflare\Mcp\Tools\RulesSyncTool;
use Elcreator\aCloudflare\Mcp\Tools\StatusTool;
use Elcreator\aCloudflare\Mcp\Tools\UnderAttackTool;
use Elcreator\aCloudflare\Support\Config;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;

/**
 * The aCloudflare tools for eMCP. Loaded only through {@see Registration}, after it checked that
 * eMCP's contract exists. `cloudflare.purge` and `cloudflare.rules.sync` implement eMCP's WritesSite marker, so eMCP's
 * write gate (enable_write_tools + the write scope) applies first. `cloudflare.under_attack` is
 * DestructiveSite (the destructive gate on top); it is offered only by an eMCP that has the marker,
 * since loading the class against an older one would be fatal.
 */
final class ToolProvider implements Contract
{
    public const DESTRUCTIVE = 'EvolutionCMS\eMCP\Contracts\DestructiveSite';

    public function server(): string
    {
        return (string) Config::get('mcp.server', 'content');
    }

    public function tools(): array
    {
        $tools = [StatusTool::class, PurgeTool::class, RulesSyncTool::class];

        if (interface_exists(self::DESTRUCTIVE)) {
            $tools[] = UnderAttackTool::class;
        }

        return $tools;
    }
}
