<?php

namespace Elcreator\aCloudflare\Queue;

use Elcreator\aCloudflare\Support\Lang;
use RuntimeException;

/**
 * Job name => class. Both queues carry only the name and the payload, so a task queued by an
 * older release still finds its job after an update, and an unknown name fails loudly.
 */
final class Jobs
{
    /** @var array<string, class-string<Job>> */
    private static array $jobs = [];

    /** @param class-string<Job> $class */
    public static function register(string $name, string $class): void
    {
        self::$jobs[$name] = $class;
    }

    public static function forget(string $name): void
    {
        unset(self::$jobs[$name]);
    }

    public static function has(string $name): bool
    {
        return isset(self::$jobs[$name]);
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::$jobs);
    }

    /**
     * @return array{message?: string, result?: array}
     * @throws RuntimeException for a job name nothing registered
     */
    public static function run(string $name, array $payload = [], ?callable $report = null): array
    {
        $class = self::$jobs[$name] ?? null;

        if ($class === null) {
            throw new RuntimeException(Lang::get('job_unknown', ['job' => $name]));
        }

        $job = function_exists('app') ? app($class) : new $class();

        return (array) $job->handle($payload, $report);
    }
}
