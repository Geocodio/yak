<?php

use App\DataTransferObjects\YakToolCall;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadListFilter;
use App\Http\Resources\StackData;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\StackThreadMessage;
use App\Models\Thread;
use App\Models\ThreadTurnMessage;
use App\Models\User;
use App\Services\Stacks\StackToolRouter;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadList;
use Illuminate\Support\Facades\Queue;

require_once __DIR__ . '/../../Support/ViewsStackHelpers.php';

const STACK_VIEW_ROUTES = [
    'show' => ['GET', '/threads/{thread}/stack', []],
    'limit' => ['PATCH', '/threads/{thread}/stack/limit', ['limit' => 2]],
    'stop' => ['POST', '/threads/{thread}/stack/stop', []],
    'add' => ['POST', '/threads/{thread}/stack/children', ['name' => 'scout', 'brief' => 'Look.', 'kind' => 'research']],
    'take over' => ['POST', '/threads/{child}/stack/take-over', []],
    'split' => ['POST', '/threads/{child}/stack/split', []],
    'drop' => ['POST', '/threads/{child}/stack/drop', []],
    'diff' => ['GET', '/threads/{thread}/stack/children/{child}/diff', []],
];

it('answers each route of a private stack like a missing thread and writes nothing', function (string $route, bool $isAdmin) {
    [$method, $uri, $payload] = STACK_VIEW_ROUTES[$route];
    $root = Thread::factory()->private(User::factory()->create())->create(['title' => 'Hidden plan']);
    $child = Thread::factory()->child($root)->create(['title' => 'Hidden plan child']);
    $stranger = $isAdmin ? User::factory()->admin()->create() : User::factory()->create();
    config(['claude-accounts.admin_user_ids' => $isAdmin ? [$stranger->id] : []]);
    $at = fn (int $thread, int $sub): string => strtr($uri, ['{thread}' => $thread, '{child}' => $sub]);
    $before = [$root->fresh()->getAttributes(), $child->fresh()->getAttributes()];

    $missing = $this->actingAs($stranger)->call($method, $at(999_999, 999_999), $payload);
    $hidden = $this->actingAs($stranger)->call($method, $at($root->id, $child->id), $payload);

    expect($missing->getStatusCode())->toBe(404)
        ->and($hidden->getStatusCode())->toBe(404)
        ->and(withoutPageAddress($hidden->getContent()))->toBe(withoutPageAddress($missing->getContent()))
        ->and($hidden->getContent())->not->toContain('Hidden plan')
        ->and([$root->fresh()->getAttributes(), $child->fresh()->getAttributes()])->toBe($before)
        ->and(Thread::query()->withoutGlobalScopes()->count())->toBe(2);
})->with(array_keys(STACK_VIEW_ROUTES))->with(['another person' => [false], 'an administrator' => [true]]);

it('refuses each change by a person who may see a thread and not drive it', function (string $method, string $route, string $target, array $payload) {
    // Today everybody who sees a thread may drive it, so only a stub can tell the two rights apart.
    $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturnFalse();
    Queue::fake();
    $threads = ['root' => $root = Thread::factory()->create()];
    $threads['child'] = Thread::factory()->child($root)->create();
    $threads['idea'] = Thread::factory()->idea()->create(['visibility' => 'team']);
    $rows = fn (): array => Thread::query()->withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();
    $before = $rows();

    $this->actingAs(User::factory()->create())->call($method, route($route, $threads[$target]), $payload)->assertForbidden();

    expect($rows())->toBe($before)->and(ThreadTurnMessage::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'limit' => ['PATCH', 'threads.stack.limit', 'root', ['limit' => 2]],
    'stop' => ['POST', 'threads.stack.stop', 'child', []],
    'add' => ['POST', 'threads.stack.children.store', 'root', ['name' => 'scout', 'brief' => 'Look.', 'kind' => 'research']],
    'take over' => ['POST', 'threads.stack.take-over', 'child', []],
    'split' => ['POST', 'threads.stack.split', 'child', []],
    'drop' => ['POST', 'threads.stack.drop', 'child', []],
    'rest an idea' => ['PUT', 'threads.idea.update', 'idea', ['action' => 'let_go']],
    'create a ticket' => ['POST', 'threads.linear-issues.create', 'idea', ['version' => 1]],
]);

it('gives the owner of a private stack and a person it is shared with the same controls', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'is_default' => true]);
    $private = Thread::factory()->private($owner)->create(['claude_account_id' => $account->id]);
    $child = Thread::factory()->child($private)->create();
    stackViewShare($private, $guest);

    $this->actingAs($owner)->getJson(route('threads.stack.show', $private))->assertOk()->assertJsonPath('children.0.id', $child->public_id);
    $this->actingAs($guest)->getJson(route('threads.stack.show', $private))->assertOk()
        ->assertJsonCount(1, 'children')
        ->assertJsonPath('canDrive', true)
        ->assertJsonPath('canStop', true)
        ->assertJsonPath('addChild.allowed', true);
    assertReachesTheAction($this->actingAs($guest)->postJson(route('threads.stack.children.store', $private), ['name' => 'a', 'brief' => 'b', 'kind' => 'general', 'model' => 'sonnet']));
});

it('hides a whole stack from a person who cannot open the repository of one sub-thread', function () {
    askGitHubWhoOpensRepositories();
    $owner = User::factory()->create();
    $viewer = User::factory()->create();
    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, $owner, $viewer);
    letOpen(Repository::factory()->create(['slug' => 'acme/secret']), RepositoryPermission::Write, $owner);
    $root = Thread::factory()->create(['owner_user_id' => $owner->id]);
    $open = Thread::factory()->child($root)->create();
    Thread::factory()->child($root)->create(['repo' => 'acme/secret']);

    expect(StackData::for($root, $viewer)['canDrive'])->toBeFalse();

    $this->actingAs($viewer);
    $this->getJson(route('threads.stack.show', $root))->assertNotFound();
    $this->getJson(route('threads.stack.show', $open))->assertNotFound();
    $this->getJson(route('threads.stack.children.diff', [$root, $open]))->assertNotFound();
    $this->postJson(route('threads.stack.stop', $open))->assertNotFound();
});

it('has no take over, split or drop for a main thread', function (string $route) {
    $this->actingAs(User::factory()->create())->post(route($route, Thread::factory()->create()))->assertNotFound();
})->with(['threads.stack.take-over', 'threads.stack.split', 'threads.stack.drop']);

it('lists sub-threads under their parent and leaves a private stack out for others', function () {
    $viewer = User::factory()->create();
    $owner = User::factory()->create();
    $team = Thread::factory()->create(['created_by_user_id' => $viewer->id]);
    $teamChild = Thread::factory()->child($team)->create();
    $private = Thread::factory()->private($owner)->create(['title' => 'Private root']);
    Thread::factory()->child($private)->create(['title' => 'Private child']);
    $rows = function (User $person): array {
        $list = ThreadList::for($person, ThreadListFilter::Everyone);

        return array_column([...$list['threads'], ...$list['needsYou']], null, 'id');
    };

    expect(array_column($rows($viewer)[$team->public_id]['children'], 'id'))->toBe([$teamChild->public_id])
        ->and($rows($viewer))->not->toHaveKey($private->public_id)
        ->and(json_encode($rows($viewer)))->not->toContain('Private child')
        ->and(array_column($rows($owner)[$private->public_id]['children'], 'title'))->toBe(['Private child']);
});

it('names and reaches only the threads of its own stack', function () {
    $other = Thread::factory()->create(['name' => 'elsewhere']);
    $otherChild = Thread::factory()->child($other)->create(['name' => 'hidden-helper']);
    $mine = Thread::factory()->create(['name' => 'mine']);
    $router = app(StackToolRouter::class);

    $listed = $router->handle($mine, new YakToolCall('c1', 'list_threads', []));
    $sent = $router->handle($mine, new YakToolCall('c2', 'send_message', ['to' => (string) $otherChild->id, 'text' => 'hi']));

    expect($listed->isError)->toBeFalse()
        ->and($listed->content)->toContain('mine')
        ->and($listed->content)->not->toContain('hidden-helper')
        ->and($listed->content)->not->toContain('elsewhere')
        ->and($sent->isError)->toBeTrue()
        ->and(StackThreadMessage::query()->count())->toBe(0);
});
