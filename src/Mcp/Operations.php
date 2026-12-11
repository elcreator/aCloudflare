<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use Elcreator\aCloudflare\Support\Lang;

/**
 * What the eMCP tools do, free of eMCP and Laravel MCP types so it is testable without them.
 * Each call goes through {@see Actions}, so an agent gets exactly the rights of the manager
 * whose token it uses: `acloudflare` for status, `acloudflare_manage` for a purge.
 */
final class Operations
{
    /**
     * @param array<string, mixed> $args `jobs`: how many recent purges (default 10, max 50)
     * @return array<string, mixed>
     * @throws ActionException
     */
    public static function status(array $args, ?Actions $actions = null): array
    {
        $limit = is_numeric($args['jobs'] ?? null) ? max(1, min(50, (int) $args['jobs'])) : 10;
        $d = ($actions ?? new Actions())->status($limit);

        // No local paths or server details for an agent: what is connected and what happened.
        return [
            'token' => [
                'configured' => $d['token']['configured'],
                'masked' => $d['token']['masked'],
                'source' => $d['token']['source'],
            ],
            'check' => $d['check'] === null ? null : [
                'status' => $d['check']['status'],
                'error' => $d['check']['error'],
                'features' => $d['check']['features'],
                'checked_at' => $d['check']['checked_at'] > 0 ? date(DATE_ATOM, $d['check']['checked_at']) : null,
            ],
            'zones' => $d['zones']['entries'],
            'recent_purges' => $d['jobs'],
            'real_ip' => (bool) ($d['site']['enabled'] ?? false),
            'layout_change_pending' => count($d['layout_pending']),
            'queue' => $d['queue']['driver'],
            'html_cache_rule' => array_map(static fn (array $z) => [
                'zone' => $z['zone'],
                'active' => $z['active'],
                'current' => $z['current'],
                'applied_at' => $z['applied_at'],
            ], $d['rules']['zones'] ?? []),
        ];
    }

    /**
     * @param array<string, mixed> $args `urls` (list or text) with optional `host`, or `document` (id)
     * @return array{outcomes: list<array<string, mixed>>, failed: int}
     * @throws ActionException
     */
    public static function purge(array $args, ?Actions $actions = null): array
    {
        $actions ??= new Actions();
        $document = $args['document'] ?? null;
        $urls = $args['urls'] ?? null;
        $host = $args['host'] ?? null;

        if ($document !== null && $document !== '' && $document !== 0) {
            return $actions->purgeDocument($document, 'mcp');
        }

        if ($urls === null || $urls === '' || $urls === []) {
            $actions->authorize(Actions::MANAGE);

            throw ActionException::invalid(['urls' => Lang::get('mcp_purge_what')]);
        }

        return $actions->purgeUrls($urls, is_string($host) ? $host : null, 'mcp');
    }

    /**
     * Without `apply`: the cache rules as they would be sent (read-only). With `apply` = true:
     * create or update them in every mapped zone (or `zone`), only the package's own rules.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ActionException
     */
    public static function rulesSync(array $args, ?Actions $actions = null): array
    {
        $actions ??= new Actions();
        $zone = $args['zone'] ?? null;

        if (filter_var($args['apply'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return $actions->applyRules($zone);
        }

        $rules = $actions->rules();

        return [
            'applied' => false,
            'zones' => array_values(array_filter(array_map(static fn (array $z) => [
                'zone' => $z['zone'],
                'hosts' => $z['hosts'],
                'active' => $z['active'],
                'current' => $z['current'],
                'expression' => $z['expression'],
                'rules' => $z['rules'],
                'sources' => $z['sources'],
            ], $rules['zones']), static fn (array $z) => !is_string($zone) || $zone === '' || $z['zone'] === strtolower($zone))),
        ];
    }

    /** The one-line error an agent sees. */
    public static function explain(ActionException $e): array
    {
        return $e->errors !== [] ? $e->errors : [$e->error => $e->getMessage()];
    }
}
