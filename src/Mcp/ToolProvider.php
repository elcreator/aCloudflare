<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Mcp\Tools\PurgeTool;
use Elcreator\aCloudflare\Mcp\Tools\RulesSyncTool;
use Elcreator\aCloudflare\Mcp\Tools\StatusTool;
use Elcreator\aCloudflare\Support\Config;
use EvolutionCMS\eMCP\Contracts\ToolProvider as Contract;

/**
 * The aCloudflare tools for eMCP. Loaded only through {@see Registration}, after it checked that
 * eMCP's contract exists. `cloudflare.purge` and `cloudflare.rules.sync` implement eMCP's WritesSite marker, so eMCP's
 * write gate (enable_write_tools + the write scope) applies first.
 */
final class ToolProvider implements Contract
{
    public function server(): string
    {
        return (string) Config::get('mcp.server', 'content');
    }

    public function tools(): array
    {
        return [StatusTool::class, PurgeTool::class, RulesSyncTool::class];
    }
}
