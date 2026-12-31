<?php

use App\Enums\TaskRunKind;
use App\Enums\ThreadAgentStatus;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\AfterTurn\FinishFollowUpTurnJob;
use App\Jobs\PrepareShellUserJob;
use App\Jobs\RetirePersonGhTokensJob;
use App\Listeners\DispatchAfterTurnWork;
use App\Listeners\PushTurnFinished;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\PushEvent;
use App\Services\Push\PushRecipients;
use App\Services\Push\ThreadPush;
use App\Services\Threads\ThreadAgents;
use App\Services\Threads\ThreadList;
use App\Services\Threads\ThreadRequestStatus;
use Illuminate\Support\Facades\Queue;

/** A reply of Claude's to a finished agent. */
function agentReplyRun(Thread $thread, TurnState $state = TurnState::Completed): TaskRun
{
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);

    return TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id, 'kind' => TaskRunKind::AgentFollowUp, 'turn_state' => $state, 'driver_user_id' => null]);
}

function finishAgent(ThreadAgent $agent): void
{
    $agent->update(['status' => ThreadAgentStatus::Completed, 'finished_at' => now()]);
}

it('treats a reply to an agent as quiet only while another runs, it succeeded and nobody wrote into it', function () {
    $thread = Thread::factory()->create();
    $run = agentReplyRun($thread);
    $running = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    expect(ThreadAgents::isQuietTurn($run))->toBeTrue();

    finishAgent($running);
    expect(ThreadAgents::isQuietTurn($run))->toBeFalse();

    $running->update(['status' => ThreadAgentStatus::Running, 'finished_at' => null]);
    $run->update(['turn_state' => TurnState::Failed]);
    expect(ThreadAgents::isQuietTurn($run))->toBeFalse();

    $run->update(['turn_state' => TurnState::Completed]);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id]);
    expect(ThreadAgents::isQuietTurn($run))->toBeFalse();
});

it('sends no push for a reply to one agent while another still runs, and one when none does', function () {
    $thread = Thread::factory()->create();
    $run = agentReplyRun($thread);
    $running = ThreadAgent::factory()->create(['thread_id' => $thread->id]);
    $sent = [];
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, mixed $to, mixed $recipients, string $body, string $key) use (&$sent): int {
        $sent[] = [$event, $key];

        return 1;
    });
    $recipients = Mockery::mock(PushRecipients::class);
    $recipients->shouldReceive('forTurn')->andReturn([]);
    $listener = new PushTurnFinished($push, $recipients);

    $listener->handleCompleted(new TurnCompleted($run));
    expect($sent)->toBe([]);

    finishAgent($running);
    $listener->handleCompleted(new TurnCompleted($run));
    expect($sent)->toBe([[PushEvent::TurnFinished, "run-{$run->id}"]]);
});

it('holds the after-turn work of a reply until the last agent has finished', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $run = agentReplyRun($thread);
    $running = ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($run));
    expect(array_keys(Queue::pushedJobs()))->each->toBeIn([RetirePersonGhTokensJob::class, PrepareShellUserJob::class]);

    finishAgent($running);
    app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($run));
    Queue::assertPushed(FinishFollowUpTurnJob::class, fn (FinishFollowUpTurnJob $job): bool => $job->taskRunId === $run->id);
});

it('announces a held back reply once when the last agent ends with no reply to come', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $run = agentReplyRun($thread);
    [$first] = ThreadAgent::factory()->count(2)->create(['thread_id' => $thread->id]);

    app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($run));
    expect($run->refresh()->quiet_unannounced_at)->not->toBeNull();

    // One agent ending is not enough; the last one is.
    finishAgent($first);
    Queue::assertNotPushed(FinishFollowUpTurnJob::class);
    app(ThreadAgents::class)->failAll($thread);
    app(ThreadAgents::class)->failAll($thread);

    Queue::assertPushed(FinishFollowUpTurnJob::class, 1);
    expect($run->refresh()->quiet_unannounced_at)->toBeNull();
});

it('lets a later reply speak for the held back ones', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $quiet = agentReplyRun($thread);
    $quiet->update(['quiet_unannounced_at' => now()]);
    $last = agentReplyRun($thread);

    app(DispatchAfterTurnWork::class)->handle(new TurnCompleted($last));

    expect($quiet->refresh()->quiet_unannounced_at)->toBeNull();
    Queue::assertPushed(FinishFollowUpTurnJob::class, 1);
});

it('still announces a failed reply to an agent while others run', function () {
    Queue::fake();
    $thread = Thread::factory()->create();
    $run = agentReplyRun($thread, TurnState::Failed);
    ThreadAgent::factory()->create(['thread_id' => $thread->id]);

    app(DispatchAfterTurnWork::class)->handle(new TurnFailed($run));

    Queue::assertPushed(FinishFollowUpTurnJob::class);
});

it('lists a thread as working while an agent runs and as done once it has finished', function () {
    $thread = Thread::factory()->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'status' => 'success']);
    $agent = ThreadAgent::factory()->create(['thread_id' => $thread->id]);
    $inStatus = fn (string $status): array => ThreadRequestStatus::scope(Thread::query()->withoutGlobalScopes(), [$status])->pluck('id')->all();

    expect(ThreadRequestStatus::for($thread)['key'])->toBe('working')
        ->and($inStatus('working'))->toBe([$thread->id])
        ->and($inStatus('done'))->toBe([]);

    finishAgent($agent);

    expect(ThreadRequestStatus::for($thread)['key'])->toBe('done')
        ->and($inStatus('working'))->toBe([])
        ->and($inStatus('done'))->toBe([$thread->id]);
});

it('shows a thread in the list as running while an agent runs after the reply', function () {
    $user = User::factory()->create();
    $busy = Thread::factory()->create(['created_by_user_id' => $user->id]);
    $idle = Thread::factory()->create(['created_by_user_id' => $user->id]);
    ThreadAgent::factory()->create(['thread_id' => $busy->id]);

    $statuses = collect(ThreadList::for($user)['threads'])->pluck('status', 'id');

    expect($statuses[$busy->public_id])->toBe('running')->and($statuses[$idle->public_id])->not->toBe('running');
});
