<?php

namespace Elcreator\aCloudflare\Workers;

use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Queue\STaskQueue;
use Elcreator\aCloudflare\Support\Lang;

// Keep the package loadable on installations without the optional sTask.
if (!class_exists('Seiger\sTask\Workers\BaseWorker')) {
    return;
}

/**
 * Runs one aCloudflare job as one sTask task (see {@see Jobs}).
 */
class JobWorker extends \Seiger\sTask\Workers\BaseWorker
{
    public function identifier(): string
    {
        return STaskQueue::IDENTIFIER;
    }

    public function scope(): string
    {
        return 'aCloudflare';
    }

    public function icon(): string
    {
        return '<i class="fab fa-cloudflare"></i>';
    }

    public function title(): string
    {
        return Lang::get('queue_worker_title');
    }

    public function description(): string
    {
        return Lang::get('queue_worker_description');
    }

    /** Jobs are queued by aCloudflare itself; there is nothing to configure here. */
    public function renderWidget(): string
    {
        return '';
    }

    /** @throws \Throwable when the job fails, so sTask records the task as failed */
    public function taskMake(\Seiger\sTask\Models\sTaskModel $task, array $opt = []): void
    {
        $meta = $opt + (array) $task->meta;
        $job = (string) ($meta['job'] ?? '');

        @set_time_limit(0);
        $task->update(['status' => \Seiger\sTask\Models\sTaskModel::TASK_STATUS_RUNNING]);

        $outcome = Jobs::run($job, (array) ($meta['payload'] ?? []), function (string $step, int $progress, string $message) use ($task) {
            $this->pushProgress($task, ['status' => 'running', 'progress' => $progress, 'message' => $message]);
        });

        // sTask's result is the path of a file to download, never job data; the message carries the summary.
        $this->markFinished($task, null, (string) ($outcome['message'] ?? 'Done'));
    }
}
