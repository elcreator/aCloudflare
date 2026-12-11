<?php

namespace Elcreator\aCloudflare\Queue;

use Elcreator\aCloudflare\Support\Config;
use Elcreator\aCloudflare\Support\Lang;
use RuntimeException;

/**
 * Chooses the queue that carries a job.
 *
 * For retries and long jobs only: a purge caused by a save runs after the response through
 * `evo()->deferAfterResponse()`, because the core worker takes one task per minute.
 *
 * `auto` prefers sTask when it is installed and usable, otherwise the CMS's system task queue.
 * `system` and `stask` force one.
 */
final class Dispatcher
{
    /** @throws RuntimeException when sTask is forced but not usable */
    public static function driver(): Queue
    {
        $system = new SystemQueue();
        $stask = new STaskQueue();

        return match (Config::queueDriver()) {
            'system' => $system,
            'stask' => $stask->available() ? $stask : throw new RuntimeException(Lang::get('queue_stask_missing')),
            default => $stask->available() ? $stask : $system,
        };
    }

    /**
     * @param array<string, mixed> $payload
     * @return int|null the carrying queue's task id
     */
    public static function push(string $job, array $payload = [], ?string $key = null, int $userId = 0): ?int
    {
        return static::driver()->push($job, $payload, $key, $userId);
    }

    /**
     * Both queues' health, the active driver and the commands that keep them moving.
     *
     * @return array<string, mixed>
     */
    public static function status(): array
    {
        $system = new SystemQueue();
        $stask = new STaskQueue();

        try {
            $active = static::driver()->name();
            $error = null;
        } catch (RuntimeException $e) {
            $active = null;
            $error = $e->getMessage();
        }

        $hints = [];

        if ($active === 'system' || $active === null) {
            $hints[] = ['queue' => 'system', 'message' => Lang::get('queue_hint_system'), 'command' => 'php core/artisan system:task-worker'];
        }

        if ($active === 'stask') {
            $hints[] = ['queue' => 'stask', 'message' => Lang::get('queue_hint_stask'), 'command' => 'php core/artisan stask:worker'];
        }

        $hints[] = ['queue' => 'cron', 'message' => Lang::get('queue_hint_cron'), 'command' => '* * * * * cd /path/to/core && php artisan schedule:run >> /dev/null 2>&1'];

        return [
            'driver' => $active,
            'configured' => Config::queueDriver(),
            'error' => $error,
            'queues' => [
                'system' => ['available' => $system->available()] + $system->health(),
                'stask' => ['available' => $stask->available()] + $stask->health(),
            ],
            'hints' => $hints,
        ];
    }
}
