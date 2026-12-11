<?php

namespace Elcreator\aCloudflare\Rules;

use Elcreator\aCloudflare\Queue\Job;
use RuntimeException;

/**
 * The queued `rules_sync` job: re-applies the cache rules after the bypass list changed (or on
 * `cloudflare:rules --apply --queue`). Payload `{zone?: string}`. A zone Cloudflare refused fails
 * the task, so it shows in the queue instead of passing for done.
 */
final class RuleSyncJob implements Job
{
    public function handle(array $payload, ?callable $report = null): array
    {
        $zone = isset($payload['zone']) && is_string($payload['zone']) && $payload['zone'] !== '' ? $payload['zone'] : null;
        $results = RuleSync::make()->apply($zone);
        $failed = array_values(array_filter($results, static fn (array $r) => $r['status'] === 'failed'));

        if ($failed !== []) {
            throw new RuntimeException('Cache rule sync failed for ' . implode(', ', array_column($failed, 'zone')) . ': ' . ($failed[0]['error'] ?? ''));
        }

        return ['message' => count($results) . ' zone(s) in sync', 'result' => ['zones' => $results]];
    }
}
