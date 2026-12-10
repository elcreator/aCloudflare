<?php

namespace Elcreator\aCloudflare\Queue;

use Elcreator\aCloudflare\Workers\JobWorker;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Throwable;

/**
 * sTask, when it is installed.
 *
 * Soft dependency: sTask's classes are named only as strings, so nothing autoloads them, and the
 * worker class is file-guarded (it does not exist without sTask).
 */
final class STaskQueue implements Queue
{
    public const IDENTIFIER = 'aCloudflareJob';

    private const BASE_WORKER = 'Seiger\sTask\Workers\BaseWorker';

    private const TASK_MODEL = 'Seiger\sTask\Models\sTaskModel';

    private const WORKER_MODEL = 'Seiger\sTask\Models\sWorker';

    private const DISCOVERY = 'Seiger\sTask\Services\WorkerDiscovery';

    public function name(): string
    {
        return 'stask';
    }

    public function available(): bool
    {
        try {
            return class_exists(self::BASE_WORKER)
                && class_exists(self::TASK_MODEL)
                && class_exists(JobWorker::class)
                && Schema::hasTable('s_tasks')
                && Schema::hasTable('s_workers');
        } catch (Throwable) {
            return false;
        }
    }

    public function health(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'message' => 'sTask is not installed.'];
        }

        try {
            $model = self::WORKER_MODEL;
            $worker = $model::query()->where('identifier', self::IDENTIFIER)->first();
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'The sTask worker list is unavailable.'];
        }

        return $worker !== null && $worker->active
            ? ['ok' => true, 'message' => 'sTask worker registered.']
            : ['ok' => true, 'message' => 'sTask is installed; the aCloudflare worker is registered on first use.'];
    }

    public function push(string $job, array $payload = [], ?string $key = null, int $userId = 0): ?int
    {
        if (!$this->available()) {
            throw new RuntimeException('sTask is not installed.');
        }

        static::ensureRegistered();

        $meta = ['job' => $job, 'payload' => $payload, 'key' => $key ?? ''];
        $model = self::TASK_MODEL;

        // sTask hands back the active task for identical meta; with a key, a waiting one is enough.
        if ($key !== null) {
            $existing = $model::findActiveDuplicate(self::IDENTIFIER, 'make', $meta);

            if ($existing !== null && (int) $existing->status === (int) $model::TASK_STATUS_QUEUED) {
                return (int) $existing->getKey();
            }
        }

        $task = app(JobWorker::class)->createTask('make', $meta);

        if ($userId > 0) {
            $task->update(['started_by' => $userId]);
        }

        return (int) $task->getKey();
    }

    /** Make sure sTask knows the worker and has it switched on. Idempotent, never throws. */
    public static function ensureRegistered(): bool
    {
        if (!class_exists(self::BASE_WORKER) || !class_exists(JobWorker::class)) {
            return false;
        }

        try {
            $model = self::WORKER_MODEL;
            $worker = $model::query()->where('identifier', self::IDENTIFIER)->first();

            if ($worker === null) {
                $worker = app(self::DISCOVERY)->registerWorker(JobWorker::class);
            }

            if ($worker !== null && !$worker->active) {
                $worker->active = true;
                $worker->save();
            }

            return $worker !== null;
        } catch (Throwable) {
            return false;
        }
    }
}
