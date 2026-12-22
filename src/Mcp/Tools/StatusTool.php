<?php

namespace Elcreator\aCloudflare\Mcp\Tools;

use Elcreator\aCloudflare\Mcp\CloudflareTool;
use Elcreator\aCloudflare\Mcp\Operations;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('cloudflare.status')]
#[IsReadOnly]
#[Description('Read-only. The site\'s Cloudflare connection: whether an API token is configured (masked) and what its last check found (features the token serves), the host -> zone map, whether the real visitor IP override is on, and the most recent edge cache purges with their result (done/failed/queued, notes such as an escalation to Purge Everything). Never calls Cloudflare.')]
class StatusTool extends CloudflareTool
{
    protected function run(array $args): array
    {
        return Operations::status($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'jobs' => $schema->integer()->description('How many recent purges to list (default 10, max 50)'),
        ];
    }
}
