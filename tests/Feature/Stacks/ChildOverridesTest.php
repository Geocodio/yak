<?php

use App\Enums\RepositoryPermission;
use App\Enums\StackThreadMessageKind;
use App\Enums\ThreadKind;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\DeliverStackNoteJob;
use App\Models\Repository;
use App\Models\StackMessage;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Services\Stacks\StackActions;
use App\Services\Stacks\StackMessenger;
use App\Services\Stacks\StackThreadCloser;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\ThreadCloser;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\ThreadTurns;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\BusyRow;

require_once __DIR__ . '/../../Support/MessagesStackHelpers.php';

/** A sub-thread whose last word is a delivered failure. */
function stackNewsFailedChild(?Thread $root = null, array $attributes = []): Thread
{
    $child = Thread::factory()->child($root ?? Thread::factory()->ownedByDevice()->create())->create(['name' => 'scout', ...$attributes]);
    stackNewsReport($child, 'It failed.', StackThreadMessageKind::Failure, ['delivered_at' => now()]);

    return $child;
}

function stackNewsNotes(): int
{
    return StackThreadMessage::query()->whereNotNull('from_user_id')->count();
}

function stackNewsNothingChanged(Thread $child): void
{
    expect(stackNewsNotes())->toBe(0)
        ->and($child->fresh())->taken_over_at->toBeNull()->split_requested_at->toBeNull()->status->toBe(ThreadStatus::Open);
}

it('lets a person take over a sub-thread, which stops what it would still tell its parent', function (): void {
    $child = stackNewsFailedChild();
    stackNewsReport($child, 'Late result');

    $this->actingAs(User::factory()->create())->post(route('threads.stack.take-over', $child))->assertRedirect();

    expect($child->fresh()->taken_over_at)->not->toBeNull()
        ->and(StackThreadMessage::query()->whereNull('delivered_at')->count())->toBe(0)
        ->and(StackMessage::query()->count())->toBe(0);
});

it('splits once and tells the parent in a note of the person', function (): void {
    $child = stackNewsFailedChild();
    $person = User::factory()->create(['name' => 'Test person']);

    $this->actingAs($person)->post(route('threads.stack.split', $child))->assertRedirect();
    $this->actingAs($person)->post(route('threads.stack.split', $child))->assertRedirect();

    $note = StackThreadMessage::query()->whereNotNull('from_user_id')->sole();
    expect($note)->from_user_id->toBe($person->id)->to_thread_id->toBe($child->parent_thread_id)->delivered_at->not->toBeNull()
        ->and(StackMessage::query()->sole()->text)->toStartWith('[Note from Test person, the person driving this stack.]')->toContain('split the work of sub-thread "scout"')
        ->and($child->fresh()->split_requested_at)->not->toBeNull();
});

it('drops a sub-thread once, closes it and tells the parent', function (): void {
    $child = stackNewsFailedChild();
    $person = User::factory()->create();

    $this->actingAs($person)->post(route('threads.stack.drop', $child))->assertRedirect();
    app(StackActions::class)->drop($child, $person);

    expect($child->fresh())->status->toBe(ThreadStatus::Closed)->close_reason->toBe('dropped')
        ->and(stackNewsNotes())->toBe(1)
        ->and(StackMessage::query()->sole()->text)->toContain('dropped sub-thread "scout"');
});

it('hides the override actions of a private stack from a stranger and allows a person it is shared with', function (): void {
    Queue::fake();
    $root = Thread::factory()->private()->create();
    $child = stackNewsFailedChild($root);
    $this->actingAs(User::factory()->create());

    foreach (['take-over', 'split', 'drop'] as $action) {
        $this->post(route("threads.stack.{$action}", $child))->assertNotFound();
    }
    stackNewsNothingChanged($child);

    $viewer = User::factory()->create();
    ThreadShare::query()->create(['thread_id' => $root->id, 'user_id' => $viewer->id]);
    $this->actingAs($viewer)->post(route('threads.stack.drop', $child))->assertRedirect();

    expect($child->fresh()->status)->toBe(ThreadStatus::Closed);
});

it('hides the override actions from a person who cannot open the repository', function (): void {
    Queue::fake();
    askGitHubWhoOpensRepositories();
    $person = User::factory()->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, User::factory()->create());
    $child = stackNewsFailedChild();
    $this->actingAs($person);

    foreach (['take-over', 'split', 'drop'] as $action) {
        $this->post(route("threads.stack.{$action}", $child))->assertNotFound();
    }
    stackNewsNothingChanged($child);
});

it('has no override actions for a thread that is not a sub-thread', function (): void {
    $root = Thread::factory()->create();

    $this->actingAs(User::factory()->create())->post(route('threads.stack.drop', $root))->assertNotFound();

    expect($root->fresh()->status)->toBe(ThreadStatus::Open);
});

it('never wakes or starts the parent inside the request', function (string $action): void {
    Queue::fake();
    $sandbox = $this->mock(ThreadSandbox::class);
    $sandbox->shouldNotReceive('ensureAwake');
    $sandbox->shouldReceive('destroy');
    $turns = $this->mock(ThreadTurns::class);
    $turns->shouldReceive('endForRemoval')->times($action === 'drop' ? 1 : 0);
    $turns->shouldNotReceive('start');
    $child = stackNewsFailedChild(Thread::factory()->create());

    app(StackActions::class)->{$action}($child, User::factory()->create());

    $note = StackThreadMessage::query()->whereNotNull('from_user_id')->sole();
    expect($note->delivered_at)->toBeNull();
    Queue::assertPushed(DeliverStackNoteJob::class, 1);
    Queue::assertPushed(DeliverStackNoteJob::class, fn (DeliverStackNoteJob $job): bool => $job->messageId === $note->id && $job->afterCommit === true);
})->with(['split', 'drop']);

it('delivers a note once, also when its job runs twice, and never a message of an agent', function (): void {
    Queue::fake();
    $child = stackNewsFailedChild();
    app(StackActions::class)->split($child, User::factory()->create());
    $note = StackThreadMessage::query()->whereNotNull('from_user_id')->sole();
    $agentMessage = stackNewsReport($child, 'Hi', StackThreadMessageKind::Message);
    $messenger = Mockery::spy(StackMessenger::class);

    (new DeliverStackNoteJob($note->id))->handle($messenger);
    (new DeliverStackNoteJob($note->id))->handle($messenger);
    (new DeliverStackNoteJob($agentMessage->id))->handle($messenger);

    $messenger->shouldHaveReceived('deliver')->once();
    expect($note->fresh()->delivered_at)->not->toBeNull();
});

it('queues a note again on the next press when every try to deliver it failed', function (): void {
    Queue::fake();
    $child = stackNewsFailedChild();
    $person = User::factory()->create();
    app(StackActions::class)->split($child, $person);
    $note = StackThreadMessage::query()->whereNotNull('from_user_id')->sole();
    $broken = Mockery::mock(StackMessenger::class);
    $broken->shouldReceive('deliver')->andThrow(new RuntimeException('sandbox down'));
    $job = new DeliverStackNoteJob($note->id);

    expect(fn () => $job->handle($broken))->toThrow(RuntimeException::class)
        ->and($note->fresh()->delivered_at)->toBeNull();
    Log::spy();
    $job->failed(new RuntimeException('sandbox down'));
    Log::shouldHaveReceived('error')->once()->with('A stack note could not be delivered', ['message' => $note->id, 'error' => RuntimeException::class]);

    app(StackActions::class)->split($child, $person);
    Queue::assertPushed(DeliverStackNoteJob::class, 2);
    expect(stackNewsNotes())->toBe(1);

    (new DeliverStackNoteJob($note->id))->handle(app(StackMessenger::class));
    app(StackActions::class)->split($child, $person);
    Queue::assertPushed(DeliverStackNoteJob::class, 2);
});

it('never pauses the notes of a person', function (): void {
    Queue::fake();
    $root = Thread::factory()->ownedByDevice()->create();
    $person = User::factory()->create();

    foreach (range(1, 7) as $number) {
        app(StackActions::class)->split(stackNewsFailedChild($root, ['name' => "scout-{$number}"]), $person);
    }

    expect(stackNewsNotes())->toBe(7)
        ->and(Thread::query()->whereNotNull('messages_paused_at')->exists())->toBeFalse();
});

it('refuses to take over, split or drop a sub-thread that works', function (string $action): void {
    $child = stackNewsChild(Thread::factory()->ownedByDevice()->create());

    expect(fn () => app(StackActions::class)->{$action}($child, User::factory()->create()))->toThrow(function (ThreadActionRefused $refusal): void {
        expect($refusal->errorCode)->toBe('child_not_failed')
            ->and($refusal->getMessage())->toBe('Only a sub-thread that failed can be taken over, split or dropped.')
            ->and($refusal->details)->toHaveKey('state');
    });
    stackNewsNothingChanged($child);
})->with(['takeOver', 'split', 'drop']);

it('tells a late person who drives a sub-thread that was taken over', function (string $action): void {
    $child = stackNewsFailedChild();
    $driver = User::factory()->create(['name' => 'Priya Example']);
    app(StackActions::class)->takeOver($child, $driver);
    $press = fn (User $person) => fn () => app(StackActions::class)->{$action}($child, $person);

    expect($press(User::factory()->create()))->toThrow(function (ThreadActionRefused $refusal): void {
        expect($refusal->errorCode)->toBe('child_not_failed')
            ->and($refusal->details)->toBe(['state' => 'failed', 'takenOver' => true])
            ->and($refusal->getMessage())->toBe('Priya drives this now, so the main thread no longer waits for it.');
    })->and($press($driver))->toThrow(ThreadActionRefused::class, 'You drive this now, so the main thread no longer waits for it.')
        ->and(stackNewsNotes())->toBe(0);
})->with(['split', 'drop']);

it('refuses a closed sub-thread and a split under a closed main thread', function (): void {
    $person = User::factory()->create();
    $closed = stackNewsFailedChild(attributes: ['status' => ThreadStatus::Closed, 'close_reason' => 'manual']);

    foreach (['takeOver', 'split'] as $action) {
        expect(fn () => app(StackActions::class)->{$action}($closed, $person))
            ->toThrow(fn (ThreadActionRefused $refusal) => expect($refusal->errorCode)->toBe('thread_closed')->and($refusal->getMessage())->toBe('This sub-thread is closed.'));
    }

    $child = stackNewsFailedChild(Thread::factory()->ownedByDevice()->closed()->create());

    expect(fn () => app(StackActions::class)->split($child, $person))->toThrow(ThreadActionRefused::class, 'The main thread is closed, so it cannot split this work.');
});

it('answers busy and changes nothing when another change holds the main thread', function (string $action): void {
    Queue::fake();
    $root = Thread::factory()->ownedByDevice()->create();
    $child = stackNewsFailedChild($root);
    BusyRow::on(Thread::class, $root);

    expect(fn () => app(StackActions::class)->{$action}($child, User::factory()->create()))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(503));
    stackNewsNothingChanged($child);
    Queue::assertNothingPushed();
})->with(['takeOver', 'split', 'drop']);

it('deletes the branches of the sub-threads when the main thread closes', function (): void {
    fakeGithubConfigPullRequestApi(overrides: ['api.github.com/repos/*/git/refs/heads/*' => Http::response([], 204), 'api.github.com/repos/*/pulls*' => Http::response([])]);
    config(['yak.channels.github.installation_id' => 77]);
    $root = Thread::factory()->ownedByDevice()->create(['repo' => 'acme/api']);
    foreach (['yak/p/api', 'yak/p/ui', null] as $branch) {
        Thread::factory()->child($root)->create(['branch' => $branch]);
    }

    app(ThreadCloser::class)->close($root, 'pr_merged');

    $deleted = Http::recorded(fn ($request) => $request->method() === 'DELETE')->map(fn (array $pair): string => Str::after(urldecode($pair[0]->url()), 'refs/heads/'))->sort()->values()->all();
    expect($deleted)->toBe(['yak/p/api', 'yak/p/ui']);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/app/installations/77/access_tokens'));
});

/** @return array{0: Thread, 1: Thread, 2: Thread} a main thread, a research sub-thread in its sandbox and a sub-thread with its own */
function stackNewsSharedStack(): array
{
    $parent = Thread::factory()->create(['sandbox_container' => 'yak-thread-parent', 'sandbox_host' => 'local', 'sandbox_state' => ThreadSandboxState::Running]);
    $research = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent', 'sandbox_state' => ThreadSandboxState::Running, 'claude_config_dir' => '/home/yak/.claude-9']);
    $runner = Thread::factory()->child($parent)->create(['sandbox_container' => 'yak-thread-builder', 'sandbox_state' => ThreadSandboxState::Running]);

    return [$parent, $research, $runner];
}

it('closes the research sub-thread first, then the others, then the main thread', function (): void {
    [$parent, $research, $runner] = stackNewsSharedStack();

    app(ThreadCloser::class)->close($parent, 'pr_merged');

    $calls = collect(app(SandboxManager::class)->calls);
    $worktreeRemoved = $calls->search(fn (array $call): bool => $call['operation'] === 'exec' && str_contains((string) ($call['arguments']['command'][2] ?? ''), 'git worktree remove'));
    $runnerDestroyed = $calls->search(fn (array $call): bool => $call['operation'] === 'destroy' && $call['threadId'] === $runner->id);
    $parentDestroyed = $calls->search(fn (array $call): bool => $call['operation'] === 'destroy' && $call['threadId'] === $parent->id);

    expect($research->fresh())->status->toBe(ThreadStatus::Closed)->sandbox_container->toBeNull()
        ->and($runner->fresh())->status->toBe(ThreadStatus::Closed)->close_reason->toBe('parent_closed')
        ->and($parent->fresh()->status)->toBe(ThreadStatus::Closed)
        ->and($worktreeRemoved)->not->toBeFalse()->toBeLessThan($runnerDestroyed)
        ->and($runnerDestroyed)->toBeLessThan($parentDestroyed);
});

it('leaves the sandbox of the main thread alone when only a research sub-thread closes', function (): void {
    [$parent, $research] = stackNewsSharedStack();

    app(ThreadCloser::class)->close($research, 'finished');

    $operations = collect(app(SandboxManager::class)->calls)->where('threadId', $parent->id)->pluck('operation');
    expect($operations->intersect(['destroy', 'stop', 'pause'])->all())->toBe([])
        ->and($parent->fresh()->status)->toBe(ThreadStatus::Open);
});

it('closes each sub-thread once and keeps why it closed', function (): void {
    [$parent, , $runner] = stackNewsSharedStack();
    app(ThreadCloser::class)->close($runner, 'dropped');

    expect(app(StackThreadCloser::class)->closeChildren($parent))->toBe(1)
        ->and(app(StackThreadCloser::class)->closeChildren($parent))->toBe(0);

    app(ThreadCloser::class)->close($parent, 'pr_merged');

    expect($runner->fresh()->close_reason)->toBe('dropped');
});
