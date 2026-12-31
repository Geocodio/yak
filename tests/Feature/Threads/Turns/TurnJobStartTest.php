<?php

use App\DataTransferObjects\SandboxWake;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Jobs\Concerns\StartsThreadTurns;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\ThreadComments;
use App\Services\Threads\ThreadShell;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeSandboxManager;

require_once __DIR__ . '/../../../Support/ThreadTurnsHelpers.php';

/** The before-turn half of a job alone, without the work that a real job does around it. */
class TurnRewriteStartJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;
    use StartsThreadTurns;

    public int $timeout = 900;

    public CarbonImmutable $queuedAt;

    public ?string $error = null;

    public function __construct(public YakTask $task)
    {
        $this->queuedAt = CarbonImmutable::now();
    }

    public function handle(): bool
    {
        return $this->startThreadTurn(
            Repository::query()->where('slug', $this->task->repo)->firstOrFail(),
            TaskRunKind::Retry,
            fn (): string => 'Do the work',
            fn () => ThreadShell::for(Thread::query()->findOrFail($this->task->thread_id))->run('container', 'git fetch'),
        );
    }

    protected function handleError(string $message): void
    {
        $this->error = $message;
    }
}

beforeEach(function () {
    Queue::fake();
    $this->fakes = fakeTurnCollaborators();
    $this->fakes['commands']->shouldReceive('startRunner', 'turn', 'setModel')->byDefault();
    $this->shell = new FakeSandboxManager;
    app()->bind(ThreadShell::class, fn () => $this->shell);
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
});

/** @return array{0: TurnRewriteStartJob, 1: Thread} */
function turnRewriteJob(array $taskAttributes = []): array
{
    [$thread, $task] = threadWithTask();
    Repository::factory()->create(['slug' => $thread->repo]);
    $task->update(['repo' => $thread->repo, ...$taskAttributes]);
    $job = new TurnRewriteStartJob($task->refresh());
    $job->withFakeQueueInteractions();

    return [$job, $thread];
}

it('writes the turn for the person the task speaks for and keeps the sandbox awake until it is sent', function () {
    [$job, $thread] = turnRewriteJob(['source' => 'slack', 'started_by_user_id' => $this->priya->id, 'author_name' => 'Jonas Lund']);
    $events = [];
    $this->fakes['sandbox']->shouldReceive('holdAwake')->once()->andReturnUsing(function (Thread $held, int $seconds, string $holder) use (&$events): void {
        $events[] = ['hold', $held->id, $seconds, $holder, count($this->shell->commandsMatching('git fetch'))];
    });
    $this->fakes['sandbox']->shouldReceive('releaseHold')->once()->andReturnUsing(function (Thread $held, string $holder) use (&$events): void {
        $events[] = ['release', $held->id, $holder, TaskRun::query()->count()];
    });

    $this->fakes['commands']->shouldReceive('turn')->once()->andReturnUsing(function () use (&$events): void {
        $events[] = ['send'];
    });

    expect($job->handle())->toBeTrue();

    $run = TaskRun::query()->sole();
    $message = ThreadTurnMessage::query()->sole();
    expect($events)->toBe([['hold', $thread->id, 900, "setup:{$job->task->id}", 0], ['send'], ['release', $thread->id, "setup:{$job->task->id}", 1]])
        ->and($run->kind)->toBe(TaskRunKind::Retry)
        ->and($run->prompt)->toStartWith("[Yak: request from Jonas Lund, a name from Slack that Yak has not verified]\n\nDo the work")
        ->and($run->prompt)->not->toContain('Priya Nair')
        ->and($message->author_user_id)->toBeNull()
        ->and($message->author_name)->toBe('Jonas Lund')
        ->and($message->source)->toBe('slack');
});

it('speaks for the person who answered a parked question and takes the comments of everybody along', function () {
    $jonas = User::factory()->create(['name' => 'Jonas Lund']);
    [$job, $thread] = turnRewriteJob(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'author_user_id' => $this->priya->id]);
    $job->task->recordClarificationRound([], 'Which database?');
    app(ThreadComments::class)->add($thread, $this->priya, 'The replica is slow today');
    $job->task->recordClarificationAnswers([], 'Use the replica.', 'Jonas Lund', $jonas->id);
    $job->task->refresh();

    $job->handle();

    expect(TaskRun::query()->sole()->prompt)->toContain('[Yak: request from Jonas Lund]')
        ->toContain('The replica is slow today')
        ->and(ThreadTurnMessage::query()->sole()->author_user_id)->toBe($jonas->id);
});

it('holds the job before it takes anything while a usage limit blocks the thread', function () {
    [$job, $thread] = turnRewriteJob();
    $thread->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();
    $note = PendingSteeringMessage::queueFor($job->task, 'CI failed', 'ci');
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');

    expect($job->handle())->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0)
        ->and($note->fresh())->not->toBeNull()
        ->and($job->task->refresh()->status)->toBe(TaskStatus::Pending);
    $job->assertReleased(300);
});

it('fails the task when the account of the thread is not usable', function (ThreadBlockReason $reason) {
    [$job, $thread] = turnRewriteJob();
    $thread->forceFill(['blocked_reason' => $reason])->save();

    expect($job->handle())->toBeFalse()
        ->and($job->error)->toContain($reason->value)
        ->and(TaskRun::query()->count())->toBe(0);
})->with([ThreadBlockReason::AccountInvalid, ThreadBlockReason::AccountExpired]);

it('queues the start behind a held step before it touches the tree', function () {
    [$job, $thread] = turnRewriteJob(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id]);
    StepHold::factory()->create(['thread_id' => $thread->id]);
    $this->fakes['sandbox']->shouldNotReceive('ensureAwake');

    expect($job->handle())->toBeFalse()
        ->and($this->shell->commandsMatching('git fetch'))->toBeEmpty()
        ->and(TaskRun::query()->count())->toBe(0)
        ->and(PendingSteeringMessage::query()->sole())->source->toBe(PendingSteeringMessage::HELD_START_SOURCE)->author_user_id->toBe($this->priya->id)->text->toBe('Retry');
});

it('comes back later when another turn holds the thread, and lets go of the sandbox', function () {
    [$job, $thread] = turnRewriteJob();
    $thread->forceFill(['lock_holder' => ThreadLockHolder::Sandbox])->save();
    $this->fakes['sandbox']->shouldReceive('releaseHold')->once();

    expect($job->handle())->toBeFalse()
        ->and(TaskRun::query()->count())->toBe(0);
    $job->assertReleased(30);
});

it('comes back later when the sandbox is not ready, and lets go of it', function () {
    $this->fakes['sandbox']->shouldReceive('ensureAwake')->andReturn(SandboxWake::waitingForSlot());
    $this->fakes['sandbox']->shouldReceive('releaseHold')->once();
    [$job] = turnRewriteJob();

    expect($job->handle())->toBeFalse()
        ->and($this->shell->commandsMatching('git fetch'))->toBeEmpty();
    $job->assertReleased(60);
});

it('lets go of the sandbox and reports the error when the setup fails', function () {
    app()->bind(ThreadShell::class, fn () => throw new RuntimeException('no shell'));
    $this->fakes['sandbox']->shouldReceive('releaseHold')->once();
    [$job] = turnRewriteJob();

    expect($job->handle())->toBeFalse()
        ->and($job->error)->toBe('no shell');
});

it('lets the author of the task drive before its starter, and on a stack task only the speaker', function (string $source, bool $authorDrives) {
    $jonas = User::factory()->create();
    [$job] = turnRewriteJob(['source' => $source, 'started_by_user_id' => $this->priya->id, 'author_user_id' => $jonas->id]);

    $job->handle();

    expect(TaskRun::query()->sole()->driver_user_id)->toBe($authorDrives ? $jonas->id : $this->priya->id);
})->with(['a dashboard task' => ['dashboard', true], 'a stack task' => [YakTask::SOURCE_STACK, false]]);
