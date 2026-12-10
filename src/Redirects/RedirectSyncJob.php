<?php

namespace Elcreator\aCloudflare\Redirects;

use Elcreator\aCloudflare\Queue\Job;
use RuntimeException;

/**
 * The queued `redirects_sync` job: re-sends the redirect rules after the list changed (or on
 * `cloudflare:redirects --apply --queue`). Payload `{zone?: string}`. A refused zone fails the
 * task; a zone cut to the plan's quota does not (that is the expected Free-plan outcome).
 */
final class RedirectSyncJob implements Job
{
    public function handle(array $payload, ?callable $report = null): array
    {
        $zone = isset($payload['zone']) && is_string($payload['zone']) && $payload['zone'] !== '' ? $payload['zone'] : null;
        $results = RedirectSync::make()->apply($zone);
        $failed = array_values(array_filter($results, static fn (array $r) => $r['status'] === 'failed'));

        if ($failed !== []) {
            throw new RuntimeException('Redirect sync failed for ' . implode(', ', array_column($failed, 'zone')) . ': ' . ($failed[0]['error'] ?? ''));
        }

        return ['message' => count($results) . ' zone(s) in sync', 'result' => ['zones' => $results]];
    }
}
