<?php

namespace Elcreator\aCloudflare\Mcp\Tools;

use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Mcp\CloudflareTool;
use Elcreator\aCloudflare\Mcp\Operations;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('cloudflare.rules.sync')]
#[Description('The Cloudflare cache rule that lets the edge cache the site\'s HTML pages. Without `apply` it only previews: per zone the rule expression, its shape (`deny`: lists what is not cached; `allow`: lists the cached pages, whichever is shorter), which requests are not cached and why (manager, sessions, package endpoints, the site owner\'s own list), pages Evo does not cache that the edge still caches (`suggested`), and whether the live rule is current. With `apply: true` it creates or updates that rule in every mapped zone (or `zone`); only the rule this package made is ever changed, rules made by people are left alone.')]
class RulesSyncTool extends CloudflareTool implements WritesSite
{
    /** The preview needs only the view permission; applying is checked in Actions. */
    protected const PERMISSION = [Actions::VIEW, Actions::MANAGE];

    protected function run(array $args): array
    {
        return Operations::rulesSync($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'apply' => $schema->boolean()->description('true: send the rule to Cloudflare; false or omitted: preview only'),
            'zone' => $schema->string()->description('Only this zone id (32 hex characters)'),
        ];
    }
}
