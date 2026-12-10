<?php

namespace Elcreator\aCloudflare\Queue;

/**
 * Something that carries a named job to a worker.
 */
interface Queue
{
    /** Short stable name: system | stask. */
    public function name(): string;

    /** Whether this queue can be used on this installation at all. */
    public function available(): bool;

    /** @return array{ok: bool, message: string} */
    public function health(): array;

    /**
     * Queue a job. `$key` deduplicates: while a task with the same key is still waiting, it is
     * returned instead of a second one (two saves in a row need one rule sync, not two).
     *
     * @param array<string, mixed> $payload JSON-safe data for the job
     * @return int|null the queue's task id
     */
    public function push(string $job, array $payload = [], ?string $key = null, int $userId = 0): ?int;
}
