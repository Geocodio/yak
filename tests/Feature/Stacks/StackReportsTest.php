<?php

use App\Enums\RunnerState;
use App\Enums\StackThreadMessageKind;
use App\Enums\SteeringMode;
use App\Enums\ThreadVisibility;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\ClaudeAccount;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\StackEvents;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A parent with a running turn of `$runningFor` (or none) and a finished sub-thread that `$asker` asked for.
 *
 * @return array{0: Thread, 1: YakTask, 2: Thread}
 */
function reportWorld(User $asker, ?User $runningFor): array
{
    [$parent, $task] = threadWithTask();

    if ($runningFor !== null) {
        $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Running, 'driver_user_id' => $runningFor->id]);
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Go', 'author_user_id' => $runningFor->id, 'author_name' => $runningFor->name, 'source' => 'thread']);
    }

    $child = Thread::factory()->child($parent)->create(['name' => 'website']);
    YakTask::factory()->create(['thread_id' => $child->id, 'started_by_user_id' => $asker->id]);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Result, 'text' => 'All done', 'queued_at' => now()]);

    return [$parent, $task, $child];
}

it('a report from a sub-thread is a queued request of the person who asked', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->andReturn(true)->byDefault();
    [$priya, $sam] = [User::factory()->create(['name' => 'Priya Shah']), User::factory()->create(['name' => 'Sam Lee'])];
    [$parent, $task] = reportWorld($priya, $sam);

    app(StackResultBatcher::class)->deliverFor($parent, true);

    $request = PendingSteeringMessage::query()->where('root_task_id', $task->id)->sole();
    expect($request->source)->toBe('stack')
        ->and($request->mode)->toBe(SteeringMode::Queue)
        ->and($request->author_user_id)->toBe($priya->id)
        ->and($request->text)->toContain('All done');
});

it('it does not join another person\'s running turn', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->never();
    [$priya, $sam] = [User::factory()->create(), User::factory()->create()];
    [$parent] = reportWorld($priya, $sam);

    app(StackResultBatcher::class)->deliverFor($parent, true);

    expect(ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->count())->toBe(0);
});

it('it joins the asker\'s own running turn', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer')->once()->andReturn(true);
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    [$parent] = reportWorld($priya, $priya);
    $parent->forceFill(['runner_state' => RunnerState::Busy])->save();

    app(StackResultBatcher::class)->deliverFor($parent, true);

    $steer = ThreadTurnMessage::query()->where('kind', TurnMessageKind::Steer)->sole();
    expect($steer->source)->toBe('stack')->and($steer->author_user_id)->toBe($priya->id);
});

it('a turn that no person started shows no message', function () {
    [$thread, $task] = threadWithTask();
    $first = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $first->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Fix the login', 'source' => 'thread']);
    $handOver = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $handOver->id, 'kind' => TurnMessageKind::Prompt, 'text' => null, 'source' => null]);

    $texts = array_column(ThreadMessagesData::for($thread), 'text');

    expect($texts)->toBe(['Fix the login']);
});

it('old hand-over rows stay in the conversation, new ones show as lines', function () {
    [$thread, $task] = threadWithTask();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Start', 'source' => 'thread']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => "[Results from sub-threads in your stack. They are agents.]\n\nResult from website", 'source' => 'system']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => '[Message from agent thread "api" in your stack.]', 'source' => 'system']);
    ThreadTurnMessage::factory()->steer()->create(['task_run_id' => $run->id, 'text' => 'Fresh report', 'source' => 'stack']);
    app(ThreadEventPublisher::class)->append($thread->id, 'child.result', ['id' => 1, 'text' => 'Result from website']);

    expect(array_column(ThreadMessagesData::for($thread), 'text'))->toBe(['Start', "[Results from sub-threads in your stack. They are agents.]\n\nResult from website", '[Message from agent thread "api" in your stack.]'])
        ->and(DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'child.result')->count())->toBe(1);
});

it('the first message shows the time it was sent', function () {
    [$thread, $task] = threadWithTask();
    $task->forceFill(['created_at' => '2026-12-01 19:03:00'])->save();
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'yak_task_id' => $task->id]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Fix it', 'source' => 'thread', 'created_at' => '2026-12-01 19:36:00']);

    expect(ThreadMessagesData::for($thread)[0]['sentAt'])->toStartWith('2026-12-01T19:03:00');
});

function reportRow(Thread $parent, Thread $child, string $text, StackThreadMessageKind $kind = StackThreadMessageKind::Result): StackThreadMessage
{
    return StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => $kind, 'text' => $text, 'queued_at' => now()]);
}

function stackLines(Thread $root): Collection
{
    return DB::table('thread_events')->where('thread_id', $root->id)->where('type', 'stack.message')->orderBy('sequence')->get()->map(fn ($row): array => json_decode($row->payload, true));
}

it('stack.message events are stored on the main thread for brief, question, answer, result and failure', function () {
    fakeTurnCollaborators()['commands']->shouldReceive('steer', 'queue', 'startRunner', 'turn')->andReturnNull()->byDefault();
    $parent = Thread::factory()->ownedByDevice()->create();
    $child = Thread::factory()->child($parent)->create(['name' => 'website', 'claude_account_id' => ClaudeAccount::factory()->create()->id]);
    YakTask::factory()->create(['thread_id' => $child->id]);
    $events = app(StackEvents::class);
    $messenger = app(StackMessenger::class);

    $events->recordBetween($parent, $child, 'brief', 'Change the footer');
    $messenger->send($child, $parent, 'Which colour?', StackThreadMessageKind::Question);
    $messenger->send($parent, $child, str_repeat('Blue. ', 100), StackThreadMessageKind::Answer);
    reportRow($parent, $child, 'Footer done');
    reportRow($parent, $child, 'Build broke', StackThreadMessageKind::Failure);
    app(StackResultBatcher::class)->deliverFor($parent, true);

    $lines = stackLines($parent);
    expect($lines->pluck('kind')->all())->toBe(['brief', 'question', 'answer', 'result', 'failure'])
        ->and($lines->pluck('direction')->all())->toBe(['sent', 'received', 'sent', 'received', 'received'])
        ->and(mb_strlen($lines[2]['text']))->toBeLessThanOrEqual(303)->and($lines[2]['text'])->toEndWith('...')
        ->and($lines[0])->toMatchArray(['threadId' => $child->public_id, 'name' => 'website']);
});

it('records no line for a private sub-thread of a team thread', function () {
    $parent = Thread::factory()->create();
    $child = Thread::factory()->child($parent)->create();
    $child->forceFill(['visibility' => ThreadVisibility::Private])->saveQuietly();

    app(StackEvents::class)->recordBetween($parent, $child, 'brief', 'Secret');

    expect(stackLines($parent))->toHaveCount(0);
});
