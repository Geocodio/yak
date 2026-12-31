<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryRole;
use App\Enums\StackThreadMessageKind;
use App\Enums\TurnState;
use App\Events\TurnCompleted;
use App\Events\TurnFailed;
use App\Jobs\StartChildThreadJob;
use App\Models\PendingSteeringMessage;
use App\Models\StackThreadMessage;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\ClaudeAccounts\ClaudeModelCatalog;
use App\Services\Stacks\StackResultBatcher;
use App\Services\Stacks\StackToolRouter;
use App\Services\Stacks\StopStack;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ThreadTurnsHelpers.php';

/** A main thread in acme/widgets that can get sub-threads. */
function stackViewRoot(array $attributes = []): Thread
{
    $root = Thread::factory()->create(['title' => 'Root work', 'repo' => 'acme/widgets', 'branch' => 'yak/root', ...$attributes]);
    ThreadRepository::factory()->create(['thread_id' => $root->id, 'repo' => 'acme/widgets', 'role' => RepositoryRole::Primary]);

    return $root;
}

it('returns the stack for a root and for a sub-thread', function () {
    $root = stackViewRoot();
    $child = Thread::factory()->child($root)->create(['name' => 'builder']);
    StackThreadMessage::factory()->create(['root_thread_id' => $root->id, 'from_thread_id' => $child->id, 'to_thread_id' => $root->id, 'kind' => StackThreadMessageKind::Result, 'text' => str_repeat('x', 600)]);
    $this->actingAs(User::factory()->create());

    $fromRoot = $this->getJson(route('threads.stack.show', $root))->assertOk()
        ->assertJsonPath('rootId', $root->public_id)
        ->assertJsonPath('isRoot', true)
        ->assertJsonPath('parent', null)
        ->assertJsonPath('children.0.id', $child->public_id)
        ->assertJsonPath('children.0.name', 'builder')
        ->assertJsonPath('children.0.state', 'starting')
        ->assertJsonPath('limit.current', (int) config('yak.threads.child_awake_limit'))
        ->assertJsonPath('canDrive', true)
        ->assertJsonPath('canStop', true)
        ->assertJsonPath('messages.0.fromName', 'builder');
    expect(mb_strlen($fromRoot->json('messages.0.text')))->toBe(500)
        ->and($fromRoot->json('usage.note'))->toContain('Subscription');

    $this->getJson(route('threads.stack.show', $child))->assertOk()
        ->assertJsonPath('rootId', $root->public_id)
        ->assertJsonPath('isRoot', false)
        ->assertJsonPath('parent.id', $root->public_id)
        ->assertJsonPath('parent.title', 'Root work');
});

it('adds a sub-thread from the thread page, in the name of the person who asked', function (string $name, string $slug, string $kind, string $model) {
    Queue::fake();
    Cache::forever(ClaudeModelCatalog::CACHE_KEY, [
        ['id' => 'claude-opus-5-5', 'family' => 'opus', 'label' => 'Opus 5.5', 'createdAt' => '2026-05-01T00:00:00Z'],
        ['id' => 'claude-opus-5', 'family' => 'opus', 'label' => 'Opus 5', 'createdAt' => '2026-02-01T00:00:00Z'],
    ]);
    $root = stackViewRoot(['owner_user_id' => User::factory()->create()->id]);
    $person = User::factory()->create();

    $id = $this->actingAs($person)->postJson(route('threads.stack.children.store', $root), ['name' => $name, 'brief' => 'Find the docs.', 'kind' => $kind, 'model' => $model])
        ->assertCreated()->json('id');

    $child = Thread::query()->where('public_id', $id)->firstOrFail();
    expect($child->parent_thread_id)->toBe($root->id)
        ->and($child->name)->toBe($slug)
        ->and($child->kind->value)->toBe($kind)
        ->and($child->model)->toBe($model)
        ->and($child->created_by_user_id)->toBe($person->id)
        ->and($child->tasks()->sole()->started_by_user_id)->toBe($person->id);
    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job) => $job->childThreadId === $child->id);
})->with([
    'a family name' => ['Docs Scout', 'docs-scout', 'research', 'haiku'],
    'the alias of a family with versions' => ['Alias', 'alias', 'general', 'opus'],
    'one model version' => ['Pinned', 'pinned', 'mockup', 'claude-opus-5'],
]);

it('refuses a sub-thread of a sub-thread, of a device thread, of a wrong kind or with an unknown model', function () {
    Queue::fake();
    $root = stackViewRoot();
    $child = Thread::factory()->child($root)->create();
    $payload = ['name' => 'a', 'brief' => 'b', 'kind' => 'general', 'model' => 'sonnet'];
    $this->actingAs(User::factory()->create());

    $this->postJson(route('threads.stack.children.store', $child), $payload)->assertUnprocessable();
    $this->postJson(route('threads.stack.children.store', Thread::factory()->ownedByDevice()->create()), $payload)->assertUnprocessable();
    $this->postJson(route('threads.stack.children.store', $root), [...$payload, 'kind' => 'root'])->assertUnprocessable()->assertJsonValidationErrors('kind');
    $this->postJson(route('threads.stack.children.store', $root), [...$payload, 'model' => 'gpt-9'])->assertUnprocessable()->assertJsonValidationErrors('model');

    expect(Thread::query()->whereNotNull('parent_thread_id')->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('serves the diff of a sub-thread only inside its own stack', function () {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    ThreadDiff::factory()->create(['thread_id' => $child->id]);
    $stranger = Thread::factory()->child(Thread::factory()->create())->create();
    $this->actingAs(User::factory()->create());

    $this->getJson(route('threads.stack.children.diff', [$root, $child]))->assertOk()->assertJsonStructure(['diff' => ['headSha', 'files']]);
    $this->getJson(route('threads.stack.children.diff', [$root, $stranger]))->assertNotFound();
    $this->getJson(route('threads.stack.children.diff', [$root, $root]))->assertNotFound();
});

it('walks spawn, batched results, a failed sub-thread and Stop stack', function () {
    Mail::fake();
    Queue::fake();
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldReceive('steer', 'queue', 'kill', 'interrupt')->andReturn(true)->byDefault();
    [$parent, $parentTask] = threadWithTask();
    $parent->update(['branch' => 'yak/parent']);
    ThreadRepository::factory()->create(['thread_id' => $parent->id, 'repo' => $parent->repo, 'role' => RepositoryRole::Primary]);
    TaskRun::factory()->create(['thread_id' => $parent->id, 'yak_task_id' => $parentTask->id, 'turn_state' => TurnState::Running]);
    $router = app(StackToolRouter::class);
    $call = fn (string $tool, array $input = []) => $router->handle($parent->fresh(), new YakToolCall("c-{$tool}", $tool, $input));

    foreach (['alpha', 'beta', 'gamma'] as $name) {
        expect($call('spawn_thread', ['name' => $name, 'brief' => "Look into {$name}.", 'kind' => 'research'])->isError)->toBeFalse();
    }
    Queue::assertPushed(StartChildThreadJob::class, 3);
    $children = Thread::query()->where('parent_thread_id', $parent->id)->orderBy('id')->get()->keyBy('name');
    expect($call('list_threads')->content)->toContain('alpha', 'beta', 'gamma');

    $runFor = function (string $name, TurnState $state, string $result = '') use ($children): TaskRun {
        $task = $children[$name]->tasks()->first() ?? YakTask::factory()->create(['thread_id' => $children[$name]->id]);

        return TaskRun::factory()->create(['thread_id' => $children[$name]->id, 'yak_task_id' => $task->id, 'turn_state' => $state, 'last_result_event' => ['result' => $result]]);
    };

    // Two results arrive while the third sub-thread still runs: nothing is delivered yet.
    $gamma = $runFor('gamma', TurnState::Running);
    event(new TurnCompleted($runFor('alpha', TurnState::Completed, 'Alpha found X.')));
    event(new TurnCompleted($runFor('beta', TurnState::Completed, 'Beta found Y.')));
    expect(PendingSteeringMessage::query()->count())->toBe(0);

    // A failure goes to the parent at once.
    $children['gamma']->update(['failure_retries' => 2]);
    $gamma->update(['turn_state' => TurnState::Failed]);
    event(new TurnFailed($gamma));
    expect(StackThreadMessage::query()->where('kind', StackThreadMessageKind::Failure)->sole()->delivered_at)->not->toBeNull()
        ->and(PendingSteeringMessage::query()->pluck('text')->implode("\n"))->toContain('Sub-thread gamma');

    $batcher = app(StackResultBatcher::class);
    expect($batcher->deliverDue(now()->toImmutable()))->toBe(1)
        ->and($batcher->deliverDue(now()->toImmutable()))->toBe(0)
        ->and(PendingSteeringMessage::query()->orderByDesc('id')->firstOrFail()->text)->toContain('Alpha found X.', 'Beta found Y.');

    app(StopStack::class)->stop($parent);

    expect($parent->fresh()->stack_stopped_at)->not->toBeNull()
        ->and($call('spawn_thread', ['name' => 'late', 'brief' => 'b', 'kind' => 'research'])->isError)->toBeTrue()
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->count())->toBe(3);
});
