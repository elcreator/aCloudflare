<?php

namespace Elcreator\aCloudflare\Mcp\Tools;

use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Mcp\CloudflareTool;
use Elcreator\aCloudflare\Mcp\Operations;
use EvolutionCMS\eMCP\Contracts\DestructiveSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('cloudflare.under_attack')]
#[Description('Panic button for an ongoing attack. With `enabled: true` (default) it raises the Cloudflare security level of every mapped zone (or `zone`) to "I\'m Under Attack" (every visitor gets a browser challenge for a few seconds; API clients and monitors may fail) or to `high`, for `hours`; the level found before is put back automatically when the time is up. With `enabled: false` it puts the previous level back now. Use only when the site is really under attack.')]
class UnderAttackTool extends CloudflareTool implements DestructiveSite
{
    protected const PERMISSION = Actions::MANAGE;

    protected function run(array $args): array
    {
        return Operations::underAttack($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'enabled' => $schema->boolean()->description('true or omitted: turn on; false: put the previous level back now'),
            'level' => $schema->string()->description('under_attack (default) or high'),
            'hours' => $schema->integer()->description('Hours until the automatic revert (default from the site configuration)'),
            'zone' => $schema->string()->description('Only this zone id (32 hex characters)'),
        ];
    }
}
