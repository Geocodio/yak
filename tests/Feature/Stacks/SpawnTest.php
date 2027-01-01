<?php

use App\DataTransferObjects\YakToolCall;
use App\DataTransferObjects\YakToolResult;
use App\Enums\ThreadKind;
use App\Enums\ThreadVisibility;
use App\Exceptions\StackRuleViolation;
use App\Jobs\StartChildThreadJob;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Stacks\ChildSpawner;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;
use App\Services\Threads\YakToolRouter;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/LifecycleStackHelpers.php';

function stackLifeSpawn(Thread $parent, string $name = 'helper', ThreadKind $kind = ThreadKind::Implement, mixed ...$options): Thread
{
    return app(ChildSpawner::class)->spawn($parent, $name, 'Do the thing.', $kind, $options['model'] ?? null, ...array_diff_key($options, ['model' => null]));
}

/** @param array<string, mixed> $input */
function stackLifeTool(Thread $thread, array $input, string $tool = 'spawn_thread'): YakToolResult
{
    return app(YakToolRouter::class)->handle($thread, new YakToolCall('call-1', $tool, $input));
}

beforeEach(function () {
    Queue::fake();
});

it('copies the account, visibility, owner and settings baseline of a private main thread', function () {
    $owner = User::factory()->create();
    $parent = stackLifeParent(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $owner->id, 'settings_baseline' => ['project' => 'hash'], 'settings_baseline_content' => '{}', 'settings_baseline_commit' => str_repeat('c', 40)]);

    $child = app(ChildSpawner::class)->spawn($parent, 'Look Up Docs', '  Find the docs.  ', ThreadKind::Research, null)->fresh();

    expect($child->visibility)->toBe(ThreadVisibility::Private)
        ->and($child->owner_user_id)->toBe($owner->id)
        ->and($child->claude_account_id)->toBe($parent->claude_account_id)
        ->and($child->parent_thread_id)->toBe($parent->id)
        ->and($child->root_thread_id)->toBe($parent->id)
        ->and($child->repo)->toBe('acme/widgets')
        ->and($child->name)->toBe('look-up-docs')
        ->and($child->kind)->toBe(ThreadKind::Research)
        ->and($child->brief)->toBe('Find the docs.')
        ->and($child->branch)->toBeNull()
        ->and($child->opens_pull_request)->toBeFalse()
        ->and($child->model)->toBe('sonnet')
        ->and($child->settings_baseline)->toBe(['project' => 'hash'])
        ->and($child->settings_baseline_content)->toBe('{}')
        ->and($child->primaryRepository?->repo)->toBe('acme/widgets');
});

it('builds the branch of a sub-thread from the parent branch and its own name, and numbers a clashing name', function () {
    // A baseline without a commit did not come from GitHub, so no sub-thread takes it.
    $parent = stackLifeParent(['settings_baseline' => ['project' => 'hash'], 'settings_baseline_commit' => null]);

    $first = stackLifeSpawn($parent, 'worker', ThreadKind::Implement, model: 'opus');
    $second = stackLifeSpawn($parent, 'worker', ThreadKind::Mockup);
    $parent->update(['branch' => null, 'name' => 'the-parent']);
    $third = stackLifeSpawn($parent, 'worker', ThreadKind::General);
    $fourth = stackLifeSpawn($parent, 'other');
    $titled = stackLifeSpawn($parent, 'another', title: str_repeat('t', 130));

    expect([$first->name, $second->name, $third->name])->toBe(['worker', 'worker-2', 'worker-3'])
        ->and($first->branch)->toBe('yak/yak/parent/worker')
        ->and($first->model)->toBe('opus')
        ->and($first->fresh()->settings_baseline)->toBeNull()
        ->and($second->branch)->toBe('yak/yak/parent/worker-2')
        ->and($third->branch)->toBeNull()
        ->and($fourth->branch)->toBe('yak/the-parent/other')
        ->and($fourth->title)->toBe('Other')
        ->and($titled->title)->toBe(str_repeat('t', 120) . '...');
});

it('gives a sub-thread of another repository its own pull request and no baseline of the parent', function () {
    stackLifeOpenRepositoryAccess();
    $parent = stackLifeParent(['settings_baseline' => ['project' => 'hash'], 'settings_baseline_commit' => str_repeat('c', 40)]);
    Repository::factory()->create(['slug' => 'acme/website']);

    $child = stackLifeSpawn($parent, repo: 'acme/website')->fresh();

    expect($child->repo)->toBe('acme/website')
        ->and($child->opens_pull_request)->toBeTrue()
        ->and($child->settings_baseline)->toBeNull()
        ->and($child->settings_baseline_commit)->toBeNull()
        ->and($child->primaryRepository->sandbox_path)->toBe('/workspace')
        ->and(YakTask::query()->where('thread_id', $child->id)->sole()->branch_name)->toBe($child->branch);
});

it('keeps the parent branch and the sub-thread name out of a branch in a public repository', function () {
    Repository::factory()->public()->create(['slug' => 'acme/widgets']);
    $parent = stackLifeParent();

    $child = stackLifeSpawn($parent, 'secret-name')->fresh();

    expect($child->branch)->not->toContain('parent')
        ->and($child->branch)->not->toContain('secret-name')
        ->and($child->primaryRepository->branch)->toBe($child->branch);
});

it('records who the sub-thread works for', function (bool $hasActor, bool $hasRequester) {
    [$owner, $person] = User::factory()->count(2)->create()->all();
    $parent = stackLifeParent(['owner_user_id' => $owner->id]);
    // Who drove the turn says nothing about who wrote its text.
    $run = TaskRun::factory()->create(['thread_id' => $parent->id, 'driver_user_id' => $person->id]);

    $child = stackLifeSpawn($parent, spawnedBy: $run, actor: $hasActor ? $person : null, requester: $hasRequester ? $person : null);
    $task = YakTask::query()->where('thread_id', $child->id)->sole();

    expect($child->created_by_user_id)->toBe($hasActor ? $person->id : $owner->id)
        ->and($child->owner_user_id)->toBe($owner->id)
        ->and($child->spawned_by_task_run_id)->toBe($run->id)
        ->and($task->started_by_user_id)->toBe($hasActor || $hasRequester ? $person->id : null)
        ->and($task->source)->toBe(YakTask::SOURCE_STACK)
        ->and($task->external_id)->toStartWith('STACK-')
        ->and($task->description)->toBe('Do the thing.');
})->with([
    'a person who added it' => [true, false],
    'a turn that a person asked for' => [false, true],
    'a turn that nobody asked for' => [false, false],
]);

it('creates nothing for a sub-thread that may not exist', function (Closure $spawn, string $message) {
    $parent = stackLifeParent();

    expect(fn () => $spawn($parent))->toThrow(StackRuleViolation::class, $message)
        ->and(Thread::query()->where('parent_thread_id', $parent->id)->exists())->toBeFalse();
})->with([
    'a root kind' => [fn (Thread $parent) => stackLifeSpawn($parent, kind: ThreadKind::Root), 'A sub-thread must be research, implement, mockup or general.'],
    'no brief' => [fn (Thread $parent) => app(ChildSpawner::class)->spawn($parent, 'helper', '   ', ThreadKind::General, null), 'A sub-thread needs a brief.'],
    'an unknown model' => [fn (Thread $parent) => stackLifeSpawn($parent, model: 'gpt-9'), 'Unknown model'],
]);

it('starts a sub-thread from a tool call of the main thread', function () {
    $parent = stackLifeParent();

    $result = stackLifeTool($parent, ['name' => 'docs', 'brief' => 'Find the docs.', 'kind' => 'research', 'effort' => 'xhigh']);

    $child = Thread::query()->where('parent_thread_id', $parent->id)->sole();
    expect($result)->toEqual(new YakToolResult(false, 'Started sub-thread docs (research).'))
        ->and($child->brief)->toBe('Find the docs.')
        ->and($child->effort)->toBe('xhigh');
    Queue::assertPushed(StartChildThreadJob::class, fn (StartChildThreadJob $job): bool => $job->childThreadId === $child->id);
});

it('answers a spawn that cannot happen with an error result and starts nothing', function (Closure $makeThread, array $input, string $content) {
    $thread = $makeThread();
    $before = Thread::query()->count();

    $result = stackLifeTool($thread, ['name' => 'x', 'brief' => 'y', 'kind' => 'general', ...$input]);

    expect($result->isError)->toBeTrue()
        ->and($result->content)->toContain($content)
        ->and(Thread::query()->count())->toBe($before);
    Queue::assertNothingPushed();
})->with([
    'from a sub-thread' => [fn () => Thread::factory()->child(stackLifeParent())->create(), [], 'cannot spawn'],
    'on a thread on a computer' => [fn () => Thread::factory()->ownedByDevice()->create(), [], 'Teleport this session to Yak first.'],
    'an unknown kind' => [fn () => stackLifeParent(), ['kind' => 'nope'], 'spawn_thread needs a name and a kind'],
    'no name' => [fn () => stackLifeParent(), ['name' => ' '], 'spawn_thread needs a name and a kind'],
    'an unknown model' => [fn () => stackLifeParent(), ['model' => 'gpt-9'], 'opus, fable, sonnet, haiku'],
    'while an automation is set up' => [fn () => stackLifeParent(['is_automation_setup' => true]), [], 'spawn_thread is not available while you set up an automation.'],
]);

it('passes every other tool to the router it wraps, inside the public repository limits', function () {
    expect(app(YakToolRouter::class))->toBeInstanceOf(PublicRepoToolRouter::class)
        ->and(stackLifeTool(Thread::factory()->create(), [], 'other_tool')->content)->toBe('The other_tool tool is not available yet.');
});
