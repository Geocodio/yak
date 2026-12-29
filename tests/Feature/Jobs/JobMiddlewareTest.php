<?php

use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Middleware\ClaimsTaskAtomically;
use App\Jobs\Middleware\LimitsConcurrentSetups;
use App\Jobs\Middleware\PausesDuringDrain;
use App\Jobs\RunYakJob;
use App\Models\Repository;
use App\Models\YakTask;
use Illuminate\Support\Facades\Cache;

/** A job that only records whether it was released. */
function infraReleasableJob(?object $task = null): object
{
    return new class($task)
    {
        /** @var list<int> */
        public array $releases = [];

        public function __construct(public ?object $task) {}

        public function release(int $delay = 0): void
        {
            $this->releases[] = $delay;
        }
    };
}

function infraRanThrough(object $middleware, object $job): bool
{
    $ran = false;
    $middleware->handle($job, function () use (&$ran): void {
        $ran = true;
    });

    return $ran;
}

function infraSetupTask(string $repository, TaskStatus $status = TaskStatus::Running): void
{
    YakTask::factory()->create(['repo' => $repository, 'mode' => TaskMode::Setup, 'status' => $status]);
}

it('claims a pending task before the job runs', function () {
    $task = YakTask::factory()->pending()->create(['attempts' => 0]);

    expect(infraRanThrough(new ClaimsTaskAtomically, new RunYakJob($task)))->toBeTrue()
        ->and($task->fresh())->status->toBe(TaskStatus::Running)->attempts->toBe(1)
        ->and($task->fresh()->started_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

it('drops a job whose task another copy owns', function () {
    $task = YakTask::factory()->running()->create(['attempts' => 1]);
    $job = new RunYakJob($task);

    expect(infraRanThrough(new ClaimsTaskAtomically, $job))->toBeFalse()
        ->and($job->taskClaimLost)->toBeTrue()
        ->and($task->fresh())->status->toBe(TaskStatus::Running)->attempts->toBe(1);
});

it('lets a job pass that cannot claim its task', function () {
    $job = infraReleasableJob(YakTask::factory()->pending()->make());

    expect(infraRanThrough(new ClaimsTaskAtomically, $job))->toBeTrue();
});

it('runs a setup while fewer than two other repositories are being set up', function () {
    infraSetupTask('acme/one');
    infraSetupTask('acme/self');
    infraSetupTask('acme/waiting', TaskStatus::Pending);
    $job = infraReleasableJob((object) ['repo' => 'acme/self']);

    expect(infraRanThrough(new LimitsConcurrentSetups, $job))->toBeTrue()
        ->and($job->releases)->toBe([]);
});

it('releases a setup while two other repositories are being set up, also when they read pending', function () {
    Repository::factory()->create(['slug' => 'acme/one', 'setup_status' => 'pending']);
    infraSetupTask('acme/one');
    infraSetupTask('acme/two');
    $job = infraReleasableJob((object) ['repo' => 'acme/waiting']);

    expect(infraRanThrough(new LimitsConcurrentSetups, $job))->toBeFalse()
        ->and($job->releases)->toBe([20]);
});

it('holds jobs back by the phase of a deploy drain', function (mixed $flag, ?int $threadId, bool $runs) {
    if ($flag !== null) {
        Cache::put(PausesDuringDrain::CACHE_KEY, $flag, now()->addMinutes(10));
    }
    $job = infraReleasableJob(YakTask::factory()->make(['thread_id' => $threadId]));

    expect(infraRanThrough(new PausesDuringDrain, $job))->toBe($runs)
        ->and($job->releases)->toBe($runs ? [] : [60]);
})->with([
    'no drain' => [null, null, true],
    'an older drain, one-shot job' => [true, null, false],
    'an older drain, thread job' => [true, 1, false],
    'one-shots drain, thread job' => [PausesDuringDrain::ONE_SHOTS, 1, true],
    'one-shots drain, one-shot job' => [PausesDuringDrain::ONE_SHOTS, null, false],
    'last step, thread job' => [PausesDuringDrain::ALL, 1, false],
]);

it('runs a job during a drain that cannot be released', function () {
    Cache::put(PausesDuringDrain::CACHE_KEY, true, now()->addMinutes(10));

    expect(infraRanThrough(new PausesDuringDrain, new stdClass))->toBeTrue();
});
