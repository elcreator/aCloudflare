<?php

namespace Elcreator\aCloudflare\Edge;

use Elcreator\aCloudflare\Queue\Job;
use RuntimeException;

/**
 * The queued `ip_action` job: places or lifts an edge rule decided on a request that must not
 * wait on Cloudflare. The guard runs again here, through {@see IpActions}.
 *
 * Payload: `{action: place, ip, mode, note, ttl, source, at?}` or `{action: lift, ip, sources}`.
 * A place whose threat was cleared after it was queued (`at`) is dropped. A Cloudflare failure
 * fails the task, so it shows in the queue instead of passing for done.
 */
final class IpActionJob implements Job
{
    public const NAME = 'ip_action';

    /** Per action: a queued place must not absorb the lift that follows it (or the other way round). */
    public static function key(string $action, string $ip): string
    {
        return 'acloudflare:ip:' . $action . ':' . $ip;
    }

    public function handle(array $payload, ?callable $report = null): array
    {
        $actions = IpActions::make();
        $ip = (string) ($payload['ip'] ?? '');

        if (($payload['action'] ?? '') === 'lift') {
            $sources = isset($payload['sources']) && is_array($payload['sources']) ? array_values($payload['sources']) : IpActions::AUTOMATIC;
            $ok = $actions->lift($ip, $sources, (string) ($payload['by'] ?? 'unblock'));

            return ['message' => $ip . ($ok ? ' lifted' : ' not fully lifted'), 'result' => ['ok' => $ok]];
        }

        if (isset($payload['at']) && ThreatListener::clearedSince($ip, (int) $payload['at'])) {
            return ['message' => $ip . ': cleared since queued', 'result' => ['ok' => false, 'reason' => 'cleared', 'rules' => 0]];
        }

        $outcome = $actions->place(
            $ip,
            (string) ($payload['mode'] ?? ''),
            (string) ($payload['note'] ?? ''),
            isset($payload['ttl']) ? (int) $payload['ttl'] : null,
            (string) ($payload['source'] ?? 'aAnalytics'),
        );

        if (!$outcome['ok'] && ($outcome['reason'] ?? '') === 'api') {
            throw new RuntimeException($ip . ': Cloudflare refused the IP Access Rule (see the event log)');
        }

        return [
            'message' => $ip . ': ' . ($outcome['ok'] ? $outcome['rules'] . ' rule(s)' : 'refused (' . ($outcome['reason'] ?? '?') . ')'),
            'result' => $outcome,
        ];
    }
}
