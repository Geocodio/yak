<?php

use App\Enums\TaskStatus;
use App\Enums\TeleportState;
use App\Enums\ThreadKind;
use App\Enums\TurnState;
use App\Jobs\FlushSteeringMessagesJob;
use App\Jobs\SendCoOwnerMessagesJob;
use App\Jobs\Threads\StartRepositoryTurnJob;
use App\Models\Device;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadFileEdit;
use App\Models\ThreadRepository;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\CoOwnerGate;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\FollowUpTaskFactory;
use App\Services\Stacks\ChildSpawner;
use App\Services\Tasks\TaskActions;
use App\Services\Teleport\HeldEvents;
use App\Services\Threads\ThreadRequesters;
use App\Services\Threads\ThreadTurns;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

/**
 * A conversation that only priya, who can write, has taken part in. Each test adds to it.
 */
beforeEach(function (): void {
    $this->repository = Repository::factory()->create(['github_full_name' => 'o/r', 'default_branch' => 'main']);
    $this->priya = User::factory()->create(['name' => 'Priya Nair']);
    $this->sam = User::factory()->create(['name' => 'Sam Lee']);
    $this->jonas = User::factory()->create(['name' => 'Jonas Lund']);
    $this->thread = Thread::factory()->create();
    $this->task = YakTask::factory()->awaitingCi()->create(['repo' => $this->repository->slug, 'thread_id' => $this->thread->id, 'started_by_user_id' => $this->priya->id, 'source' => 'dashboard']);
    requesterSays($this->priya);
    requesterWriters('priya', 'sam');
});

function requesterWriters(string ...$names): ArrayObject
{
    $checked = new ArrayObject;
    $ids = array_map(fn (string $name): int => test()->{$name}->id, $names);
    test()->mock(GitHubWriteAccess::class, fn ($mock) => $mock->shouldReceive('hasWriteAccess')
        ->andReturnUsing(function (Repository $repository, User $user) use ($checked, $ids): bool {
            $checked->append($user->id);

            return in_array($user->id, $ids, true);
        }));

    return $checked;
}

/** @param  array<string, mixed>  $attributes */
function requesterSays(?User $author, array $attributes = [], ?Thread $thread = null, ?YakTask $task = null): void
{
    $run = TaskRun::factory()->create(['yak_task_id' => ($task ?? test()->task)->id, 'thread_id' => ($thread ?? test()->thread)->id, 'started_at' => now()->subHour()]);
    ThreadTurnMessage::factory()->create(['task_run_id' => $run->id, 'author_user_id' => $author?->id, 'author_name' => $author?->name, ...$attributes]);
}

/** @param  array<string, mixed>  $attributes */
function requesterTask(array $attributes, ?Thread $thread = null): YakTask
{
    return YakTask::factory()->create(['thread_id' => ($thread ?? test()->thread)->id, 'parent_task_id' => test()->task->id, 'source' => 'slack', 'started_by_user_id' => test()->priya->id, ...$attributes]);
}

function requesterSubThread(): Thread
{
    return Thread::factory()->create(['parent_thread_id' => test()->thread->id, 'root_thread_id' => test()->thread->id]);
}

function requesterAllCanWrite(?YakTask $task = null): bool
{
    return app(CoOwnerGate::class)->requestersHaveWriteAccess(($task ?? test()->task)->fresh(), test()->repository);
}

function requesterExpectNoCompare(YakTask $task): void
{
    expect(requesterHold($task->fresh()))->toBeNull();
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), '/compare/'));
}

function requesterHold(YakTask $task, int $compareFiles = 1): ?array
{
    configureFakeGitHubApp();
    Bus::fake([SendCoOwnerMessagesJob::class]);
    fakeYakFiles(['config.yml' => "version: 1\nco_owner_gate:\n  mode: enforce\n", 'risk-profile.yml' => concernsYaml()]);
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/o/r/compare/*' => Http::response(['files' => array_fill(0, $compareFiles, ['filename' => 'AGENTS.md', 'status' => 'modified'])]),
    ]);

    return app(CoOwnerGate::class)->hold($task, test()->repository)?->hold_reasons;
}

it('skips the compare when the only person who asked can write', function (): void {
    requesterExpectNoCompare($this->task);
});

it('judges a task without a thread by the person who started it', function (): void {
    $this->task->update(['thread_id' => null]);

    expect(requesterAllCanWrite())->toBeTrue();
});

it('judges the change when one of the people who asked cannot write', function (): void {
    requesterSays($this->jonas);

    expect(requesterHold($this->task->fresh()))->toBe(['floor']);
    Http::assertSent(fn (Request $sent): bool => str_contains($sent->url(), '/compare/'));
});

it('judges a task without a thread whose requester is unknown', function (): void {
    $this->task->update(['thread_id' => null, 'started_by_user_id' => null, 'source' => 'slack']);

    expect(requesterHold($this->task->fresh()))->toBe(['floor']);
});

it('holds when the people in the thread cannot be read', function (): void {
    $this->mock(ThreadRequesters::class, fn ($mock) => $mock->shouldReceive('everyoneWhoAskedIn')->andThrow(new RuntimeException('boom')));

    expect(requesterHold($this->task->fresh()))->toBe(['gate_error']);
});

it('trusts nobody when the thread row of the task cannot be read', function (): void {
    $task = $this->task->fresh();
    $task->thread_id = 999999;

    expect(app(CoOwnerGate::class)->requestersHaveWriteAccess($task, $this->repository))->toBeFalse();
});

it('does not take a thread that nobody asked in as asked by writers', function (): void {
    $this->priya->update(['slack_user_id' => 'U123']);
    $this->task->update(['started_by_user_id' => null, 'source' => 'ci', 'slack_user_id' => 'U123']);
    expect(requesterAllCanWrite())->toBeTrue();

    ThreadTurnMessage::query()->delete();

    expect(requesterAllCanWrite())->toBeFalse();
});

it('stops passing once somebody who cannot write, or whom Yak does not know, shaped the work', function (Closure $join): void {
    expect(requesterAllCanWrite())->toBeTrue();

    $join($this);

    expect(requesterAllCanWrite())->toBeFalse();
})->with([
    'a name without a Yak account' => fn (object $world) => requesterSays(null, ['author_name' => 'Sam Example', 'source' => 'linear']),
    'a steer after a pull request of the task opened' => function (object $world): void {
        requesterSays($world->jonas, ['kind' => 'steer', 'created_at' => now()->subMinutes(2)]);
        $world->task->update(['pr_opened_at' => now()->subMinutes(5)]);
    },
    'a steer before a pull request on another repository' => function (object $world): void {
        requesterSays($world->jonas, ['kind' => 'steer', 'created_at' => now()->subMinutes(10)]);
        requesterTask(['repo' => 'acme/other', 'parent_task_id' => null, 'source' => 'dashboard', 'pr_opened_at' => now()]);
    },
    'a message in a sub-thread' => fn (object $world) => requesterSays($world->jonas, thread: requesterSubThread()),
    'the person who started the task' => fn (object $world) => $world->task->update(['started_by_user_id' => $world->jonas->id]),
    'a late reply from a name without an account' => fn (object $world) => requesterTask(['author_name' => 'Sam Example']),
    'a nameless steer from Linear' => fn (object $world) => requesterSays(null, ['kind' => 'steer', 'source' => 'linear']),
    'a file edit in a sub-thread' => fn (object $world) => ThreadFileEdit::factory()->create(['thread_id' => requesterSubThread()->id, 'user_id' => $world->jonas->id]),
    'a file edit by a deleted user' => fn (object $world) => ThreadFileEdit::factory()->create(['thread_id' => $world->thread->id, 'user_id' => null]),
    'the starter of a sub-thread' => fn (object $world) => requesterTask(['source' => 'stack', 'started_by_user_id' => $world->jonas->id], requesterSubThread()),
    'the author of a follow-up' => fn (object $world) => requesterTask(['author_user_id' => $world->jonas->id]),
    'the author of a follow-up under a source of Yak' => fn (object $world) => requesterTask(['source' => 'dashboard', 'author_user_id' => $world->jonas->id]),
    'a follow-up from Linear with no name at all' => fn (object $world) => requesterTask(['source' => 'linear']),
    'a steering follow-up written before senders were recorded' => fn (object $world) => requesterTask(['source' => 'steering', 'senders_recorded_at' => null]),
    'the thread this one continued from' => function (object $world): void {
        $earlier = Thread::factory()->create();
        $world->thread->update(['continued_from_thread_id' => $earlier->id]);
        requesterSays($world->jonas, thread: $earlier);
    },
    'a later thread that continued from this one' => fn (object $world) => requesterSays($world->jonas, thread: Thread::factory()->create(['continued_from_thread_id' => $world->thread->id])),
    'a teleport from a device' => fn (object $world) => Teleport::factory()->down()->inState(TeleportState::Completed)->create(['thread_id' => $world->thread->id, 'device_id' => Device::factory()->create(['user_id' => $world->jonas->id])->id]),
    'a queued message folded into a retry' => fn (object $world) => DB::table('drained_send_keys')->insert(['root_task_id' => $world->task->id, 'send_key' => (string) Str::uuid(), 'author_user_id' => $world->jonas->id, 'message_uuid' => (string) Str::uuid(), 'created_at' => now()]),
    'a named hand-over between threads' => fn (object $world) => requesterSays(null, ['author_name' => 'Sam Lee', 'source' => PendingSteeringMessage::STACK_SOURCE]),
]);

it('counts the unlinked Slack message that started a thread, also after a writer steers', function (): void {
    ThreadTurnMessage::query()->delete();
    requesterSays(null, ['source' => 'slack']);
    requesterSays($this->priya, ['kind' => 'steer']);

    expect(requesterAllCanWrite())->toBeFalse();
});

it('keeps passing when only writers, or Yak itself, add to the work', function (Closure $join): void {
    $join($this);

    requesterExpectNoCompare($this->task);
})->with([
    'a file edit by a writer' => fn (object $world) => ThreadFileEdit::factory()->create(['thread_id' => $world->thread->id, 'user_id' => $world->sam->id]),
    'a linked writer from Slack' => function (object $world): void {
        $world->task->update(['source' => 'slack', 'slack_user_id' => 'U123', 'author_user_id' => $world->priya->id]);
        requesterSays($world->priya, ['source' => 'slack']);
    },
    'a linked writer from Linear' => function (object $world): void {
        $world->task->update(['source' => 'linear', 'author_user_id' => $world->priya->id]);
        requesterSays($world->priya, ['source' => 'linear']);
    },
    'a CI failure handed to Claude' => fn (object $world) => requesterSays(null, ['kind' => 'steer', 'source' => 'ci']),
    'a hand-over between threads that names nobody' => function (object $world): void {
        $world->task->update(['source' => 'stack']);
        requesterSays(null, ['source' => PendingSteeringMessage::STACK_SOURCE]);
    },
]);

/** The task of a sub-thread that Yak started by itself: it works for nobody, so it uses nobody's connections. */
function requesterSubThreadTask(): YakTask
{
    $child = requesterSubThread();
    $task = requesterTask(['parent_task_id' => null, 'source' => 'stack', 'started_by_user_id' => null, 'repo' => test()->repository->slug], $child);
    requesterSays(null, ['source' => PendingSteeringMessage::STACK_SOURCE], $child, $task);

    return $task;
}

it('judges a sub-thread that works for nobody by the person who started the main thread', function (): void {
    requesterExpectNoCompare(requesterSubThreadTask());
});

it('holds a sub-thread that works for nobody when somebody behind the main thread cannot write', function (Closure $join): void {
    $task = requesterSubThreadTask();
    $join($this);

    expect(requesterHold($task->fresh()))->toBe(['floor']);
})->with([
    'the starter cannot write' => fn (object $world) => $world->task->update(['started_by_user_id' => $world->jonas->id]),
    'the starter is unknown' => fn (object $world) => $world->task->update(['started_by_user_id' => null]),
    'somebody else asked' => fn (object $world) => requesterSays($world->jonas),
]);

it('still holds a sub-thread after the person who asked for it, and cannot write, deletes their account', function (): void {
    Queue::fake();
    $this->thread->update(['repo' => $this->repository->slug]);
    $child = app(ChildSpawner::class)->spawn($this->thread, 'helper', 'Do it.', ThreadKind::Implement, null, requester: $this->jonas);
    $task = $child->tasks()->sole();
    // The first turn of a public sub-thread of a private thread names nobody.
    requesterSays(null, ['source' => PendingSteeringMessage::STACK_SOURCE], $child, $task);
    $this->jonas->delete();

    expect($task->fresh()->started_by_user_id)->toBeNull()
        ->and(requesterAllCanWrite($task))->toBeFalse();
});

it('checks each person of the whole thread family once', function (): void {
    $child = requesterSubThread();
    requesterSays($this->sam, thread: $child);
    requesterSays($this->priya, thread: $child);
    requesterTask(['source' => 'stack', 'started_by_user_id' => $this->sam->id], $child);
    requesterTask(['author_user_id' => $this->sam->id]);
    ThreadFileEdit::factory()->create(['thread_id' => $child->id, 'user_id' => $this->sam->id]);
    $this->task->update(['thread_id' => $child->id]);
    $checked = requesterWriters('priya', 'sam');

    requesterExpectNoCompare($this->task);
    expect($checked->getArrayCopy())->toBe([$this->priya->id, $this->sam->id]);
});

/**
 * The task failed, somebody replied, and a retry folds that reply into the description, as a reply to a stopped task does.
 */
it('still knows who wrote a reply that a retry folded into the task', function (string $source, ?string $sender, bool $isPassing): void {
    Queue::fake();
    $this->task->update(['status' => TaskStatus::Failed, 'branch_name' => null]);
    $author = $sender === null ? null : $this->{$sender};
    $note = PendingSteeringMessage::queueFor($this->task->fresh(), 'Also rename the button', $source, authorName: $author->name ?? 'Sam Example', authorUserId: $author?->id);

    app(TaskActions::class)->retry($this->task->fresh(), note: $note);

    expect($this->task->fresh()->description)->toContain('Replies added in the thread since this request')
        ->and(PendingSteeringMessage::query()->count())->toBe(0);

    if ($isPassing) {
        requesterExpectNoCompare($this->task);
    } else {
        expect(requesterAllCanWrite())->toBeFalse();
    }
})->with([
    'no Yak account' => ['slack', null, false],
    'linked, cannot write' => ['slack', 'jonas', false],
    'typed in the thread, cannot write' => ['thread', 'jonas', false],
    'linked writer' => ['slack', 'sam', true],
]);

/**
 * The run is over and its pull request is open. The queued replies are flushed by the real job, which starts the first
 * waiting request as its own follow-up.
 *
 * @param  list<array{string, string|null}>  $replies  source and the sender, null for somebody without a Yak account
 */
function requesterFlush(array $replies): void
{
    Queue::fake();
    TaskRun::query()->update(['turn_state' => TurnState::Completed->value, 'finished_at' => now()]);

    foreach ($replies as [$source, $sender]) {
        $author = $sender === null ? null : test()->{$sender};
        PendingSteeringMessage::queueFor(test()->task->fresh(), 'Also rename the button', $source, authorName: $source === 'ci' ? null : ($author->name ?? 'Sam Example'), authorUserId: $author?->id);
    }

    YakTask::query()->whereKey(test()->task->id)->update(['status' => TaskStatus::Success->value, 'pr_url' => 'https://github.com/o/r/pull/9', 'pr_number' => 9]);

    (new FlushSteeringMessagesJob(test()->task->id))->handle(app(FollowUpTaskFactory::class));
}

function requesterFollowUp(): YakTask
{
    return YakTask::query()->where('parent_task_id', test()->task->id)->sole();
}

it('judges a follow-up of queued replies by who sent them', function (array $replies, bool $isPassing): void {
    requesterFlush($replies);

    if ($isPassing) {
        requesterExpectNoCompare(requesterFollowUp());
    } else {
        expect(requesterAllCanWrite(requesterFollowUp()))->toBeFalse();
    }
})->with([
    'a CI result' => [[['ci', null]], true],
    'a linked writer' => [[['slack', 'sam']], true],
    'no Yak account' => [[['slack', null]], false],
    'linked, cannot write' => [[['slack', 'jonas']], false],
    'two writers' => [[['slack', 'sam'], ['linear', 'priya']], true],
]);

it('judges each queued request alone, so a waiting one does not count yet', function (): void {
    requesterFlush([['slack', 'sam'], ['linear', 'jonas']]);

    expect(requesterFollowUp()->author_user_id)->toBe($this->sam->id)
        ->and(PendingSteeringMessage::query()->sole()->author_user_id)->toBe($this->jonas->id)
        ->and(requesterAllCanWrite(requesterFollowUp()))->toBeTrue();
});

it('does not forget a sender who cannot write and then deletes their account', function (): void {
    requesterFlush([['slack', 'jonas']]);
    $this->jonas->delete();

    expect(requesterAllCanWrite(requesterFollowUp()))->toBeFalse();
});

it('keeps a reply queued when its sender cannot be recorded', function (): void {
    Exceptions::fake();
    DB::beforeExecuting(function (string $query): void {
        if (str_starts_with(strtolower(ltrim($query)), 'insert') && str_contains($query, 'drained_send_keys')) {
            throw new RuntimeException('recording failed');
        }
    });

    requesterFlush([['slack', null]]);

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'recording failed');
    expect(PendingSteeringMessage::query()->where('root_task_id', $this->task->id)->count())->toBe(1)
        ->and(YakTask::query()->where('parent_task_id', $this->task->id)->exists())->toBeFalse()
        ->and(DB::table('drained_send_keys')->count())->toBe(0);
});

it('judges a comment on a second repository by its author, who may write only there', function (): void {
    $context = pendingRunYak(['source' => 'dashboard', 'started_by_user_id' => $this->priya->id, 'repo' => $this->repository->slug]);
    Repository::factory()->create(['slug' => 'acme-web', 'github_full_name' => 'acme/web']);
    $row = ThreadRepository::factory()->for($context['thread'])->changes()->withPullRequest(12)->create(['repo' => 'acme-web', 'branch' => 'yak/x']);
    expect(requesterAllCanWrite($context['task']))->toBeTrue();

    (new StartRepositoryTurnJob($row->id, 'Repository: acme/web. Rename the field.', 5, 'outside-dev'))->handle(app(ThreadTurns::class), app(HeldEvents::class));

    expect(requesterAllCanWrite($context['task']))->toBeFalse();
});
