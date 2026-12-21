<?php

use App\Enums\NotificationType;
use App\Enums\QueuePauseReason;
use App\Enums\RunnerState;
use App\Enums\TaskStatus;
use App\Enums\ThreadSessionKind;
use App\Enums\ThreadVisibility;
use App\Jobs\RunFollowUpJob;
use App\Jobs\SendNotificationJob;
use App\Models\Repository;
use App\Models\StepHold;
use App\Models\Thread;
use App\Models\ThreadDecision;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\ThreadCommands;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadSandbox;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'clear-repo']);
    $this->head = YakTask::factory()->create([
        'repo' => 'clear-repo', 'status' => TaskStatus::AwaitingCi, 'branch_name' => 'yak/ISSUE-1', 'session_id' => null,
        'pr_url' => 'https://github.com/acme/web/pull/1', 'pr_number' => 1, 'thread_id' => null,
    ]);
    $this->thread = app(ThreadFactory::class)->forTask($this->head);
    $this->thread->sessions()->create(['session_id' => 'session-1', 'kind' => ThreadSessionKind::Main]);
    $this->thread->update(['branch' => 'yak/ISSUE-1']);
});

it('matches only a message that is exactly /clear', function (string $text, bool $expected) {
    expect(ClearCommand::matches($text))->toBe($expected);
})->with([['/clear', true], ["  /clear\n", true], ['/clear please', false], ['please /clear', false], ['/Clear', false], ['', false]]);

it('/clear starts a new open thread that links back, and leaves the old thread alone', function () {
    $new = ClearCommand::apply($this->thread, $this->head);

    expect($new->id)->not->toBe($this->thread->id)
        ->and($new->continued_from_thread_id)->toBe($this->thread->id)
        ->and($new->isOpen())->toBeTrue()
        ->and($new->branch)->toBe('yak/ISSUE-1')
        ->and($new->sessions()->count())->toBe(0)
        ->and($this->head->refresh()->thread_id)->toBe($new->id)
        ->and($this->thread->refresh()->isOpen())->toBeTrue()
        ->and($this->thread->sessions()->count())->toBe(1);
});

it('/clear keeps a private thread private with the same owner', function () {
    $owner = User::factory()->create();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id])->save();

    $new = ClearCommand::apply($this->thread->refresh(), $this->head);

    expect($new->refresh()->visibility)->toBe(ThreadVisibility::Private)
        ->and($new->owner_user_id)->toBe($owner->id);
});

it('a person the thread is shared with can open the thread that /clear starts', function () {
    $this->withoutVite();
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $stranger = User::factory()->create();
    $this->thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id])->save();
    ThreadShare::factory()->create(['thread_id' => $this->thread->id, 'user_id' => $guest->id]);

    $new = ClearCommand::apply($this->thread->refresh(), $this->head);

    $this->actingAs($guest)->get(route('threads.show', $new))->assertOk();
    $this->actingAs($stranger)->get(route('threads.show', $new))->assertForbidden();
});

it('a /clear follow-up message switches threads without queueing a turn', function () {
    $result = app(FollowUpTaskFactory::class)->create($this->head, '/clear', 'slack');

    expect($result?->is($this->head))->toBeTrue()
        ->and(Thread::query()->count())->toBe(2)
        ->and($this->head->refresh()->thread_id)->not->toBe($this->thread->id);
    Queue::assertNothingPushed();
});

it('a /clear from a channel while a decision waits clears nothing and tells the channel why', function () {
    $this->thread->forceFill(['queue_paused_reason' => QueuePauseReason::Decision, 'queue_paused_at' => now()])->save();
    ThreadDecision::factory()->create(['thread_id' => $this->thread->id]);

    $result = app(FollowUpTaskFactory::class)->create($this->head, '/clear', 'slack');

    expect($result)->toBeNull()
        ->and(Thread::query()->count())->toBe(1)
        ->and($this->head->refresh()->thread_id)->toBe($this->thread->id);
    Queue::assertPushed(SendNotificationJob::class, fn (SendNotificationJob $job): bool => $job->message === ClearCommand::DECISION_OPEN_SENTENCE && $job->type === NotificationType::Error);
});

it('the next message after /clear runs in the new thread, which resumes nothing', function () {
    app(FollowUpTaskFactory::class)->create($this->head, '/clear', 'slack');
    $newThreadId = $this->head->refresh()->thread_id;

    $child = app(FollowUpTaskFactory::class)->create($this->head, 'Now rename the helper', 'slack');

    expect($child->thread_id)->toBe($newThreadId)
        ->and(app(ThreadFactory::class)->forTask($child)->sessions()->count())->toBe(0);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('/clear please is an ordinary message', function () {
    $child = app(FollowUpTaskFactory::class)->create($this->head, '/clear please', 'slack');

    expect($child->is($this->head))->toBeFalse()
        ->and($child->thread_id)->toBe($this->thread->id)
        ->and(Thread::query()->count())->toBe(1);
    Queue::assertPushed(RunFollowUpJob::class);
});

it('/clear kills the live runner of the old session without waiting on the sandbox, after its held steps end', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'clear-repo']);
    $this->head->update(['thread_id' => $this->thread->id]);
    $this->thread->forceFill(['runner_state' => RunnerState::Idle])->save();
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadSandbox::class)->shouldNotReceive('stop');
    $flagWhenKilled = null;
    $this->mock(ThreadCommands::class)->shouldReceive('kill')->once()->andReturnUsing(function (Thread $thread) use (&$flagWhenKilled): void {
        $flagWhenKilled = $thread->fresh()->fresh_session_pending;
    });

    ClearCommand::apply($this->thread, $this->head);

    expect($flagWhenKilled)->toBeTrue()
        ->and($this->thread->refresh()->fresh_session_pending)->toBeTrue()
        ->and($hold->refresh()->answer?->value)->toBe('ended');
});

it('/clear still forces a fresh session when the kill fails', function () {
    YakTask::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'clear-repo']);
    $this->head->update(['thread_id' => $this->thread->id]);
    $this->thread->forceFill(['runner_state' => RunnerState::Idle])->save();
    $hold = StepHold::factory()->create(['thread_id' => $this->thread->id]);
    $this->mock(ThreadCommands::class)->shouldReceive('kill')->once()->andThrow(new RuntimeException('broker down'));

    ClearCommand::apply($this->thread, $this->head);

    expect($this->thread->refresh()->fresh_session_pending)->toBeTrue()
        ->and($this->thread->runner_state)->toBe(RunnerState::Idle)
        ->and($hold->refresh()->answer?->value)->toBe('ended');
});
