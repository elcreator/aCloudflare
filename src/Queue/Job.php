<?php

namespace Elcreator\aCloudflare\Queue;

/**
 * One kind of background work (a purge retry, a rule sync, a doctor run), run by whichever queue
 * carried it. Registered by name in {@see Jobs}; the payload is plain JSON-safe data.
 */
interface Job
{
    /**
     * @param array<string, mixed> $payload what {@see Dispatcher::push()} was given
     * @param callable|null $report `function (string $step, int $progress, string $message): void`
     * @return array{message?: string, result?: array} both keys optional
     *
     * @throws \Throwable any failure; the carrying queue records the task as failed
     */
    public function handle(array $payload, ?callable $report = null): array;
}
