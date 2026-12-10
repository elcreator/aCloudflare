<?php

namespace Elcreator\aCloudflare\Console;

use Elcreator\aCloudflare\Queue\Jobs;
use EvolutionCMS\Models\SystemCliTask;

// A core without the task registry has no handler interface either; the provider then skips registration.
if (!interface_exists('EvolutionCMS\Interfaces\SystemTaskHandlerInterface')) {
    return;
}

/**
 * Runs one `acloudflare.job` task from the CMS task worker: the job name and payload were stored
 * in `payload_json` by {@see \Elcreator\aCloudflare\Queue\SystemQueue}.
 */
final class JobHandler implements \EvolutionCMS\Interfaces\SystemTaskHandlerInterface
{
    public const TYPE = 'acloudflare.job';

    public function execute(SystemCliTask $task, ?callable $report = null)
    {
        $data = (array) $task->payload_json;
        $job = (string) ($data['job'] ?? '');

        $outcome = Jobs::run($job, (array) ($data['payload'] ?? []), $report);

        return [
            'message' => (string) ($outcome['message'] ?? 'Done'),
            'result' => (array) ($outcome['result'] ?? []),
        ];
    }
}
