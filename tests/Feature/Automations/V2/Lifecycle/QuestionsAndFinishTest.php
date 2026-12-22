<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Models\Automation;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Automations\AutomationNotice;
use App\Services\Automations\AutomationOutcomes;
use App\Services\Automations\AutomationRunner;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FilesystemSandboxManager;

beforeEach(function () {
    Queue::fake();
    Mail::fake();
    $this->app->instance(SandboxManager::class, new FilesystemSandboxManager);
    $this->person = User::factory()->create();
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'repository' => 'acme/app',
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'daily_limit' => 48,
    ]);
    $this->start = function (): array {
        $run = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);
        $thread = Thread::query()->findOrFail($run->thread_id);
        $turn = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id, 'source' => 'automation']);

        return [$run, $thread, $turn];
    };
    $this->end = function (TaskRun $turn): void {
        $turn->update(['turn_state' => TurnState::Completed, 'finished_at' => now()]);
        event(new TurnCompleted($turn));
    };
    $this->ask = fn (Thread $thread) => $thread->forceFill(['open_questions' => [['id' => 'q1', 'userId' => null, 'runId' => null, 'questions' => [['text' => 'Which one?', 'options' => []]]]]])->save();
});

it('a turn that ends with a question keeps the run waiting and the thread open, and tells the owner', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);

    ($this->end)($turn);

    expect($run->refresh()->state)->toBe(AutomationRunState::Running)->and($run->asked_at)->not->toBeNull()
        ->and($thread->refresh()->status)->toBe(ThreadStatus::Open);
    Mail::assertSentCount(0);
});

it('tells the owner once, right away', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);
    $notice = Mockery::mock(AutomationNotice::class);
    $notice->shouldReceive('tellCreator')->once()->withArgs(fn ($automation, string $sentence) => str_contains($sentence, 'waiting for your answer'));
    app()->instance(AutomationNotice::class, $notice);

    ($this->end)($turn);
    app(AutomationOutcomes::class)->turnEnded($thread, $turn);

    expect($run->refresh()->asked_at)->not->toBeNull();
});

it('skips the next run while one waits for an answer, for seven days', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);
    ($this->end)($turn);
    $run->forceFill(['started_at' => now()->subDays(3)])->save();

    $next = app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time);

    expect($next->state)->toBe(AutomationRunState::Skipped)->and($next->headline)->toContain('waits for your answer');

    $run->forceFill(['asked_at' => now()->subDays(8)])->save();

    expect(app(AutomationRunner::class)->start($this->automation->refresh(), AutomationRunReason::Time)->state)->not->toBe(AutomationRunState::Skipped);
});

it('the answer ends the waiting when the next turn starts', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);
    ($this->end)($turn);
    $answer = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->first()->id]);

    app(AutomationOutcomes::class)->turnStarting($thread, $answer);

    expect($run->refresh()->asked_at)->toBeNull()->and($answer->refresh()->automation_run_id)->toBe($run->id);
});

it('the sweep nudges a run that waited seven days', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);
    ($this->end)($turn);

    $this->artisan('automations:sweep-questions')->assertSuccessful();
    expect(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(1);

    $run->forceFill(['asked_at' => now()->subDays(8)])->save();
    $this->artisan('automations:sweep-questions')->assertSuccessful();

    expect($run->refresh()->asked_at->isAfter(now()->subMinute()))->toBeTrue()
        ->and(TaskRun::query()->where('thread_id', $thread->id)->count())->toBe(2);
});

it('closing the thread of a waiting run settles it as skipped, not failed', function () {
    [$run, $thread, $turn] = ($this->start)();
    ($this->ask)($thread);
    ($this->end)($turn);
    $thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now()])->save();

    $this->artisan('automations:sweep-questions')->assertSuccessful();

    expect($run->refresh()->state)->toBe(AutomationRunState::Skipped)->and($run->headline)->toBe('Closed without an answer.')
        ->and($run->asked_at)->toBeNull();
});

it('a run whose thread goes away during its turn is skipped, not failed, and pauses nothing', function (Closure $goesAway, bool $isAsking, string $headline) {
    [$run, $thread] = ($this->start)();
    $isAsking && ($this->ask)($thread);

    $goesAway($thread->refresh());

    expect($run->refresh()->state)->toBe(AutomationRunState::Skipped)->and($run->headline)->toBe($headline)
        ->and($run->finished_at)->not->toBeNull()
        ->and($this->automation->refresh()->is_active)->toBeTrue();
})->with([
    'close' => [fn (Thread $thread) => app(ThreadCloser::class)->close($thread, 'manual')],
    'delete' => [fn (Thread $thread) => app(ThreadDeleter::class)->delete($thread)],
])->with([
    'asking' => [true, 'Closed without an answer.'],
    'working' => [false, 'Closed before it finished.'],
]);

it('a close that fails at the sandbox leaves a run waiting for its answer, and settles one whose turn it cut short', function (bool $isWaiting, AutomationRunState $state) {
    [$run, $thread, $turn] = ($this->start)();
    if ($isWaiting) {
        ($this->ask)($thread);
        ($this->end)($turn);
    }
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new RuntimeException('Incus is away'));

    expect(fn () => app(ThreadCloser::class)->close($thread->refresh(), 'manual'))->toThrow(RuntimeException::class);

    expect($thread->refresh()->status)->toBe(ThreadStatus::Open)
        ->and($run->refresh()->state)->toBe($state);
})->with([
    'waiting for an answer' => [true, AutomationRunState::Running],
    'working' => [false, AutomationRunState::Skipped],
]);

it('the sweep settles the run also when the sandbox cannot be destroyed', function () {
    [$run, $thread, $turn] = ($this->start)();
    $turn->update(['turn_state' => TurnState::Running, 'finished_at' => null]);
    $thread->forceFill(['status' => ThreadStatus::Closed, 'closed_at' => now(), 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'box'])->save();
    $this->partialMock(ThreadSandbox::class)->shouldReceive('destroy')->andThrow(new RuntimeException('Incus is away'));

    $this->artisan('yak:thread-sandboxes');

    expect($run->refresh()->state)->toBe(AutomationRunState::Skipped);
});

it('finished records the result, then pauses the automation with the headline as the reason', function () {
    [$run, $thread, $turn] = ($this->start)();

    app(YakToolRouter::class)->handle($thread, new YakToolCall('f1', 'finish_run', ['outcome' => 'finished', 'headline' => 'The migration is complete']));

    expect($run->refresh()->state)->toBe(AutomationRunState::Result)->and($run->headline)->toBe('The migration is complete')
        ->and($this->automation->refresh()->is_active)->toBeFalse()->and($this->automation->paused_reason)->toBe('The migration is complete')
        ->and($this->automation->next_run_at)->toBeNull();
});

it('keeps a run asking when its thread moves on to another repository', function () {
    [$run, $thread] = ($this->start)();
    $run->forceFill(['asked_at' => now()])->save();
    $moved = Thread::factory()->create(['automation_run_id' => $run->id]);
    $run->forceFill(['thread_id' => $moved->id])->save();

    app(ThreadCloser::class)->close($thread, 'moved');

    expect($run->refresh()->state)->toBe(AutomationRunState::Running)->and($run->asked_at)->not->toBeNull();

    app(ThreadCloser::class)->close($moved, 'closed');

    expect($run->refresh()->state)->toBe(AutomationRunState::Skipped)->and($run->headline)->toBe('Closed without an answer.');
});
