<?php

namespace Elcreator\aCloudflare\Mcp\Tools;

use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Mcp\CloudflareTool;
use Elcreator\aCloudflare\Mcp\Operations;
use EvolutionCMS\eMCP\Contracts\WritesSite;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('cloudflare.purge')]
#[Description('Remove pages from Cloudflare\'s edge cache now, so visitors get the current version: give `urls` (absolute URLs, or paths such as "/news/" on the site or on `host`) or a `document` id (its URL is purged). Saving a document already purges it and its parents automatically; use this when a page still shows old content. Does not purge the whole zone. Returns one result per zone with status done/failed/queued.')]
class PurgeTool extends CloudflareTool implements WritesSite
{
    protected const PERMISSION = Actions::MANAGE;

    protected function run(array $args): array
    {
        return Operations::purge($args);
    }

    /**
     * @return array<string, \Illuminate\Contracts\JsonSchema\JsonSchema>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'urls' => $schema->array()->items($schema->string())->description('URLs or site paths to purge, e.g. ["https://example.com/news/", "/sitemap.xml"]'),
            'host' => $schema->string()->description('Host the paths belong to on a multisite installation, e.g. "shop.example.com"'),
            'document' => $schema->integer()->description('Document id whose URL to purge (instead of urls)'),
        ];
    }
}
