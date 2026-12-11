<?php

namespace Elcreator\aCloudflare\Purge;

use Elcreator\aCloudflare\Queue\Job;
use Illuminate\Container\Container;

/**
 * The queued `purge` job: sends every journal row still `queued` (left by the merge window or a
 * transient failure). It carries no URLs; the rows do.
 */
final class PurgeJob implements Job
{
    public function handle(array $payload, ?callable $report = null): array
    {
        $outcomes = Container::getInstance()->make(Purger::class)->drain();
        $done = count(array_filter($outcomes, static fn ($o) => $o['status'] === 'done'));

        return [
            'message' => $done . '/' . count($outcomes) . ' purge(s) sent',
            'result' => ['purges' => $outcomes],
        ];
    }
}
