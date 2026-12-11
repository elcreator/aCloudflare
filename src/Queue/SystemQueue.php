<?php

namespace Elcreator\aCloudflare\Queue;

use Elcreator\aCloudflare\Console\JobHandler;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The CMS's own task queue (`system:task-worker`), always present on EVO 3.5.2+.
 *
 * A row in `system_cli_tasks` of type {@see JobHandler::TYPE}: the job appears on the worker
 * health page and inherits leases and cancellation. `SystemTaskService` keeps its queueing method
 * protected, so the row is written here, as aMount and aIMage do.
 */
final class SystemQueue implements Queue
{
    private const MODEL = 'EvolutionCMS\Models\SystemCliTask';

    public function name(): string
    {
        return 'system';
    }

    public function available(): bool
    {
        try {
            return class_exists(self::MODEL)
                && class_exists('EvolutionCMS\Services\SystemTasks\SystemTaskRegistry')
                && Schema::hasTable('system_cli_tasks');
        } catch (Throwable) {
            return false;
        }
    }

    public function health(): array
    {
        if (!$this->available()) {
            return ['ok' => false, 'message' => 'The CMS task queue is not available.'];
        }

        try {
            $payload = (new \EvolutionCMS\Services\SystemTasks\WorkerHealthService())->getStatusPayload();
            $status = (string) ($payload['status'] ?? 'unknown');
        } catch (Throwable) {
            return ['ok' => false, 'message' => 'The worker status is unknown.'];
        }

        return [
            'ok' => in_array($status, ['healthy', 'degraded'], true),
            'message' => 'Task worker: ' . $status . '.',
        ];
    }

    public function push(string $job, array $payload = [], ?string $key = null, int $userId = 0): ?int
    {
        if (!$this->available()) {
            throw new RuntimeException('The CMS task queue is not available.');
        }

        $model = self::MODEL;
        $target = mb_substr($key ?? ($job . ':' . sha1((string) json_encode($payload))), 0, 191);

        // Only a waiting task absorbs a duplicate: one already running may have read stale state.
        $existing = $model::query()
            ->where('type', JobHandler::TYPE)
            ->where('target', $target)
            ->where('status', 'queued')
            ->orderByDesc('id')
            ->first();

        if ($existing !== null) {
            return (int) $existing->getKey();
        }

        $now = now();

        $task = $model::query()->create([
            'uuid' => (string) Str::uuid(),
            'type' => JobHandler::TYPE,
            'target' => $target,
            'requested_version' => '',
            'status' => 'queued',
            'step' => 'queued',
            'progress' => 0,
            'message' => 'Queued',
            'payload_json' => [
                'job' => $job,
                'payload' => $payload,
                'display_title' => mb_substr('aCloudflare: ' . $job, 0, 191),
                'task_type' => JobHandler::TYPE,
            ],
            'result_json' => [],
            'created_by' => $userId > 0 ? $userId : null,
            'locked_by' => '',
            'attempt_count' => 0,
            'worker_host' => '',
            'worker_pid' => null,
            'error_code' => '',
            'catalog_snapshot_hash' => '',
            'requested_by_snapshot' => ['user_id' => $userId],
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return (int) $task->getKey();
    }
}
