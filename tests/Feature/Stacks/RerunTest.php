<?php

use App\Enums\RepositoryPermission;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadLockHolder;
use App\Enums\ThreadStatus;
use App\Enums\TurnMessageKind;
use App\Enums\TurnState;
use App\Http\Resources\ThreadMessagesData;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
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
require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/** @return array{0: Thread, 1: Thread} a main thread and a sub-thread with a failed turn, a branch and a pull request */
function stackNewsFailedWork(?User $asker = null): array
{
    fakeTurnCollaborators()['commands']->shouldReceive('startRunner', 'turn');
    [$parent] = threadWithTask();
    $child = stackNewsChild($parent, ['name' => 'website', 'branch' => 'yak/parent/website', 'brief' => 'Change the footer', 'claude_account_id' => $parent->claude_account_id, 'result_summary' => 'Broke the build'], $asker);
    stackNewsRun($child, TurnState::Failed);

    return [$parent, $child];
}

function stackNewsLastRun(Thread $thread): TaskRun
{
    return TaskRun::query()->where('thread_id', $thread->id)->latest('id')->firstOrFail();
}

/** @return list<string> */
function stackNewsActions(Thread $root): array
{
    return DB::table('thread_events')->where('thread_id', $root->id)->where('type', 'action')->orderBy('sequence')->pluck('payload')->map(fn (string $payload): string => json_decode($payload, true)['kind'])->all();
}

it('runs a sub-thread again on the same branch and pull request with the new brief', function (): void {
    [$parent, $child] = stackNewsFailedWork();
    ThreadRepository::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'role' => 'primary', 'branch' => $child->branch, 'pull_request_number' => 7]);
    $child->forceFill(['failure_retries' => 2])->save();
    $old = stackNewsReport($child, 'Old failure', StackThreadMessageKind::Failure);

    app(StackActions::class)->rerun($child, User::factory()->create(), 'Change the footer and the header', isPersonRequest: true);

    $child->refresh();
    expect($child)->branch->toBe('yak/parent/website')->brief->toBe('Change the footer and the header')->result_summary->toBeNull()->failure_retries->toBe(0)
        ->and($child->primaryRepository->pull_request_number)->toBe(7)
        ->and($child->tasks()->sole()->description)->toBe('Change the footer and the header')
        ->and(stackNewsLastRun($child)->turn_state)->not->toBe(TurnState::Failed)
        ->and(stackNewsLastRun($child)->prompt)->toContain('Change the footer and the header', 'same branch')
        ->and($old->fresh()->delivered_at)->not->toBeNull();
});

it('works for the person who wrote a new brief, and else for the person it worked for', function (?string $brief): void {
    [$asker, $presser] = User::factory()->count(2)->create()->all();
    [, $child] = stackNewsFailedWork($asker);

    app(StackActions::class)->rerun($child, $presser, $brief, isPersonRequest: true);

    $run = stackNewsLastRun($child);
    $requester = $brief === null ? $asker : $presser;
    expect($child->tasks()->sole()->started_by_user_id)->toBe($asker->id)
        ->and($run->driver_user_id)->toBe($requester->id)
        ->and(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('kind', TurnMessageKind::Prompt)->sole()->author_user_id)->toBe($requester->id)
        ->and(app(ThreadRequesters::class)->everyoneWhoAskedIn($child)->pluck('user.id')->all())->toContain($asker->id, $presser->id);
})->with(['the same brief' => null, 'a new brief' => 'Change the header']);

it('sends work back with the error text, which is not the message or the press of a person', function (): void {
    [$asker, $other] = User::factory()->count(2)->create()->all();
    [$parent, $child] = stackNewsFailedWork($asker);
    app(ThreadParticipants::class)->record($parent, $asker);
    app(ThreadParticipants::class)->record($parent, $other);

    app(StackActions::class)->rerun($child, $asker, errorText: 'The export sends nothing.');

    $run = stackNewsLastRun($child);
    expect($run->driver_user_id)->toBe($asker->id)
        ->and($run->prompt)->toContain('The export sends nothing.')
        ->and(collect(ThreadMessagesData::for($child->fresh()))->pluck('text')->filter()->implode(' '))->not->toContain('Run the work of this sub-thread again')
        ->and(StackText::line(ThreadTurnMessage::query()->where('task_run_id', $run->id)->where('source', 'stack')->where('kind', TurnMessageKind::Steer)->sole()->text))->toBe('New try of this sub-thread')
        ->and(stackNewsActions($parent))->toBe([]);
});

it('does nothing for a second press while the sub-thread works', function (): void {
    [, $child] = stackNewsFailedWork();
    $person = User::factory()->create();

    app(StackActions::class)->rerun($child, $person);
    app(StackActions::class)->rerun($child, $person);

    expect(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(2)
        ->and(PendingSteeringMessage::query()->count())->toBe(0);
});

it('records what people did to a stack once two of them work in it', function (): void {
    Queue::fake();
    [$first, $second] = User::factory()->count(2)->create()->all();
    $parent = Thread::factory()->create();
    $failed = fn (): Thread => tap(stackNewsChild($parent), fn (Thread $child) => stackNewsReport($child, 'It failed', StackThreadMessageKind::Failure, ['delivered_at' => now()]));
    [$taken, $split] = [$failed(), $failed()];
    fakeTurnCollaborators()['sandbox']->shouldReceive('destroy');
    $actions = app(StackActions::class);

    $actions->setLimit($parent, 2, $first);
    expect(stackNewsActions($parent))->toBe([]);

    app(ThreadParticipants::class)->record($parent, $first);
    app(ThreadParticipants::class)->record($parent, $second);
    $actions->setLimit($parent, 0, $second);
    $actions->takeOver($taken, $second);
    $actions->split($split, $first);
    $actions->drop($split, $first);
    $actions->rerun($taken->fresh(), $second, isPersonRequest: true);
    $actions->stop($parent, $first);

    expect(stackNewsActions($parent))->toBe(['stack.limit', 'stack.taken_over', 'stack.split', 'stack.dropped', 'stack.rerun', 'stack.stopped']);
});

it('hides running again from a person who cannot see the thread', function (string $why): void {
    Queue::fake();
    $person = User::factory()->create();
    $root = $why === 'private stack' ? Thread::factory()->private()->create() : Thread::factory()->create();
    $child = stackNewsChild($root);
    stackNewsRun($child, TurnState::Failed);

    if ($why === 'repository they cannot open') {
        askGitHubWhoOpensRepositories();
        letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, User::factory()->create());
    }

    $this->actingAs($person)->post(route('threads.rerun', $why === 'not a sub-thread' ? $root : $child))->assertNotFound();

    expect(TaskRun::query()->withoutGlobalScopes()->count())->toBe(1)
        ->and(StackThreadMessage::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with(['private stack', 'repository they cannot open', 'not a sub-thread']);

/** Ends the last turn of the sub-thread as a failure and frees the thread, as the runner does. */
function stackNewsFail(Thread $child, TurnState $state = TurnState::Failed): TaskRun
{
    $run = stackNewsLastRun($child);
    Thread::query()->whereKey($child->id)->update(['lock_holder' => ThreadLockHolder::None, 'lock_turn_id' => null]);
    $run->forceFill(['turn_state' => $state, 'runner_failure' => ['category' => 'crash', 'summary' => 'Runner crashed', 'detail' => 'Segmentation fault in the build']])->save();

    return $run;
}

it('starts a failed sub-thread again twice with the error, then tells the main thread, and leaves the others alone', function (): void {
    [$parent, $child] = stackNewsFailedWork(User::factory()->create());
    $sibling = stackNewsChild($parent, ['name' => 'docs']);
    $siblingRun = stackNewsRun($sibling, TurnState::Running);
    $failures = fn (): int => StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->count();
    $recorder = app(ChildOutcomeRecorder::class);

    foreach ([1, 2] as $try) {
        $recorder->recordFailed($child, stackNewsFail($child));

        expect($child->fresh()->failure_retries)->toBe($try)
            ->and(stackNewsLastRun($child)->prompt)->toContain('Segmentation fault in the build')
            ->and($failures())->toBe(0);
    }

    $recorder->recordFailed($child, stackNewsFail($child));

    expect($child->fresh()->failure_retries)->toBe(2)
        ->and($failures())->toBe(1)
        ->and(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(3)
        ->and($siblingRun->fresh()->turn_state)->toBe(TurnState::Running)
        ->and($sibling->fresh())->failure_retries->toBe(0)->status->toBe(ThreadStatus::Open);
});

it('never starts a sub-thread again by itself after an account problem, a guard stop or a stop by a person', function (TurnState $state, ?ThreadBlockReason $reason): void {
    [, $child] = stackNewsFailedWork(User::factory()->create());
    $child->forceFill(['blocked_reason' => $reason])->save();

    app(ChildOutcomeRecorder::class)->recordFailed($child, stackNewsFail($child, $state));

    expect($child->fresh()->failure_retries)->toBe(0)
        ->and(TaskRun::query()->where('thread_id', $child->id)->count())->toBe(1);
})->with([
    'account problem' => [TurnState::Failed, ThreadBlockReason::AccountInvalid],
    'guard stop' => [TurnState::StoppedByGuard, null],
    'stop by a person' => [TurnState::Interrupted, null],
]);

it('tells a failure to the person whose turn failed, else to the person who asked for the sub-thread', function (bool $hasOwnRequest): void {
    [$asker, $other] = User::factory()->count(2)->create()->all();
    [, $child] = stackNewsFailedWork($asker);
    $child->forceFill(['failure_retries' => 2])->save();
    $run = stackNewsFail($child);
    $hasOwnRequest && ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'kind' => TurnMessageKind::Prompt, 'text' => 'Add a footer link', 'source' => 'thread', 'author_user_id' => $other->id, 'author_name' => $other->name]);
    $told = [];
    $push = Mockery::mock(ThreadPush::class);
    $push->shouldReceive('send')->once()->andReturnUsing(function (PushEvent $event, Thread $thread, array $people) use (&$told): int {
        $told = array_map(fn (User $person): int => $person->id, $people);

        return 1;
    });
    app()->instance(ThreadPush::class, $push);

    app(ChildOutcomeRecorder::class)->recordFailed($child, $run);

    expect($told)->toBe([$hasOwnRequest ? $other->id : $asker->id]);
})->with(['the turn had a request of its own' => true, 'nobody asked for the turn' => false]);
