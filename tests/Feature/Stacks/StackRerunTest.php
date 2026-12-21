<?php

use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Push\PushEvent;
use App\Services\Push\ThreadPush;
use App\Services\Stacks\ChildOutcomeRecorder;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackText;
use App\Services\Threads\ThreadParticipants;
use App\Services\Threads\ThreadRequesters;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/**
 * A main thread with a finished sub-thread that already has a branch, a pull request and a failed turn.
 *
 * @return array{0: Thread, 1: Thread, 2: YakTask}
 */
function failedChildWorld(?User $requester = null): array
{
    [$parent] = threadWithTask();
    $parent->update(['repo' => 'acme/app']);
    $child = Thread::factory()->child($parent)->create(['name' => 'website', 'repo' => 'acme/website', 'branch' => 'yak/parent/website', 'brief' => 'Change the footer', 'claude_account_id' => $parent->claude_account_id, 'model' => 'sonnet', 'result_summary' => 'Broke the build']);
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => 'acme/website', 'role' => 'primary', 'branch' => 'yak/parent/website', 'pull_request_number' => 7, 'pull_request_url' => 'https://github.com/acme/website/pull/7', 'pull_request_state' => 'open']);
    $task = YakTask::factory()->create(['thread_id' => $child->id, 'description' => 'Change the footer', 'started_by_user_id' => $requester?->id]);
    TaskRun::factory()->create(['thread_id' => $child->id, 'yak_task_id' => $task->id, 'turn_state' => TurnState::Failed]);

    return [$parent, $child, $task];
}

it('rerun uses the same branch and pull request and the new brief', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [$parent, $child, $task] = failedChildWorld();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $child->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'Old failure', 'queued_at' => now()]);

    app(StackActions::class)->rerun($child, $priya, 'Change the footer and the header');

    $child->refresh();
    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->first();
    expect($child->branch)->toBe('yak/parent/website')
        ->and($child->brief)->toBe('Change the footer and the header')
        ->and($child->result_summary)->toBeNull()
        ->and($child->primaryRepository->pull_request_number)->toBe(7)
        ->and($task->fresh()->description)->toBe('Change the footer and the header')
        ->and($run->turn_state)->not->toBe(TurnState::Failed)
        ->and($run->prompt)->toContain('Change the footer and the header')->toContain('same branch')
        ->and(StackThreadMessage::query()->where('text', 'Old failure')->whereNull('delivered_at')->exists())->toBeFalse();
});

it('a person pressing run again gives the sub-thread its automatic tries back', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [, $child] = failedChildWorld();
    $child->forceFill(['failure_retries' => 2])->save();

    app(StackActions::class)->rerun($child, User::factory()->create(), isPersonRequest: true);

    expect($child->fresh()->failure_retries)->toBe(0);
});

it('a press changes the requester only together with the brief', function (?string $brief) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $owner = User::factory()->create();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    [, $child, $task] = failedChildWorld($owner);

    app(StackActions::class)->rerun($child, $priya, $brief, isPersonRequest: true);

    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->first();
    $requesterId = $brief === null ? $owner->id : $priya->id;
    expect($task->fresh()->started_by_user_id)->toBe($owner->id)
        ->and($run->driver_user_id)->toBe($requesterId)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->first()->author_user_id)->toBe($requesterId)
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($child)->pluck('user.id')->all())->toContain($owner->id, $priya->id);
})->with(['the same brief' => null, 'a new brief' => 'Change the header']);

it('a send-back runs for the person who asked, and is neither their message nor their press', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    [$parent, $child] = failedChildWorld($priya);
    foreach ([$priya, User::factory()->create(['name' => 'Sam Lee'])] as $person) {
        app(ThreadParticipants::class)->record($parent, $person);
    }

    app(StackActions::class)->rerun($child, $priya, errorText: 'The export sends nothing.');

    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->first();
    expect($run->driver_user_id)->toBe($priya->id)
        ->and($run->prompt)->toContain('The export sends nothing.')
        ->and(collect(ThreadMessagesData::for($child->fresh()))->pluck('text')->filter()->implode(' '))->not->toContain('Run the work of this sub-thread again')
        ->and(StackText::line(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', 'stack')->where('kind', TurnMessageKind::Steer)->sole()->text))->toBe('New try of this sub-thread')
        ->and(recordedActionKinds($parent))->toBe([]);
});

it('does nothing for a second press while the sub-thread works', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [, $child] = failedChildWorld();
    $priya = User::factory()->create();

    app(StackActions::class)->rerun($child, $priya);
    app(StackActions::class)->rerun($child, $priya);

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(2)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

function failChild(Thread $child, array $runAttributes = []): TaskRun
{
    $run = TaskRun::query()->where('thread_id', $child->id)->latest('id')->firstOrFail();
    // A real failure ends the turn and frees the thread, which the test does by hand.
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => TurnState::Failed, 'runner_failure' => ['category' => 'crash', 'summary' => 'Runner crashed', 'detail' => 'Segmentation fault in the build'], ...$runAttributes])->save();

    return $run;
}

it('a failed sub-thread starts again by itself twice with the error text, then asks', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $priya = User::factory()->create();
    [$parent, $child] = failedChildWorld($priya);
    $recorder = app(ChildOutcomeRecorder::class);

    $recorder->recordFailed($child, failChild($child));

    $second = TaskRun::query()->where('thread_id', $child->id)->latest('id')->first();
    expect($child->fresh()->failure_retries)->toBe(1)
        ->and($second->prompt)->toContain('Segmentation fault in the build')
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->count())->toBe(0);

    $recorder->recordFailed($child, failChild($child));
    expect($child->fresh()->failure_retries)->toBe(2)
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->count())->toBe(0);

    $recorder->recordFailed($child, failChild($child));
    expect($child->fresh()->failure_retries)->toBe(2)
        ->and(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->count())->toBe(1)
        ->and(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(3);
});

it('a failure is told to the person whose request failed, else to the person who asked for the sub-thread', function (bool $hasOwnRequest) {
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    [, $child] = failedChildWorld($priya);
    $child->forceFill(['failure_retries' => 2])->save();
    $run = failChild($child);
    if ($hasOwnRequest) {
        ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Add a footer link', 'author_user_id' => $sam->id, 'author_name' => $sam->name, 'source' => 'thread']);
    }
    $told = [];
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->andReturnUsing(function (PushEvent $event, Thread $thread, array $users) use (&$told): int {
        $told = [...$told, ...array_map(fn (User $user): string => $user->name, $users)];

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect($told)->toBe([$hasOwnRequest ? 'Sam Lee' : 'Priya Shah']);
})->with(['Sam asked for the turn that failed' => true, 'nobody asked for the turn' => false]);

it('account problems, guard stops and stops by a person never start again by themselves', function (string $case) {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [, $child] = failedChildWorld(User::factory()->create());

    match ($case) {
        'account' => $child->update(['blocked_reason' => ThreadBlockReason::AccountInvalid]),
        default => null,
    };
    $run = failChild($child, match ($case) {
        'guard' => ['turn_state' => TurnState::StoppedByGuard],
        'person' => ['turn_state' => TurnState::Interrupted],
        default => [],
    });

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect($child->fresh()->failure_retries)->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(1);
})->with(['account', 'guard', 'person']);

it('other sub-threads continue', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    [$parent, $child] = failedChildWorld(User::factory()->create());
    $sibling = Thread::factory()->child($parent)->create(['name' => 'docs']);
    $siblingTask = YakTask::factory()->create(['thread_id' => $sibling->id]);
    $siblingRun = TaskRun::factory()->create(['thread_id' => $sibling->id, 'yak_task_id' => $siblingTask->id, 'turn_state' => TurnState::Running]);
    $recorder = app(ChildOutcomeRecorder::class);

    foreach (range(1, 3) as $attempt) {
        $recorder->recordFailed($child, failChild($child));
    }

    expect($siblingRun->fresh()->turn_state)->toBe(TurnState::Running)
        ->and($sibling->fresh()->failure_retries)->toBe(0)
        ->and($sibling->fresh()->isOpen())->toBeTrue();
});

function recordedActionKinds(Thread $root): array
{
    return DB::table('thread_events')->where('thread_id', $root->id)->where('type', 'action')->orderBy('sequence')->get()
        ->map(fn ($row): string => json_decode($row->payload, true)['kind'])->all();
}

it('stop, limit, take over, split, drop and rerun are recorded with the person and shown only after shared work', function () {
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('startRunner', 'turn')->andReturnNull()->byDefault();
    $fakes['sandbox']->shouldReceive('destroy')->byDefault();
    Queue::fake();
    $priya = User::factory()->create(['name' => 'Priya Shah']);
    $sam = User::factory()->create(['name' => 'Sam Lee']);
    [$parent, $child] = failedChildWorld($priya);
    $second = Thread::factory()->child($parent)->create(['name' => 'docs', 'claude_account_id' => $parent->claude_account_id]);
    YakTask::factory()->create(['thread_id' => $second->id]);
    foreach ([$child, $second] as $failed) {
        StackThreadMessage::factory()->create(['root_thread_id' => $parent->id, 'from_thread_id' => $failed->id, 'to_thread_id' => $parent->id, 'kind' => StackThreadMessageKind::Failure, 'text' => 'It failed', 'delivered_at' => now()]);
    }
    $actions = app(StackActions::class);

    // A person who works alone sees none of it.
    $actions->setLimit($parent, 2, $priya);
    expect(recordedActionKinds($parent))->toBe([]);

    app(ThreadParticipants::class)->record($parent, $priya);
    app(ThreadParticipants::class)->record($parent, $sam);
    $actions->setLimit($parent, 0, $sam);
    $actions->takeOver($child, $sam);
    $actions->split($second, $priya);
    $actions->drop($second, $priya);
    $actions->rerun($child->fresh(), $sam, isPersonRequest: true);
    $actions->stop($parent, $priya);

    expect(recordedActionKinds($parent))->toBe(['stack.limit', 'stack.taken_over', 'stack.split', 'stack.dropped', 'stack.rerun', 'stack.stopped']);
});
