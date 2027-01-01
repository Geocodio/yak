<?php

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Enums\RepositoryPermission;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\TaskStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadStatus;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\ResearchYakJob;
use App\Jobs\RetryYakJob;
use App\Jobs\RunYakJob;
use App\Models\AutomationRun;
use App\Models\Device;
use App\Models\Repository;
use App\Models\SshKey;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadAgent;
use App\Models\ThreadFileEdit;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Models\YakTask;
use App\Services\FollowUpTaskFactory;
use App\Services\Macs\MacAccess;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Ssh\SandboxSshAddress;
use App\Services\Ssh\TerminalTokens;
use App\Services\Threads\ClearCommand;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadDeleter;
use App\Services\Threads\ThreadFactory;
use App\Services\Threads\ThreadMessageSender;
use App\Services\Threads\ThreadReopener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';
require_once __DIR__ . '/../../Support/FinishTurnHelpers.php';

const MAC_OFF = 'Mac builds are off for this repository. A Yak admin can turn them on.';
const MAC_NOT_A_PERSON = 'Only a thread that a person started can use a Mac.';
const MAC_NOBODY = 'Yak cannot tell which person this turn works for, so it cannot use a Mac.';

beforeEach(function (): void {
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create(['name' => 'Jane Cooper']);
    $this->priya = User::factory()->withGitHub(102, 'priya')->create(['name' => 'Priya Shah']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'mac_builds_enabled' => true]);
    letOpen($this->repository, RepositoryPermission::Write, $this->jane);
    letOpen($this->repository, RepositoryPermission::Read, $this->priya);
});

/**
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $task
 */
function macThread(array $attributes = [], array $task = []): Thread
{
    $thread = Thread::factory()->create($attributes + ['source' => ThreadSource::Dashboard, 'created_by_user_id' => test()->jane->id]);
    YakTask::factory()->create($task + ['thread_id' => $thread->id, 'repo' => $thread->repo]);

    return $thread;
}

/** @param  array<string, mixed>  $prompt */
function macTurn(Thread $thread, array $prompt = [], array $run = []): TaskRun
{
    $turn = TaskRun::factory()->create($run + ['thread_id' => $thread->id, 'yak_task_id' => $thread->tasks()->withoutGlobalScopes()->value('id'), 'turn_state' => TurnState::Running]);
    ThreadTurnMessage::factory()->create($prompt + ['task_run_id' => $turn->id, 'author_user_id' => test()->jane->id, 'source' => 'thread', 'text' => 'Build the app']);

    return $turn;
}

/** @param  array<string, mixed>  $message */
function macSteer(TaskRun $turn, array $message): void
{
    ThreadTurnMessage::factory()->steer()->create($message + ['task_run_id' => $turn->id, 'source' => 'thread', 'text' => 'Also this']);
}

function macRefusal(Thread $thread): ?string
{
    return app(MacAccess::class)->refusal($thread->fresh());
}

function macAutomationThread(): Thread
{
    return macThread(['source' => ThreadSource::Automation, 'automation_run_id' => AutomationRun::factory()->create()->id]);
}

function subThread(Thread $parent): Thread
{
    $child = Thread::factory()->child($parent)->create(['source' => ThreadSource::Stack, 'created_by_user_id' => test()->jane->id, 'brief_by_user_id' => test()->jane->id]);
    YakTask::factory()->create(['thread_id' => $child->id, 'repo' => $child->repo, 'started_by_user_id' => test()->jane->id]);

    return $child;
}

function separateThread(Thread $from, array $attributes = []): Thread
{
    return macThread($attributes, ['context' => json_encode([YakTask::STARTED_FROM_THREAD => $from->id])]);
}

test('a person with write access who started the thread may use a Mac', function () {
    $thread = macThread();
    macTurn($thread);

    expect(macRefusal($thread))->toBeNull()
        ->and(app(MacAccess::class)->personFor($thread)?->id)->toBe($this->jane->id);
});

test('the switch of the repository must be on', function () {
    $this->repository->update(['mac_builds_enabled' => false]);
    $thread = macThread();
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_OFF);
});

test('a thread that Yak started is refused', function (ThreadSource $source) {
    $thread = macThread(['source' => $source]);
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
})->with([ThreadSource::Sentry, ThreadSource::Automation, ThreadSource::RepositoryResearch, ThreadSource::PreviewRepair]);

test('a thread without a creator is refused, whoever asks in it', function () {
    $thread = macThread(['created_by_user_id' => null]);
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
});

test('review and setup threads are refused', function (TaskMode $mode) {
    $thread = macThread(task: ['mode' => $mode]);
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
})->with([TaskMode::Review, TaskMode::Setup]);

test('read access is not enough', function () {
    $thread = macThread();
    macTurn($thread, ['author_user_id' => $this->priya->id]);

    expect(macRefusal($thread))->toBe('Priya Shah needs write access to this repository on GitHub to use a Mac.');
});

test('a turn that Yak started itself counts as the starter', function () {
    $thread = macThread();
    macTurn($thread, ['author_user_id' => null, 'source' => 'ci']);

    expect(macRefusal($thread))->toBeNull();
});

test('somebody else who wrote into a turn of Yak leaves it with nobody', function () {
    $thread = macThread();
    macSteer(macTurn($thread, ['author_user_id' => null, 'source' => 'ci']), ['author_user_id' => $this->priya->id]);

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('words of somebody without write access in the turn of a writer refuse', function () {
    $thread = macThread();
    macSteer(macTurn($thread), ['author_user_id' => $this->priya->id]);

    expect(macRefusal($thread))->toBe('Priya Shah needs write access to this repository on GitHub to use a Mac.');
});

test('words of an outsider in the turn of a writer refuse', function () {
    $thread = macThread();
    macSteer(macTurn($thread), ['author_user_id' => null, 'author_name' => 'Sam', 'source' => 'slack']);

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('a report of a sub-thread or of Yak in the turn of a writer does not refuse', function (string $source) {
    $thread = macThread();
    macSteer(macTurn($thread), ['author_user_id' => null, 'source' => $source]);

    expect(macRefusal($thread))->toBeNull();
})->with(['stack', 'ci', 'system']);

test('an outsider without an account counts as nobody', function () {
    $thread = macThread();
    macTurn($thread, ['author_user_id' => null, 'author_name' => 'Sam', 'source' => 'slack']);

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('without an active turn there is nobody', function () {
    $thread = macThread();
    macTurn($thread, run: ['turn_state' => TurnState::Completed]);

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('a turn that keeps the limits of an automation has nobody', function () {
    $thread = macThread();
    macTurn($thread, ['author_user_id' => null, 'source' => 'automation']);

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('a sub-thread follows its root', function () {
    $child = subThread(macThread());
    macTurn($child);
    $automated = subThread(macAutomationThread());
    macTurn($automated);

    expect(macRefusal($child))->toBeNull()
        ->and(macRefusal($automated))->toBe(MAC_NOT_A_PERSON);
});

test('a separate thread follows the threads it was started from', function () {
    $good = separateThread(macThread());
    macTurn($good);
    $bad = separateThread(subThread(separateThread(macAutomationThread())));
    macTurn($bad);

    expect(macRefusal($good))->toBeNull()
        ->and(macRefusal($bad))->toBe(MAC_NOT_A_PERSON);
});

test('the switch must be on where the starting thread works', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => false]);
    $thread = separateThread(macThread(['repo' => 'acme/docs']));
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_OFF);
});

test('a starting thread that is gone, or a loop, refuses', function () {
    $from = macThread();
    $orphan = separateThread($from);
    macTurn($orphan);
    $from->tasks()->delete();
    $from->delete();

    $loop = separateThread($first = macThread());
    $first->tasks()->firstOrFail()->update(['context' => json_encode([YakTask::STARTED_FROM_THREAD => $loop->id])]);
    macTurn($loop);

    expect(macRefusal($orphan))->toBe(MAC_NOT_A_PERSON)
        ->and(macRefusal($loop))->toBe(MAC_NOT_A_PERSON);
});

test('the answer does not depend on who is signed in', function () {
    $private = ['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id];
    $thread = separateThread(macThread($private), $private);
    macTurn($thread);

    // Yak's reply to background agents works for the person of the turn that started them.
    $followUp = macThread($private);
    $origin = macTurn($followUp, run: ['turn_state' => TurnState::Completed]);
    $reply = macTurn($followUp, ['author_user_id' => null, 'source' => 'system'], ['kind' => TaskRunKind::AgentFollowUp]);
    ThreadAgent::factory()->create(['thread_id' => $followUp->id, 'task_run_id' => $origin->id, 'follow_up_run_id' => $reply->id]);

    $automated = macThread($private + ['automation_run_id' => AutomationRun::factory()->create()->id]);
    macTurn($automated, ['author_user_id' => null, 'source' => 'system']);

    $this->actingAs($this->priya);

    expect(app(MacAccess::class)->refusal($thread))->toBeNull()
        ->and(app(MacAccess::class)->refusal($followUp))->toBeNull()
        ->and(app(MacAccess::class)->refusal($automated))->toBe(MAC_NOT_A_PERSON)
        ->and(app(MacAccess::class)->personFor($automated))->toBeNull();
});

const MAC_PRIYA_READS = 'Priya Shah needs write access to this repository on GitHub to use a Mac.';

test('a reader who saved a file in the thread refuses, also without a turn of theirs', function () {
    $thread = macThread();
    macTurn($thread);
    ThreadFileEdit::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->priya->id]);

    expect(macRefusal($thread))->toBe(MAC_PRIYA_READS);
});

test('a reader who teleported the thread refuses', function () {
    $thread = macThread();
    macTurn($thread);
    Teleport::factory()->create(['thread_id' => $thread->id, 'user_id' => $this->priya->id]);

    expect(macRefusal($thread))->toBe(MAC_PRIYA_READS);
});

test('a thread made in a turn that a reader steered refuses', function (Closure $make) {
    $parent = macThread();
    macSteer(macTurn($parent), ['author_user_id' => $this->priya->id]);
    $made = $make($parent);
    macTurn($made);

    expect(macRefusal($made))->toBe(MAC_PRIYA_READS);
})->with([
    'sub-thread' => [fn (Thread $parent): Thread => subThread($parent)],
    'separate thread' => [fn (Thread $parent): Thread => separateThread($parent)],
]);

test('a turn of Yak after an earlier turn of a reader or an outsider refuses', function (Closure $prompt, string $refusal) {
    $thread = macThread();
    macTurn($thread, $prompt(), ['turn_state' => TurnState::Completed]);
    macTurn($thread, ['author_user_id' => null, 'source' => 'ci']);

    expect(macRefusal($thread))->toBe($refusal);
})->with([
    'reader' => [fn (): array => ['author_user_id' => test()->priya->id], MAC_PRIYA_READS],
    'outsider' => [fn (): array => ['author_user_id' => null, 'author_name' => 'Sam', 'source' => 'slack'], MAC_NOBODY],
]);

test('a thread that two writers worked in stays allowed', function () {
    $sam = User::factory()->withGitHub(104, 'sam')->create();
    letOpen($this->repository, RepositoryPermission::Write, $sam);
    $thread = macThread();
    macSteer(macTurn($thread), ['author_user_id' => $sam->id]);
    ThreadFileEdit::factory()->create(['thread_id' => $thread->id, 'user_id' => $sam->id]);

    expect(macRefusal($thread))->toBeNull();
});

test('a CI turn of Yak in a thread of writers stays allowed', function () {
    $thread = macThread();
    macTurn($thread, run: ['turn_state' => TurnState::Completed]);
    macTurn($thread, ['author_user_id' => null, 'source' => 'ci']);

    expect(macRefusal($thread))->toBeNull();
});

test('a thread that continues another one follows it', function () {
    $good = macThread(['continued_from_thread_id' => macThread()->id]);
    macTurn($good);
    $automated = macThread(['continued_from_thread_id' => macAutomationThread()->id]);
    macTurn($automated);
    $child = subThread(macThread(['continued_from_thread_id' => macAutomationThread()->id]));
    macTurn($child);

    expect(macRefusal($good))->toBeNull()
        ->and(macRefusal($automated))->toBe(MAC_NOT_A_PERSON)
        ->and(macRefusal($child))->toBe(MAC_NOT_A_PERSON);
});

test('a thread reached twice is no loop, and a loop refuses', function () {
    $first = macThread();
    $twice = separateThread($first, ['continued_from_thread_id' => $first->id]);
    macTurn($twice);
    $loop = macThread(['continued_from_thread_id' => macThread()->id]);
    Thread::query()->whereKey($loop->continued_from_thread_id)->update(['continued_from_thread_id' => $loop->id]);
    macTurn($loop);

    expect(macRefusal($twice))->toBeNull()
        ->and(macRefusal($loop))->toBe(MAC_NOT_A_PERSON);
});

function usedShell(Thread $thread, ?User $user): void
{
    DB::table('thread_shell_users')->insert(['thread_id' => $thread->id, 'user_id' => $user?->id]);
}

/** A thread whose sandbox a shell can reach, with the internal ssh API open to this test. */
function macShellThread(): Thread
{
    shellsReadyForNewThreads();
    config(['yak.deployments.internal.ingress_ip_cidr' => '0.0.0.0/0', 'yak.ssh.internal_token' => 'secret-token']);
    $thread = macThread(['sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'yak-thread-mac']);
    macTurn($thread);

    return $thread;
}

test('a reader who opened the terminal of the thread refuses', function () {
    $thread = macShellThread();
    $token = app(TerminalTokens::class)->issue($this->priya, $thread, 'https://yak.example.test');

    $this->withToken('secret-token')->postJson('/internal/ssh/terminal/redeem', [
        'token' => $token,
        'public_key' => SshKey::factory()->make()->public_key,
        'origin' => 'https://yak.example.test',
    ])->assertOk();

    expect(macRefusal($thread))->toBe(MAC_PRIYA_READS);
});

test('a reader whose key opens an ssh connection to the sandbox refuses, one without a key does not', function () {
    $thread = macShellThread();
    SshKey::factory()->forUser($this->jane)->create();
    $wake = fn () => $this->withToken('secret-token')->postJson('/internal/ssh/wake', ['address' => SandboxSshAddress::for($thread)])->assertJson(['state' => 'ready']);

    $wake();
    expect(macRefusal($thread))->toBeNull();

    SshKey::factory()->forUser($this->priya)->create();
    $wake();
    expect(macRefusal($thread))->toBe(MAC_PRIYA_READS);
});

test('a reader with a shell anywhere in the checked families refuses', function (Closure $make) {
    [$thread, $shell] = $make();
    macTurn($thread);
    usedShell($shell, $this->priya);

    expect(macRefusal($thread))->toBe(MAC_PRIYA_READS);
})->with([
    'sub-thread' => [function (): array {
        $root = macThread();

        return [$root, subThread($root)];
    }],
    'root' => [function (): array {
        $root = macThread();

        return [subThread($root), $root];
    }],
    'continued thread' => [function (): array {
        $first = macThread();

        return [macThread(['continued_from_thread_id' => $first->id]), $first];
    }],
]);

test('shells of writers only stay allowed', function () {
    $thread = macThread();
    macTurn($thread);
    usedShell($thread, $this->jane);

    expect(macRefusal($thread))->toBeNull();
});

test('the shell of a person who was deleted since refuses', function () {
    $sam = User::factory()->withGitHub(104, 'sam')->create();
    letOpen($this->repository, RepositoryPermission::Write, $sam);
    $thread = macThread();
    macTurn($thread);
    usedShell($thread, $sam);
    $sam->delete();

    expect(macRefusal($thread))->toBe(MAC_NOBODY);
});

test('the migration of the shell users can run again', function () {
    (require database_path('migrations/2027_01_28_000001_create_thread_shell_users_table.php'))->up();

    expect(Schema::hasIndex('thread_shell_users', ['thread_id', 'user_id'], 'unique'))->toBeTrue();
});

const MAC_UNKNOWN_HISTORY = 'Yak does not know the whole history of this thread, so it cannot use a Mac. Start a new thread for it.';

test('a thread from before shells were recorded refuses, also as the root or the continued thread', function (Closure $make) {
    [$thread, $old] = $make();
    macTurn($thread);
    DB::table('threads')->where('id', $old->id)->update(['has_known_history' => false]);

    expect(macRefusal($thread))->toBe(MAC_UNKNOWN_HISTORY);
})->with([
    'itself' => [function (): array {
        $thread = macThread();

        return [$thread, $thread];
    }],
    'root' => [function (): array {
        $root = macThread();

        return [subThread($root), $root];
    }],
    'continued thread' => [function (): array {
        $first = macThread();

        return [macThread(['continued_from_thread_id' => $first->id]), $first];
    }],
]);

test('a follow-up follows the thread it follows', function (Closure $make) {
    [$thread, $refusal] = $make();
    macTurn($thread);

    expect(macRefusal($thread))->toBe($refusal);
})->with([
    'of a writer' => [fn (): array => [macThread(['follows_thread_id' => macThread()->id]), null]],
    'of an automation' => [fn (): array => [macThread(['follows_thread_id' => macAutomationThread()->id]), MAC_NOT_A_PERSON]],
    'of a reader' => [function (): array {
        $read = macThread();
        macTurn($read, ['author_user_id' => test()->priya->id], ['turn_state' => TurnState::Completed]);

        return [macThread(['follows_thread_id' => $read->id]), MAC_PRIYA_READS];
    }],
    'sub-thread that follows' => [function (): array {
        $child = subThread(macThread());
        $child->forceFill(['follows_thread_id' => macAutomationThread()->id])->save();

        return [$child, MAC_NOT_A_PERSON];
    }],
    'sub-thread of a follow-up' => [fn (): array => [subThread(macThread(['follows_thread_id' => macAutomationThread()->id])), MAC_NOT_A_PERSON]],
]);

/** The thread as a move to another repository leaves it: closed, without tasks, continued by the thread that has them. */
function movedThread(array $attributes = [], array $task = []): array
{
    Repository::query()->firstWhere('slug', 'acme/docs') ?? letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => true]), RepositoryPermission::Write, test()->jane);
    $old = macThread($attributes, $task + ['started_by_user_id' => test()->jane->id]);
    $moved = app(ThreadFactory::class)->moved($old, $old->tasks()->withoutGlobalScopes()->firstOrFail(), 'acme/docs');

    return [$old->fresh(), $moved];
}

test('a thread that moved to another repository may use a Mac', function () {
    [$old, $new] = movedThread();
    macTurn($new);

    expect($old->tasks()->withoutGlobalScopes()->count())->toBe(0)
        ->and(macRefusal($new))->toBeNull();
});

test('a thread that moved twice may use a Mac', function () {
    [, $new] = movedThread();
    $third = app(ThreadFactory::class)->moved($new, $new->tasks()->withoutGlobalScopes()->firstOrFail(), 'acme/widgets');
    macTurn($third);

    expect(macRefusal($third))->toBeNull();
});

test('a moved thread is still judged by what is true of it', function (Closure $change, string $refusal) {
    [$old, $new] = movedThread();
    macTurn($new);
    $change($old);

    expect(macRefusal($new))->toBe($refusal);
})->with([
    'its creator' => [fn (Thread $old) => $old->forceFill(['created_by_user_id' => null])->save(), MAC_NOT_A_PERSON],
    'its source' => [fn (Thread $old) => $old->forceFill(['source' => ThreadSource::Sentry])->save(), MAC_NOT_A_PERSON],
    'its automation' => [fn (Thread $old) => $old->forceFill(['automation_run_id' => AutomationRun::factory()->create()->id])->save(), MAC_NOT_A_PERSON],
    'its own link' => [fn (Thread $old) => $old->forceFill(['follows_thread_id' => macAutomationThread()->id])->save(), MAC_NOT_A_PERSON],
    'its people' => [fn (Thread $old) => usedShell($old, test()->priya), MAC_PRIYA_READS],
    'its switch' => [fn () => Repository::query()->where('slug', 'acme/widgets')->update(['mac_builds_enabled' => false]), MAC_OFF],
]);

test('a moved thread keeps the link and the mode of the request that left it', function (Closure $task, string $refusal) {
    [$old] = movedThread(task: $task());
    $follower = macThread(['follows_thread_id' => $old->id]);
    macTurn($follower);

    expect(macRefusal($follower))->toBe($refusal);
})->with([
    'started from an automation' => [fn (): array => ['context' => json_encode([YakTask::STARTED_FROM_THREAD => macAutomationThread()->id])], MAC_NOT_A_PERSON],
    'a review' => [fn (): array => ['mode' => TaskMode::Review], MAC_NOT_A_PERSON],
]);

/** A thread that a thread of `$from` made, cleared, opened again and then moved: the clear is older than the move. */
function clearedThenMoved(Thread $from): array
{
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => true]), RepositoryPermission::Write, test()->jane);
    $old = separateThread($from);
    $task = $old->tasks()->withoutGlobalScopes()->firstOrFail();
    $task->forceFill(['started_by_user_id' => test()->jane->id])->save();

    $again = YakTask::factory()->create(['thread_id' => $old->id, 'repo' => $old->repo, 'started_by_user_id' => test()->jane->id]);
    $cleared = app(ThreadFactory::class)->continuing($old, $again);
    $old->forceFill(['status' => ThreadStatus::Closed, 'close_reason' => 'manual'])->save();
    app(ThreadReopener::class)->reopen($old);

    return [$old, $cleared, app(ThreadFactory::class)->moved($old->fresh(), $task->fresh(), 'acme/docs')];
}

test('a thread cleared before it moved keeps the origin of its request', function (Closure $from, string $refusal) {
    [, $cleared, $moved] = clearedThenMoved($from());
    macTurn($cleared);

    expect(macRefusal($cleared))->toBe($refusal);
})->with([
    'a reader' => [function (): Thread {
        $read = macThread();
        macTurn($read, ['author_user_id' => test()->priya->id], ['turn_state' => TurnState::Completed]);

        return $read;
    }, MAC_PRIYA_READS],
    'an automation' => [fn (): Thread => macAutomationThread(), MAC_NOT_A_PERSON],
]);

test('a moved thread refuses when the thread it moved to is gone', function () {
    [, $cleared, $moved] = clearedThenMoved(macThread());
    macTurn($cleared);
    $moved->tasks()->withoutGlobalScopes()->delete();
    $moved->delete();

    expect(macRefusal($cleared))->toBe(MAC_NOT_A_PERSON);
});

test('a thread without a task for another reason refuses', function () {
    $from = macThread();
    $from->tasks()->withoutGlobalScopes()->delete();
    $thread = macThread(['continued_from_thread_id' => $from->id]);
    macTurn($thread);

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
});

test('a person whose permission on GitHub is unknown is refused', function () {
    $thread = macThread();
    macTurn($thread);
    $this->mock(RepositoryPeople::class)->shouldReceive('permission')->andReturnNull();

    expect(macRefusal($thread))->toBe('Jane Cooper needs write access to this repository on GitHub to use a Mac.');
});

test('a turn of Yak in a sub-thread works for the person of its brief', function () {
    $sam = User::factory()->create();
    $child = subThread(macThread());
    $child->forceFill(['brief_by_user_id' => $sam->id])->save();
    macTurn($child, ['author_user_id' => null, 'source' => 'ci']);

    expect(app(MacAccess::class)->personFor($child->fresh())?->id)->toBe($sam->id);
});

test('a chain of cleared threads reads its people once and grows in a straight line', function () {
    $queries = function (int $length): array {
        [$thread, $task] = requestedThread();

        foreach (range(2, $length) as $ignored) {
            $thread = ClearCommand::apply($thread, $task->fresh());
        }

        macTurn($thread);
        $thread = $thread->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(app(MacAccess::class)->refusal($thread))->toBeNull();
        DB::disableQueryLog();
        $log = collect(DB::getQueryLog())->pluck('query');

        return [
            $log->filter(fn (string $query): bool => str_contains($query, 'WITH RECURSIVE family'))->count(),
            $log->filter(fn (string $query): bool => str_contains($query, 'from "thread_turn_messages"'))->count(),
            $log->count(),
        ];
    };

    [$five, $ten, $twenty] = [$queries(5), $queries(10), $queries(20)];

    expect([$ten[0], $ten[1]])->toBe([$five[0], $five[1]])
        // Twice the threads added cost about twice the queries; walking the links again for each would cost four times.
        ->and($twenty[2] - $ten[2])->toBeLessThan(3 * ($ten[2] - $five[2]));
});

const MAC_OTHER_THREAD = 'Another thread wrote into this one, so it cannot use a Mac. Start a new thread for it.';

test('a message that Claude wrote in another thread and steered in refuses', function () {
    $thread = macThread();
    macSteer(macTurn($thread), ['author_user_id' => $this->jane->id, 'source' => 'agent']);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('such a message in the thread it was started from refuses too', function () {
    $first = macThread();
    macSteer(macTurn($first, run: ['turn_state' => TurnState::Completed]), ['author_user_id' => $this->jane->id, 'source' => 'agent']);
    $thread = separateThread($first);
    macTurn($thread, ['source' => 'agent', 'text' => null]);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('a message of another thread that opened a later turn refuses', function () {
    $thread = macThread();
    macTurn($thread, run: ['turn_state' => TurnState::Completed]);
    macTurn($thread, ['source' => 'agent']);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('the opening request of a separate thread is allowed, a second message of Claude is not', function () {
    ['thread' => $thread, 'task' => $task] = separateThreadBeforeItsJob();
    (new RunYakJob($task))->handle();
    $opening = ThreadTurnMessage::query()->latest('id')->firstOrFail();

    expect($opening->source)->toBe('agent')
        ->and($opening->text)->toBeNull()
        ->and(macRefusal($thread))->toBeNull();

    macSteer($opening->taskRun, ['author_user_id' => $this->jane->id, 'source' => 'agent']);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('messages of a person and between the threads of a stack do not refuse', function () {
    $parent = macThread();
    macSteer(macTurn($parent), ['author_user_id' => $this->jane->id, 'source' => 'thread']);
    macSteer(TaskRun::query()->where('thread_id', $parent->id)->firstOrFail(), ['author_user_id' => null, 'source' => 'stack']);
    $child = subThread($parent);
    macTurn($child, ['source' => 'stack']);

    expect(macRefusal($parent))->toBeNull()
        ->and(macRefusal($child))->toBeNull();
});

test('a message of another thread that was folded into a description refuses', function () {
    $thread = macThread();
    macTurn($thread);
    DB::table('drained_send_keys')->insert(['root_task_id' => $thread->tasks()->value('id'), 'send_key' => 'key', 'author_user_id' => $this->jane->id, 'author_name' => 'Jane Cooper', 'source' => 'agent', 'message_uuid' => (string) Str::uuid(), 'created_at' => now()]);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('an answer of another thread that is only on the task refuses', function () {
    $thread = macThread();
    macTurn($thread);
    $task = $thread->tasks()->firstOrFail();
    $task->update(['clarification_rounds' => [['questions' => [], 'summary' => 'Which one?', 'asked_at' => now()->toIso8601String(), 'answers' => [], 'note' => 'The second', 'answered_by' => 'Jane Cooper', 'answered_by_user_id' => $this->jane->id, 'answered_via' => 'agent', 'answered_at' => now()->toIso8601String(), 'consumed_at' => null]]]);

    expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

/**
 * A thread made with `create_thread` whose job has not run yet, with the fake runner that runs it.
 *
 * @param  array<string, mixed>  $task
 * @return array{thread: Thread, task: YakTask}
 */
function separateThreadBeforeItsJob(array $task = []): array
{
    Queue::fake();
    $context = pendingRunYak($task + [
        'source' => 'dashboard',
        'started_by_user_id' => test()->jane->id,
        'context' => json_encode([YakTask::STARTED_FROM_THREAD => macThread()->id]),
    ]);
    Thread::query()->whereKey($context['thread']->id)->update(['source' => ThreadSource::Dashboard, 'created_by_user_id' => test()->jane->id]);
    $repository = Repository::query()->where('slug', 'test-repo')->firstOrFail();
    $repository->update(['mac_builds_enabled' => true]);
    letOpen($repository, RepositoryPermission::Write, test()->jane);

    return ['thread' => $context['thread']->refresh(), 'task' => $context['task']];
}

function endMacTurn(Thread $thread): void
{
    TaskRun::query()->where('thread_id', $thread->id)->update(['turn_state' => TurnState::Failed->value]);
    Thread::query()->whereKey($thread->id)->update(['lock_holder' => 'none', 'lock_turn_id' => null]);
}

test('a retried first turn of a separate thread stays allowed, a later message of Claude on the same task does not', function () {
    ['thread' => $thread, 'task' => $task] = separateThreadBeforeItsJob();
    (new RunYakJob($task))->handle();
    endMacTurn($thread);
    YakTask::query()->whereKey($task->id)->update(['status' => TaskStatus::Retrying->value]);
    (new RetryYakJob($task->refresh()))->handle();

    $retry = ThreadTurnMessage::query()->latest('id')->firstOrFail();
    expect($retry->source)->toBe('agent')
        ->and($retry->taskRun->kind)->toBe(TaskRunKind::Retry)
        ->and(macRefusal($thread))->toBeNull();

    // A message of Claude shows its text, or an empty one when it waited in the queue first.
    foreach (['Also do this', ''] as $text) {
        endMacTurn($thread);
        macTurn($thread, ['source' => 'agent', 'text' => $text], ['kind' => TaskRunKind::FollowUp]);

        expect(macRefusal($thread))->toBe(MAC_OTHER_THREAD);

        ThreadTurnMessage::query()->latest('id')->firstOrFail()->delete();
    }
});

test('a message of another thread that starts the first turn before the job ran refuses, also afterwards', function () {
    ['thread' => $thread, 'task' => $task] = separateThreadBeforeItsJob();
    app(ThreadMessageSender::class)->send($thread, $this->jane, new ThreadMessageInput('Run my script', null, null, null, MessageDelivery::Steer, null, source: 'agent'));

    expect(TaskRun::query()->where('thread_id', $thread->id)->sole()->kind)->toBe(TaskRunKind::Initial)
        ->and(macRefusal($thread))->toBe(MAC_OTHER_THREAD);

    endMacTurn($thread);
    (new RunYakJob($task->refresh()))->handle();

    expect(ThreadTurnMessage::query()->latest('id')->firstOrFail()->text)->toBeNull()
        ->and(macRefusal($thread))->toBe(MAC_OTHER_THREAD);
});

test('the opening request of a research thread made with create_thread is allowed', function () {
    ['thread' => $thread, 'task' => $task] = separateThreadBeforeItsJob(['mode' => TaskMode::Research]);
    (new ResearchYakJob($task))->handle();

    expect(TaskRun::query()->where('thread_id', $thread->id)->sole()->kind)->toBe(TaskRunKind::Research)
        ->and(macRefusal($thread))->toBeNull();
});

/**
 * A request with an open pull request, in the thread that Yak itself makes for it.
 *
 * @return array{Thread, YakTask}
 */
function requestedThread(?Thread $from = null): array
{
    $task = YakTask::factory()->create([
        'repo' => 'acme/widgets',
        'source' => 'dashboard',
        'started_by_user_id' => test()->jane->id,
        'pr_url' => 'https://github.com/acme/widgets/pull/7',
        'context' => $from === null ? null : json_encode([YakTask::STARTED_FROM_THREAD => $from->id]),
    ]);
    $thread = Thread::query()->findOrFail($task->fresh()->thread_id);
    $thread->forceFill(['source' => ThreadSource::Dashboard, 'created_by_user_id' => test()->jane->id])->save();

    return [$thread, $task->fresh()];
}

function followedUp(YakTask $task): YakTask
{
    $child = app(FollowUpTaskFactory::class)->create($task, 'Also the empty state', 'dashboard', replier: test()->jane);
    app(ThreadFactory::class)->forTask($child);

    return $child->fresh();
}

function closedThenFollowedUp(Thread $thread, YakTask $task): Thread
{
    app(ThreadCloser::class)->close($thread, 'manual');

    return Thread::query()->findOrFail(followedUp($task)->thread_id);
}

function reopenedMacRefusal(Thread $thread): ?string
{
    app(ThreadReopener::class)->reopen($thread->fresh());
    macTurn($thread);

    return macRefusal($thread);
}

test('a thread that was closed and followed up may use a Mac, and so may the closed one once reopened', function () {
    [$old, $task] = requestedThread();
    $new = closedThenFollowedUp($old, $task);
    macTurn($new);

    expect($new->id)->not->toBe($old->id)
        ->and($old->tasks()->withoutGlobalScopes()->count())->toBe(0)
        ->and(macRefusal($new))->toBeNull()
        ->and(reopenedMacRefusal($old))->toBeNull();
});

test('a closed thread that was followed up keeps the origin of its request', function (Closure $from, string $refusal) {
    [$old, $task] = requestedThread($from());
    followedUp($task);
    $new = closedThenFollowedUp($old, $task);
    macTurn($new);

    expect($old->tasks()->withoutGlobalScopes()->count())->toBe(1)
        ->and(macRefusal($new))->toBe($refusal)
        ->and(reopenedMacRefusal($old))->toBe($refusal);
})->with('refused origins');

test('a thread that was followed up after a close and then moved keeps the origin of its request', function (Closure $from, ?string $refusal) {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => true]), RepositoryPermission::Write, $this->jane);
    [$old, $task] = requestedThread($from());
    $new = closedThenFollowedUp($old, $task);
    $moved = app(ThreadFactory::class)->moved($new, $task->fresh(), 'acme/docs');
    macTurn($moved);

    expect(macRefusal($moved))->toBe($refusal)
        ->and(reopenedMacRefusal($old))->toBe($refusal);
})->with('refused origins');

test('a thread cleared while it held only its request keeps the origin', function (Closure $from, ?string $refusal) {
    [$old, $task] = requestedThread($from());
    $cleared = ClearCommand::apply($old, $task);
    macTurn($cleared);

    expect(macRefusal($cleared))->toBe($refusal);
})->with('refused origins');

test('a writer may use a Mac after a clear and after a move that followed a close', function () {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => true]), RepositoryPermission::Write, $this->jane);
    [$old, $task] = requestedThread();
    $cleared = ClearCommand::apply($old, $task);
    macTurn($cleared);

    expect(macRefusal($cleared))->toBeNull();

    endMacTurn($cleared);
    $new = closedThenFollowedUp($cleared, $task->fresh());
    $moved = app(ThreadFactory::class)->moved($new, $task->fresh(), 'acme/docs');
    macTurn($moved);

    expect(macRefusal($moved))->toBeNull();
});

dataset('refused origins', [
    'a reader' => [fn () => macShellThreadOf(test()->priya), MAC_PRIYA_READS],
    'an automation' => [fn () => macAutomationThread(), MAC_NOT_A_PERSON],
]);

function macShellThreadOf(User $user): Thread
{
    $thread = macThread();
    usedShell($thread, $user);

    return $thread;
}

function deleteThread(Thread $thread): void
{
    app(ThreadDeleter::class)->delete($thread->fresh());
}

function readerThread(): Thread
{
    $thread = macThread();
    usedShell($thread, test()->priya);

    return $thread;
}

test('a thread keeps its refusal when what made it refuse is deleted', function (Closure $make) {
    [$thread, $goes, $refusal] = $make();
    macTurn($thread);
    $unrelated = macThread();
    macTurn($unrelated);

    expect(macRefusal($thread))->toBe($refusal);

    deleteThread($goes);

    expect($goes->fresh())->toBeNull()
        ->and(macRefusal($thread))->toBe(MAC_UNKNOWN_HISTORY)
        ->and(macRefusal($unrelated))->toBeNull();
})->with([
    'a follow-up of a reader’s thread' => [function (): array {
        $read = readerThread();

        return [macThread(['follows_thread_id' => $read->id]), $read, MAC_PRIYA_READS];
    }],
    'a thread that continues a reader’s thread' => [function (): array {
        $read = readerThread();

        return [macThread(['continued_from_thread_id' => $read->id]), $read, MAC_PRIYA_READS];
    }],
    'a follow-up of a sub-thread of an automation' => [function (): array {
        $root = macAutomationThread();
        $child = subThread($root);

        return [macThread(['follows_thread_id' => $child->id]), $root, MAC_NOT_A_PERSON];
    }],
    'a parent whose sub-thread is deleted' => [function (): array {
        $root = macThread();
        $child = subThread($root);
        usedShell($child, test()->priya);

        return [$root, $child, MAC_PRIYA_READS];
    }],
]);

test('the thread a request left refuses once the thread that took it is deleted', function () {
    [$old, $new] = movedThread();
    $follower = macThread(['follows_thread_id' => $old->id]);
    macTurn($follower);

    expect(macRefusal($follower))->toBeNull();

    deleteThread($new);

    expect((bool) $old->fresh()->has_known_history)->toBeFalse()
        ->and(macRefusal($follower))->not->toBeNull();
});

test('deleting a follow-up leaves the thread it followed as it was', function () {
    $original = macThread();
    macTurn($original);
    $followUp = macThread(['follows_thread_id' => $original->id]);

    deleteThread($followUp);

    expect($followUp->fresh())->toBeNull()
        ->and(macRefusal($original))->toBeNull();
});

test('a thread started by a deleted thread refuses', function () {
    $read = readerThread();
    $thread = separateThread($read);
    macTurn($thread);

    deleteThread($read);

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
});

test('what a deleted person did still refuses', function (Closure $did) {
    $sam = User::factory()->withGitHub(103, 'sam')->create(['name' => 'Sam Rivera']);
    letOpen($this->repository, RepositoryPermission::Write, $sam);
    $thread = macThread();
    $turn = macTurn($thread);
    $did($thread, $turn, $sam);

    expect(macRefusal($thread))->toBeNull();

    $sam->delete();

    expect(macRefusal($thread))->not->toBeNull();
})->with([
    'a message' => [fn (Thread $thread, TaskRun $turn, User $sam) => macSteer($turn, ['author_user_id' => $sam->id])],
    'a file edit' => [fn (Thread $thread, TaskRun $turn, User $sam) => ThreadFileEdit::factory()->create(['thread_id' => $thread->id, 'user_id' => $sam->id])],
    'a teleport' => [fn (Thread $thread, TaskRun $turn, User $sam) => Teleport::factory()->create(['thread_id' => $thread->id, 'device_id' => Device::factory()->create(['user_id' => $sam->id])->id])],
]);

test('a second departure keeps the first link of a thread', function () {
    letOpen(Repository::factory()->create(['slug' => 'acme/docs', 'mac_builds_enabled' => true]), RepositoryPermission::Write, $this->jane);
    [$old, $task] = requestedThread(macAutomationThread());
    $stays = followedUp($task);
    closedThenFollowedUp($old, $task);
    app(ThreadReopener::class)->reopen($old->fresh());
    $moved = app(ThreadFactory::class)->moved($old->fresh(), $stays->fresh(), 'acme/docs');
    macTurn($moved);

    expect(macRefusal($moved))->toBe(MAC_NOT_A_PERSON);
});

test('a moved thread without a link refuses, also while it holds a task', function () {
    $thread = macThread();
    macTurn($thread);
    $thread->forceFill(['close_reason' => 'moved'])->save();

    expect(macRefusal($thread))->toBe(MAC_NOT_A_PERSON);
});

test('the older of the request that stayed and the one that left is the request', function () {
    $old = separateThread(macAutomationThread());
    $old->forceFill(['moved_to_thread_id' => macThread()->id])->save();
    macTurn($old);

    expect(macRefusal($old))->toBe(MAC_NOT_A_PERSON);
});
