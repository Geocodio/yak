<?php

use App\DataTransferObjects\RepositoryAccessResult;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadStatus;
use App\Models\PendingSteeringMessage;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\User;
use App\Services\Push\PushPayloadFactory;
use App\Services\Push\RepositoryRequestPush;
use App\Services\Teleport\ThreadNotOwnedByYak;
use App\Services\Threads\Repos\RepositoryAccess;
use App\Services\Threads\Repos\RepositoryAccessRequests;
use App\Services\Threads\Repos\RepositoryCardPublisher;
use App\Services\Threads\Repos\RepositoryConnection;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\TurnRequester;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require_once __DIR__ . '/../../../Support/RecapHelpers.php';

/**
 * A team thread of Priya with a task, without a turn: what the card needs.
 *
 * @return array{0: Thread, 1: User}
 */
function accessCardWorld(): array
{
    $fakes = fakeTurnCollaborators();
    $fakes['commands']->shouldIgnoreMissing();
    $fakes['concurrency']->shouldReceive('heldCount')->andReturn(0)->byDefault();
    [$thread] = threadWithTask();
    $priya = User::factory()->create(['name' => 'Priya Nair']);
    $thread->forceFill(['visibility' => 'team', 'created_by_user_id' => $priya->id, 'owner_user_id' => $priya->id])->save();

    return [$thread, $priya];
}

beforeEach(function () {
    $privateKey = testRsaKey();
    config()->set('yak.channels.github.app_id', '999');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 42);

    [$this->thread, $this->priya] = accessCardWorld();
    $this->admin = User::factory()->create(['is_admin' => true, 'name' => 'Ada Admin']);
    $this->otherAdmin = User::factory()->create(['is_admin' => true, 'name' => 'Bo Admin']);
    $this->visible = function (array $slugs): void {
        $fakes = [
            'api.github.com/app/installations/42/access_tokens' => Http::response(['token' => 'ghs_x', 'expires_at' => now()->addHour()->toIso8601String()], 201),
            'api.github.com/app' => Http::response(['slug' => 'yak-app']),
            ...installationFakes(['contents' => 'read'], $slugs),
        ];

        foreach ($slugs as $slug) {
            $fakes["api.github.com/repos/{$slug}"] = Http::response(['description' => 'Docs', 'private' => true, 'language' => 'PHP', 'default_branch' => 'main', 'pushed_at' => '2026-12-10T10:00:00Z']);
            $fakes["api.github.com/repos/{$slug}/installation"] = Http::response(['id' => 42]);
        }

        Http::fake([...$fakes, 'api.github.com/repos/*' => Http::response([], 404)]);
    };
    $this->denied = function (string $cause = 'not_in_yak') {
        app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', $cause, $cause === 'not_in_yak' ? ['description' => 'Docs', 'isPrivate' => true, 'language' => 'PHP', 'defaultBranch' => 'main', 'pushedAt' => null] : null));
    };
    $this->cards = fn (?Thread $thread = null): array => DB::table('thread_events')->where('thread_id', ($thread ?? $this->thread)->id)->where('type', 'repository')->orderBy('sequence')->get()
        ->map(fn (object $row): array => json_decode($row->payload, true))->all();
});

it('lists every admin, the install link for a missing app, and nobody who asked yet on a denied card', function () {
    ($this->visible)([]);
    ($this->denied)('app_missing');

    $card = ($this->cards)()[0];

    expect($card['cause'])->toBe('app_missing')
        ->and($card['github'])->toBeNull()
        ->and(collect($card['admins'])->pluck('name')->all())->toBe(['Ada Admin', 'Bo Admin'])
        ->and($card['installUrl'])->toBe('https://github.com/apps/yak-app/installations/new')
        ->and($card['askedBy'])->toBeNull()
        ->and($card['askedAt'])->toBeNull();
});

it('lets a member ask the admins once: every admin is pushed, the card names the asker, a repeat within the hour sends nothing', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $sent = [];
    $this->mock(RepositoryRequestPush::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->andReturnUsing(function (User $admin, User $asker, string $repository, string $url) use (&$sent): bool {
            $sent[] = [$admin->name, $asker->name, $repository, $url];

            return true;
        });
    });

    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();
    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $url = '/repos/create?repo=acme%2Fdocs&thread=' . $this->thread->public_id;
    expect($sent)->toBe([['Ada Admin', 'Priya Nair', 'acme/docs', $url], ['Bo Admin', 'Priya Nair', 'acme/docs', $url]])
        ->and(($this->cards)())->toHaveCount(2)
        ->and(($this->cards)()[1]['askedBy'])->toBe(['id' => $this->priya->id, 'name' => 'Priya Nair'])
        ->and(($this->cards)()[1]['askedAt'])->not->toBeNull()
        ->and(collect(($this->cards)()[1]['admins'])->pluck('name')->all())->toBe(['Ada Admin', 'Bo Admin'])
        ->and(($this->cards)()[1]['state'])->toBe('no_access');

    $this->travel(61)->minutes();
    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    expect($sent)->toHaveCount(4);
});

it('shows a push payload that names the asker and the repository but no thread', function () {
    $payload = app(PushPayloadFactory::class)->forRepositoryRequest('Priya Nair', 'acme/docs', '/repos/create?repo=acme%2Fdocs');

    expect($payload['body'])->toBe('Priya Nair asked for acme/docs to be connected to Yak.')
        ->and($payload['kind'])->toBe('account');
});

it('keeps who asked when the person checks again and the repository is still out of reach', function () {
    ($this->visible)([]);
    ($this->denied)();
    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'), ['id' => $this->priya->id, 'name' => 'Priya Nair'], now()->toIso8601String());

    $this->actingAs($this->priya)->post(route('threads.repository-access.check', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $card = collect(($this->cards)())->last();
    expect($card['cause'])->toBe('app_missing')
        ->and($card['askedBy']['name'])->toBe('Priya Nair')
        ->and($card['state'])->toBe('no_access');
});

it('answers somebody who cannot see the thread as if it were missing', function (string $action) {
    ($this->denied)();
    $this->thread->forceFill(['visibility' => 'private'])->save();

    $this->actingAs(User::factory()->create())->post(route("threads.repository-access.{$action}", $this->thread), ['repo' => 'acme/docs'])->assertNotFound();
    expect(($this->cards)())->toHaveCount(1);
})->with(['ask', 'check']);

it('refuses a person who may see the thread but not drive it', function (string $action) {
    ($this->denied)();
    $this->partialMock(ThreadAccess::class)->shouldReceive('canDrive')->andReturn(false);

    $this->actingAs($this->priya)->post(route("threads.repository-access.{$action}", $this->thread), ['repo' => 'acme/docs'])->assertForbidden();
    expect(($this->cards)())->toHaveCount(1);
})->with(['ask', 'check']);

it('does not notify the admin who asks', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $asked = [];
    $this->mock(RepositoryRequestPush::class)->shouldReceive('send')->andReturnUsing(function (User $admin) use (&$asked): bool {
        $asked[] = $admin->name;

        return true;
    });

    app(RepositoryAccessRequests::class)->ask($this->thread, $this->admin, 'acme/docs');

    expect($asked)->toBe(['Bo Admin']);
});

it('continues in the name of the person of the last turn only while they may still write in the thread', function (bool $isStillShared) {
    Repository::factory()->create(['slug' => 'acme/docs']);
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Read the docs'), 'I need acme/docs.');
    ($this->denied)();
    $isStillShared || $this->thread->forceFill(['visibility' => 'private', 'owner_user_id' => $this->admin->id, 'created_by_user_id' => $this->admin->id])->save();

    app(RepositoryConnection::class)->continueThread($this->thread->refresh(), 'acme/docs');

    $author = DB::table('thread_turn_messages')->where('send_key', 'like', 'repository-connected-%')->value('author_user_id');
    expect($author)->toBe($isStillShared ? $this->priya->id : null);
})->with([true, false]);

it('collapses the card and continues the thread by itself when a check finds the repository connected', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $turns = TaskRun::query()->where('thread_id', $this->thread->id)->count();

    $this->actingAs($this->priya)->post(route('threads.repository-access.check', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $latest = collect(($this->cards)())->last();
    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->first();
    expect($latest['state'])->toBe('connected')
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe($turns + 1)
        ->and($turn->prompt)->toContain('acme/docs is now connected to Yak. Continue the request that needed it.');
});

it('continues only the threads that waited for the repository when it becomes ready', function () {
    $waiting = $this->thread;
    [$other] = accessCardWorld();
    ($this->visible)(['acme/docs']);
    $unrelated = $other;
    app(RepositoryCardPublisher::class)->publishDenied($unrelated->id, 'acme/other', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'));
    ($this->denied)();
    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'setup_status' => 'running']);
    $before = fn (Thread $thread): int => TaskRun::query()->where('thread_id', $thread->id)->count();
    $waitingTurns = $before($waiting);
    $unrelatedTurns = $before($unrelated);

    $repository->update(['setup_status' => 'ready']);
    $repository->update(['setup_status' => 'pending']);
    $repository->update(['setup_status' => 'ready']);

    expect(collect(($this->cards)($waiting))->last()['state'])->toBe('connected')
        ->and($before($waiting))->toBe($waitingTurns + 1)
        ->and(collect(($this->cards)($unrelated))->last()['state'])->toBe('no_access')
        ->and($before($unrelated))->toBe($unrelatedTurns)
        ->and(PendingSteeringMessage::query()->where('text', 'like', '%acme/docs is now connected%')->count())->toBeLessThanOrEqual(1);
});

it('posts no ask and says so on the card when no admin could get a notification', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();

    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $card = collect(($this->cards)())->last();
    expect($card['askedAt'])->toBeNull()
        ->and($card['askedBy'])->toBeNull()
        ->and($card['noAdminNotified'])->toBeTrue();
});

it('names only the admins that were notified', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $this->mock(RepositoryRequestPush::class, fn ($mock) => $mock->shouldReceive('send')->andReturnUsing(fn (User $admin): bool => $admin->name === 'Bo Admin'));

    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    $card = collect(($this->cards)())->last();
    expect(collect($card['admins'])->pluck('name')->all())->toBe(['Bo Admin'])->and($card['askedAt'])->not->toBeNull();
});

it('names and asks only the admins who can open a repository that is switched off', function () {
    askGitHubWhoOpensRepositories();
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs', 'is_active' => false]);
    letOpen($docs, RepositoryPermission::Write, $this->otherAdmin);
    letOpen(Repository::query()->where('slug', $this->thread->repo)->firstOr(fn () => Repository::factory()->create(['slug' => $this->thread->repo])), RepositoryPermission::Write, $this->priya);
    ($this->visible)(['acme/docs']);
    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, app(RepositoryAccess::class)->check('acme/docs'));
    expect(array_column(($this->cards)()[0]['admins'], 'name'))->toBe(['Bo Admin']);

    $asked = [];
    $this->mock(RepositoryRequestPush::class)->shouldReceive('send')->andReturnUsing(function (User $admin) use (&$asked): bool {
        $asked[] = $admin->name;

        return true;
    });
    app(RepositoryAccessRequests::class)->ask($this->thread, $this->priya, 'acme/docs');

    expect($asked)->toBe(['Bo Admin']);
});

it('does not show a repository as connected to people who cannot open it', function (string $trigger) {
    askGitHubWhoOpensRepositories();
    $docs = Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs', 'setup_status' => 'running']);
    letOpen($docs, RepositoryPermission::Write, $this->otherAdmin);
    letOpen(Repository::query()->where('slug', $this->thread->repo)->firstOr(fn () => Repository::factory()->create(['slug' => $this->thread->repo])), RepositoryPermission::Write, $this->priya);
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $act = fn () => match ($trigger) {
        'check' => app(RepositoryAccessRequests::class)->check($this->thread, 'acme/docs'),
        'ask' => app(RepositoryAccessRequests::class)->ask($this->thread, $this->priya, 'acme/docs'),
        'setup' => $docs->refresh()->update(['setup_status' => $docs->setup_status === 'ready' ? 'running' : 'ready']),
    };

    $act();
    expect(($this->cards)())->toHaveCount(1)->and(($this->cards)()[0]['state'])->toBe('no_access');

    letOpen($docs, RepositoryPermission::Read, ...User::query()->get());
    app()->forgetScopedInstances();
    $docs->update(['setup_status' => 'running']);
    $act();
    expect(collect(($this->cards)())->last()['state'])->toBe('connected');
})->with(['check', 'ask', 'setup']);

it('keeps who asked on a repeated denial, so the ask does not show again', function () {
    ($this->denied)();
    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'), ['id' => $this->priya->id, 'name' => 'Priya Nair'], now()->toIso8601String(), [['id' => $this->admin->id, 'name' => 'Ada Admin']]);

    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'));

    $card = collect(($this->cards)())->last();
    expect($card['askedBy']['name'])->toBe('Priya Nair')
        ->and($card['askedAt'])->not->toBeNull()
        ->and(collect($card['admins'])->pluck('name')->all())->toBe(['Ada Admin']);
});

it('continues a thread once however often it is asked to, with one text and one turn', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->denied)();
    $turns = TaskRun::query()->where('thread_id', $this->thread->id)->count();

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');
    app(RepositoryConnection::class)->continueThread($this->thread, 'ACME/docs');

    $connected = collect(($this->cards)())->where('state', 'connected');
    expect($connected)->toHaveCount(1)
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe($turns + 1)
        ->and(PendingSteeringMessage::query()->where('text', 'like', '%acme/docs is now connected%')->count())->toBe(0);
});

it('sends the continuing text under a key that names the card it answers', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->denied)();
    $eventId = DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'repository')->value('id');

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');

    expect(DB::table('thread_turn_messages')->where('send_key', 'repository-connected-' . $eventId)->count())->toBe(1);
});

it('leaves the card waiting when the thread is not Yak\'s to continue', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->denied)();
    $this->partialMock(ThreadTurns::class, fn ($mock) => $mock->shouldReceive('steer')->andThrow(new ThreadNotOwnedByYak));

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');

    expect(collect(($this->cards)())->last()['state'])->toBe('no_access');
});

it('finds a waiting thread whatever the case of the name on its card', function () {
    ($this->visible)(['acme/docs']);
    app(RepositoryCardPublisher::class)->publishDenied($this->thread->id, 'ACME/Docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'));
    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'setup_status' => 'running']);

    $repository->update(['setup_status' => 'ready']);

    expect(collect(($this->cards)())->last()['state'])->toBe('connected');
});

it('continues the waiting thread when the connected repository has a short name in Yak', function () {
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    $repository = Repository::factory()->create(['slug' => 'docs', 'github_full_name' => 'acme/docs', 'setup_status' => 'running']);

    $repository->update(['setup_status' => 'ready']);

    expect(collect(($this->cards)())->last()['state'])->toBe('connected');
});

it('reaches a repository on GitHub by its full name, whichever name it is asked for', function (string $name) {
    Repository::factory()->create(['slug' => 'docs', 'github_full_name' => 'acme/docs']);
    ($this->visible)(['acme/docs']);

    expect(app(RepositoryAccess::class)->check($name)->allowed)->toBeTrue();
})->with(['docs', 'acme/docs']);

it('reports a switched-off repository as its own cause and leads an admin to its settings', function () {
    Repository::factory()->create(['slug' => 'acme/docs', 'is_active' => false]);
    ($this->visible)(['acme/docs']);

    $result = app(RepositoryAccess::class)->check('acme/docs');

    expect($result->allowed)->toBeFalse()
        ->and($result->cause)->toBe('inactive')
        ->and($result->repositorySlug)->toBe('acme/docs');

    $sent = [];
    ($this->denied)('inactive');
    $this->mock(RepositoryRequestPush::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->andReturnUsing(function (User $admin, User $asker, string $repository, string $url) use (&$sent): bool {
            $sent[] = $url;

            return true;
        });
    });
    $this->actingAs($this->priya)->post(route('threads.repository-access.ask', $this->thread), ['repo' => 'acme/docs'])->assertRedirect();

    expect($sent)->toBe([route('repos.edit', 'acme/docs', absolute: false), route('repos.edit', 'acme/docs', absolute: false)])
        ->and(collect(($this->cards)())->last()['cause'])->toBe('inactive');
});

it('continues the waiting thread when a switched-off repository is switched back on', function () {
    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'is_active' => false, 'setup_status' => 'ready']);
    ($this->visible)(['acme/docs']);
    ($this->denied)('inactive');

    $repository->update(['is_active' => true]);

    expect(collect(($this->cards)())->last()['state'])->toBe('connected');
});

it('matches a repository without regard to case when it checks access', function () {
    Repository::factory()->create(['slug' => 'Acme/Docs']);
    ($this->visible)(['Acme/Docs']);

    expect(app(RepositoryAccess::class)->check('acme/docs')->allowed)->toBeTrue();
});

it('goes on with the other waiting threads when one of them fails to continue', function () {
    [$other] = accessCardWorld();
    ($this->visible)(['acme/docs']);
    ($this->denied)();
    app(RepositoryCardPublisher::class)->publishDenied($other->id, 'acme/docs', 'changes', null, new RepositoryAccessResult(false, 'x', 'not_in_yak'));
    $calls = 0;
    $this->partialMock(ThreadTurns::class, function ($mock) use (&$calls): void {
        $mock->shouldReceive('steer')->andReturnUsing(function () use (&$calls): never {
            $calls++;

            throw new RuntimeException('boom');
        });
    });

    $repository = Repository::factory()->create(['slug' => 'acme/docs', 'setup_status' => 'ready']);
    app(RepositoryConnection::class)->continueWaiting($repository);

    expect($calls)->toBe(2);
});

it('leaves an app_missing card waiting when the repository becomes ready but the GitHub app still cannot see it', function () {
    ($this->visible)([]);
    ($this->denied)('app_missing');
    $repository = Repository::factory()->create(['slug' => 'acme/docs']);
    $turns = TaskRun::query()->where('thread_id', $this->thread->id)->count();

    app(RepositoryConnection::class)->continueWaiting($repository);

    expect(collect(($this->cards)())->last()['state'])->toBe('no_access')
        ->and(TaskRun::query()->where('thread_id', $this->thread->id)->count())->toBe($turns);
});

it('does not continue a card stored without a cause', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->denied)();
    $row = DB::table('thread_events')->where('thread_id', $this->thread->id)->where('type', 'repository')->first();
    $payload = json_decode($row->payload, true);
    unset($payload['cause']);
    DB::table('thread_events')->where('id', $row->id)->update(['payload' => json_encode($payload)]);

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');

    expect(collect(($this->cards)())->last()['state'])->toBe('no_access');
});

it('does not continue a closed thread once the repository is connected', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    ($this->denied)();
    $this->thread->forceFill(['status' => ThreadStatus::Closed])->save();

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');

    expect(collect(($this->cards)())->last()['state'])->toBe('no_access');
});

it('keeps the steps of the request the continuing turn carries on', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    finishRecapTurn($this->thread, recapAsk($this->thread, $this->priya, 'Read the docs'), 'I need acme/docs.');
    ($this->denied)();
    $steps = [['title' => 'Read the docs', 'state' => 'active']];
    $this->thread->forceFill(['steps' => $steps])->save();

    app(RepositoryConnection::class)->continueThread($this->thread, 'acme/docs');

    expect($this->thread->fresh()->steps)->toBe($steps);
});

it('does not speak for a last requester who can no longer open the thread', function () {
    Repository::factory()->create(['slug' => 'acme/docs']);
    $sam = User::factory()->create(['name' => 'Sam Reed']);
    finishRecapTurn($this->thread, recapAsk($this->thread, $sam, 'Read the docs'), 'I need acme/docs.');
    ($this->denied)();
    $this->thread->forceFill(['visibility' => 'private'])->save();

    app(RepositoryConnection::class)->continueThread($this->thread->refresh(), 'acme/docs');

    $turn = TaskRun::query()->where('thread_id', $this->thread->id)->latest('id')->firstOrFail();
    expect(TurnRequester::of($turn)->user)->toBeNull();
});
