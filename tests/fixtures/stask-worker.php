<?php

/**
 * Runs a job with an array result through the real JobWorker, with sTask's signatures stubbed. A process of
 * its own: the suite asserts that these classes do not exist.
 */

namespace Seiger\sTask\Models {
    class sTaskModel
    {
        public const TASK_STATUS_RUNNING = 50;

        public array $meta = [];

        public array $updates = [];

        public function update(array $values): bool
        {
            $this->updates[] = $values;

            return true;
        }
    }
}

namespace Seiger\sTask\Workers {
    use Seiger\sTask\Models\sTaskModel;

    abstract class BaseWorker
    {
        public array $finished = [];

        public array $progress = [];

        protected function pushProgress(sTaskModel $task, array $delta = []): void
        {
            $this->progress[] = $delta;
        }

        // The signature of sTask 2.x.
        protected function markFinished(sTaskModel $task, ?string $result = null, ?string $message = null): void
        {
            $this->finished[] = [$result, $message];
        }
    }
}

namespace {
    require dirname(__DIR__) . '/bootstrap.php';

    final class AcfArrayResultJob implements \Elcreator\aCloudflare\Queue\Job
    {
        public function handle(array $payload, ?callable $report = null): array
        {
            $report('purge', 50, 'Halfway');

            return ['message' => '1/1 purge(s) sent', 'result' => ['purges' => [$payload]]];
        }
    }

    \Illuminate\Container\Container::setInstance(new AcfTestApp());
    \Elcreator\aCloudflare\Queue\Jobs::register('array', AcfArrayResultJob::class);

    $task = new \Seiger\sTask\Models\sTaskModel();
    $task->meta = ['job' => 'array', 'payload' => ['zone' => 'z1']];

    $worker = new \Elcreator\aCloudflare\Workers\JobWorker();
    $worker->taskMake($task);

    echo json_encode(['finished' => $worker->finished, 'progress' => $worker->progress, 'updates' => $task->updates]);
}
