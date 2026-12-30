<?php

use App\Enums\RepositoryPermission;
use App\Enums\ThreadVisibility;
use App\Http\Middleware\EnsureTaskDriveRights;
use App\Http\Middleware\EnsureThreadDriveRights;
use App\Models\Repository;
use App\Models\Scopes\VisibleThreadScope;
use App\Models\Thread;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Policies\ThreadPolicy;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadNotificationGuard;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * One team with every kind of person, and threads of every kind. `locked` cannot open the repository on GitHub, and every
 * private thread is shared with `locked` too, so only the repository rule keeps them out. `guest` has a share.
 *
 * @return array{people: array<string, User>, threads: array<string, Thread>}
 */
function accessRuleWorld(): array
{
    $people = [];
    foreach (['owner', 'guest', 'teammate', 'admin', 'locked'] as $name) {
        $people[$name] = User::factory()->create($name === 'admin' ? ['email' => 'admin@example.com'] : []);
    }

    letOpen(Repository::factory()->create(['slug' => 'acme/widgets']), RepositoryPermission::Write, ...array_values(array_diff_key($people, ['locked' => null])));
    letOpen(Repository::factory()->create(['slug' => 'acme/other']), RepositoryPermission::Write, $people['locked']);
    askGitHubWhoOpensRepositories();

    $owner = ['owner_user_id' => $people['owner']->id];
    $private = ['visibility' => ThreadVisibility::Private];
    $share = function (Thread $thread, string ...$names) use ($people): void {
        foreach ($names as $name) {
            ThreadShare::factory()->create(['thread_id' => $thread->id, 'user_id' => $people[$name]->id]);
        }
    };

    $threads = [];
    $threads['team'] = Thread::factory()->create($owner);
    $threads['private'] = Thread::factory()->create($owner + $private);
    $threads['ownerless team'] = Thread::factory()->create();
    $threads['ownerless private'] = Thread::factory()->create($private);
    $share($threads['private'], 'guest', 'locked');
    $share($threads['ownerless private'], 'guest', 'locked');

    // The rows of the sub-threads say something else than their root: the root decides.
    $child = fn (Thread $root, array $attributes): Thread => Thread::factory()->create(['parent_thread_id' => $root->id, 'root_thread_id' => $root->id, ...$attributes]);
    $threads['sub-thread of private'] = $child($threads['private'], ['owner_user_id' => $people['teammate']->id]);
    $threads['sub-thread of team'] = $child($threads['team'], $private);
    $share($threads['sub-thread of private'], 'teammate');

    return ['people' => $people, 'threads' => $threads];
}

/** @return list<string> */
function accessRuleNames(array $people, callable $may): array
{
    return array_keys(array_filter($people, $may));
}

const ACCESS_RULE_EVERYONE = ['owner', 'guest', 'teammate', 'admin'];

it('shows each thread to exactly the people the rules name, in every way of asking', function () {
    ['people' => $people, 'threads' => $threads] = accessRuleWorld();
    $expected = [
        'team' => ACCESS_RULE_EVERYONE,
        'private' => ['owner', 'guest'],
        'ownerless team' => ACCESS_RULE_EVERYONE,
        'ownerless private' => ['guest'],
        'sub-thread of private' => ['owner', 'guest'],
        'sub-thread of team' => ACCESS_RULE_EVERYONE,
    ];
    $access = app(ThreadAccess::class);
    $policy = app(ThreadPolicy::class);

    $listed = [];
    foreach ($people as $name => $person) {
        $listed[$name] = Thread::visibleTo($person)->pluck('id')->all();
    }

    foreach ($threads as $label => $thread) {
        expect([
            'canSee' => accessRuleNames($people, fn (User $person) => $access->canSee($person, $thread)),
            'canDrive' => accessRuleNames($people, fn (User $person) => $access->canDrive($person, $thread)),
            'view policy' => accessRuleNames($people, fn (User $person) => $policy->view($person, $thread)),
            'drive policy' => accessRuleNames($people, fn (User $person) => $policy->drive($person, $thread)),
            'visibleTo' => array_keys(array_filter($listed, fn (array $ids) => in_array($thread->id, $ids, true))),
            'peopleWhoCanSee' => array_keys(array_intersect(array_map(fn (User $person) => $person->id, $people), $access->peopleWhoCanSee($thread)->pluck('id')->all())),
        ])->each->toBe($expected[$label], $label);
    }

    expect($access->canSee(null, $threads['team']))->toBeFalse()
        ->and($access->canDrive(null, $threads['team']))->toBeFalse()
        ->and(Thread::visibleTo(null)->count())->toBe(0)
        ->and($access->isOwner($people['owner'], $threads['sub-thread of private']))->toBeTrue()
        ->and($access->isOwner($people['teammate'], $threads['sub-thread of private']))->toBeFalse()
        ->and($access->isOwner($people['guest'], $threads['private']))->toBeFalse()
        ->and($access->isOwner(null, $threads['ownerless team']))->toBeFalse();
});

it('keeps sharing, publishing and claiming with the people who may do them', function () {
    ['people' => $people, 'threads' => $threads] = accessRuleWorld();
    $threads['confirmed private'] = Thread::factory()->create(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $people['owner']->id, 'publish_acknowledged_at' => now()]);
    ThreadShare::factory()->create(['thread_id' => $threads['confirmed private']->id, 'user_id' => $people['guest']->id]);
    $threads['ownerless started by a person'] = Thread::factory()->create(['created_by_user_id' => $people['teammate']->id]);
    $threads['sub-thread of ownerless team'] = Thread::factory()->create(['parent_thread_id' => $threads['ownerless team']->id, 'root_thread_id' => $threads['ownerless team']->id, 'owner_user_id' => $people['guest']->id, 'created_by_user_id' => $people['guest']->id]);
    $access = app(ThreadAccess::class);

    // [canShare, canPublishFiles, canPublish, canClaim]
    $expected = [
        'team' => [['owner'], ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, []],
        'private' => [['owner'], ['owner'], ['owner'], []],
        'confirmed private' => [['owner'], ['owner'], ['owner', 'guest'], []],
        'ownerless team' => [ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE],
        'ownerless private' => [[], [], [], []],
        'ownerless started by a person' => [ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, []],
        'sub-thread of private' => [['owner'], ['owner'], ['owner'], []],
        'sub-thread of ownerless team' => [ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE, ACCESS_RULE_EVERYONE],
    ];

    foreach ($expected as $label => [$share, $publishFiles, $publish, $claim]) {
        $thread = $threads[$label];

        expect(accessRuleNames($people, fn (User $person) => $access->canShare($person, $thread)))->toBe($share, "share {$label}")
            ->and(accessRuleNames($people, fn (User $person) => $access->canPublishFiles($person, $thread)))->toBe($publishFiles, "publish files {$label}")
            ->and(accessRuleNames($people, fn (User $person) => $access->canPublish($person, $thread)))->toBe($publish, "publish {$label}")
            ->and(accessRuleNames($people, fn (User $person) => $access->canClaim($person, $thread)))->toBe($claim, "claim {$label}");
    }

    expect($access->canShare(null, $threads['ownerless team']))->toBeFalse()
        ->and($access->canPublishFiles(null, $threads['team']))->toBeFalse()
        ->and($access->canClaim(null, $threads['ownerless team']))->toBeFalse();
});

it('hides other private threads and their tasks from a signed-in person, and nothing from a job', function () {
    $owner = User::factory()->create();
    $guest = User::factory()->create();
    $private = Thread::factory()->private($owner)->create(['title' => 'Secret plan']);
    $child = Thread::factory()->create(['parent_thread_id' => $private->id, 'root_thread_id' => $private->id]);
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $guest->id]);
    $task = YakTask::factory()->create(['thread_id' => $child->id]);
    $threadless = YakTask::factory()->create(['thread_id' => null]);
    $both = [$private->id, $child->id];

    expect(auth()->check())->toBeFalse()
        ->and(Thread::pluck('id')->all())->toBe($both)
        ->and(YakTask::count())->toBe(2);

    $this->actingAs($stranger = User::factory()->create());
    expect(Thread::count())->toBe(0)
        ->and(YakTask::pluck('id')->all())->toBe([$threadless->id])
        ->and(Thread::withoutGlobalScopes()->count())->toBe(2)
        ->and(Thread::withoutVisibilityScope()->pluck('id')->all())->toBe($both)
        ->and(Thread::withoutVisibilityScope()->removedScopes())->toBe([VisibleThreadScope::class])
        ->and(YakTask::withoutVisibilityScope()->pluck('id')->all())->toBe([$task->id, $threadless->id]);

    foreach ([$owner, $guest] as $person) {
        $this->actingAs($person);
        expect(Thread::pluck('id')->all())->toBe($both)->and(YakTask::count())->toBe(2);
    }

    $guard = app(ThreadNotificationGuard::class);
    expect($guard->mayNotify($stranger, $private))->toBeFalse()
        ->and($guard->mayNotify($owner, $private))->toBeTrue()
        ->and($guard->liveActivityTitle($private))->not->toContain('Secret')
        ->and($guard->liveActivityTitle(Thread::factory()->create(['title' => 'Fix the cache'])))->toBe('Fix the cache');

    $guest->delete();
    expect(ThreadShare::count())->toBe(0);
});

/**
 * The status that a drive middleware answers for this person, without the route binding that hides the row first.
 */
function accessRuleDriveStatus(string $middleware, User $person, string $parameter, Thread|YakTask $model): int
{
    $request = Request::create('/drive', 'POST');
    $route = (new Route('POST', '/drive', fn () => null))->bind($request);
    $route->setParameter($parameter, $model);
    $request->setRouteResolver(fn () => $route);
    $request->setUserResolver(fn () => $person);
    // The thread gate asks who is signed in. A task keeps nobody signed in, or its thread relation is already hidden.
    if ($middleware === EnsureThreadDriveRights::class) {
        auth()->setUser($person);
    }

    try {
        return app($middleware)->handle($request, fn () => response('passed'))->getStatusCode();
    } catch (HttpException $exception) {
        return $exception->getStatusCode();
    }
}

it('refuses a thread action with 404 to who cannot see the thread and 403 to who may only look', function () {
    $guest = User::factory()->create();
    $private = Thread::factory()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $guest->id]);
    $status = fn (User $person) => accessRuleDriveStatus(EnsureThreadDriveRights::class, $person, 'thread', $private);

    expect($status(User::factory()->create()))->toBe(404)
        ->and($status($guest))->toBe(200);

    // Nobody can look without driving today, so the drive gate is checked with a viewer whom the gate denies.
    Gate::before(fn (User $user, string $ability) => $ability === 'drive' ? false : null);
    expect($status($guest))->toBe(403);
});

it('refuses a task action of a thread to who cannot drive the thread', function () {
    $guest = User::factory()->create();
    $private = Thread::factory()->private()->create();
    ThreadShare::factory()->create(['thread_id' => $private->id, 'user_id' => $guest->id]);
    $task = YakTask::factory()->create(['thread_id' => $private->id]);
    $status = fn (User $person, YakTask $of) => accessRuleDriveStatus(EnsureTaskDriveRights::class, $person, 'task', $of);
    $stranger = User::factory()->create();

    expect($status($stranger, $task->fresh()))->toBe(403)
        ->and($status($guest, $task->fresh()))->toBe(200)
        ->and($status($stranger, YakTask::factory()->create(['thread_id' => null])))->toBe(200);
});
