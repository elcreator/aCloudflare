<?php

use Elcreator\aCloudflare\Console\JobHandler;
use Elcreator\aCloudflare\Queue\Dispatcher;
use Elcreator\aCloudflare\Queue\Job;
use Elcreator\aCloudflare\Queue\Jobs;
use Elcreator\aCloudflare\Queue\STaskQueue;
use Elcreator\aCloudflare\Queue\SystemQueue;
use EvolutionCMS\Models\SystemCliTask;

final class AcfEchoJob implements Job
{
    public static array $seen = [];

    public function handle(array $payload, ?callable $report = null): array
    {
        self::$seen[] = $payload;

        if ($report !== null) {
            $report('echo', 50, 'Halfway');
        }

        return ['message' => 'Echoed', 'result' => $payload];
    }
}

beforeEach(function () {
    acfReset();
    Jobs::forget('echo');
    AcfEchoJob::$seen = [];
});

it('uses the CMS task queue when sTask is not installed', function () {
    expect((new STaskQueue())->available())->toBeFalse()
        ->and((new SystemQueue())->available())->toBeTrue()
        ->and(Dispatcher::driver()->name())->toBe('system');
});

it('refuses a forced sTask driver that is not installed', function () {
    config(['cms.settings.aCloudflare.queue.driver' => 'stask']);

    expect(fn () => Dispatcher::driver())->toThrow(RuntimeException::class, 'sTask is not installed');
});

it('treats an unknown driver setting as auto', function () {
    config(['cms.settings.aCloudflare.queue.driver' => 'redis']);

    expect(Dispatcher::driver()->name())->toBe('system');
});

it('queues a job as one system task carrying its name and payload', function () {
    $id = Dispatcher::push('echo', ['zone' => 'z1'], null, 7);

    $task = SystemCliTask::query()->findOrFail($id);

    expect($task->type)->toBe(JobHandler::TYPE)
        ->and($task->status)->toBe('queued')
        ->and((int) $task->created_by)->toBe(7)
        ->and($task->payload_json['job'])->toBe('echo')
        ->and($task->payload_json['payload'])->toBe(['zone' => 'z1']);
});

it('deduplicates by key while the task is waiting, not once it runs', function () {
    $first = Dispatcher::push('echo', ['n' => 1], 'sync:z1');
    $again = Dispatcher::push('echo', ['n' => 2], 'sync:z1');

    expect($again)->toBe($first);

    SystemCliTask::query()->whereKey($first)->update(['status' => 'running']);

    expect(Dispatcher::push('echo', ['n' => 3], 'sync:z1'))->not->toBe($first)
        ->and(SystemCliTask::query()->count())->toBe(2);
});

it('runs a queued task through the handler', function () {
    Jobs::register('echo', AcfEchoJob::class);
    $task = SystemCliTask::query()->findOrFail(Dispatcher::push('echo', ['zone' => 'z1']));
    $steps = [];

    $outcome = (new JobHandler())->execute($task, function (string $step, int $progress, string $message) use (&$steps) {
        $steps[] = [$step, $progress, $message];
    });

    expect($outcome)->toBe(['message' => 'Echoed', 'result' => ['zone' => 'z1']])
        ->and(AcfEchoJob::$seen)->toBe([['zone' => 'z1']])
        ->and($steps)->toBe([['echo', 50, 'Halfway']]);
});

it('fails a task whose job nothing registered, in English even without a translator', function () {
    $task = SystemCliTask::query()->findOrFail(Dispatcher::push('gone', []));

    expect(fn () => (new JobHandler())->execute($task))->toThrow(RuntimeException::class, 'Unknown aCloudflare job "gone".');
});

it('reports both queues and the active driver', function () {
    $status = Dispatcher::status();

    expect($status['driver'])->toBe('system')
        ->and($status['configured'])->toBe('auto')
        ->and($status['error'])->toBeNull()
        ->and($status['queues']['stask']['available'])->toBeFalse()
        ->and($status['queues']['system']['available'])->toBeTrue()
        ->and(array_column($status['hints'], 'queue'))->toBe(['system', 'cron']);
});

it('never registers the sTask worker without sTask', function () {
    expect(STaskQueue::ensureRegistered())->toBeFalse();
});

it('finishes an sTask task whose job returns an array result', function () {
    $process = proc_open(
        [PHP_BINARY, dirname(__DIR__) . '/fixtures/stask-worker.php'],
        [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
        $pipes,
        null,
        ['EVO_CORE_PATH_TEST' => ACLOUDFLARE_EVO_CORE] + getenv(),
    );
    $output = stream_get_contents($pipes[1]);

    expect(proc_close($process))->toBe(0, $output)
        ->and(json_decode($output, true))->toBe([
            'finished' => [[null, '1/1 purge(s) sent']],
            'progress' => [['status' => 'running', 'progress' => 50, 'message' => 'Halfway']],
            'updates' => [['status' => 50]],
        ]);
});
