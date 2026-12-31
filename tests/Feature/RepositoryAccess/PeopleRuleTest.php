<?php

use App\Channels\GitHub\AppService;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryEntry;
use App\Enums\RepositoryPermission;
use App\Enums\ThreadVisibility;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadShare;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Repositories\RepositoryPeople;
use App\Services\Threads\ThreadAccess;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    askGitHubWhoOpensRepositories();
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->withGitHub(102, 'priya')->create();
    $this->admin = User::factory()->admin()->withGitHub(103, 'admin')->create();
    $this->unlinked = User::factory()->create();
    $this->notes = Repository::factory()->create(['slug' => 'acme/janes-notes', 'github_full_name' => 'acme/janes-notes']);
    letOpen($this->notes, RepositoryPermission::Admin, $this->jane);
});

/** Both answers of the thread rule, which must always agree: the one for a single thread and the one inside queries. */
function accessSeesThread(User $user, Thread $thread): bool
{
    $access = app(ThreadAccess::class);
    $one = $access->canSee($user, $thread);
    $listed = $access->scopeVisibleTo(Thread::withoutGlobalScopes(), $user)->whereKey($thread->id)->exists();
    $named = $access->peopleWhoCanSee($thread)->whereKey($user->id)->exists();

    expect($listed)->toBe($one)->and($named)->toBe($one);

    return $one;
}

test('only people with access on GitHub see a repository, administrators of Yak included', function () {
    expect($this->actingAs($this->jane)->get('/repos')->inertiaProps('repositories'))->toHaveCount(1)
        ->and($this->actingAs($this->priya)->get('/repos')->inertiaProps('repositories'))->toBe([])
        ->and($this->actingAs($this->admin)->get('/repos')->inertiaProps('repositories'))->toBe([]);

    $this->actingAs($this->priya)->get('/repos/acme/janes-notes/edit')->assertNotFound();
    $this->actingAs($this->admin)->get('/repos/acme/janes-notes/edit')->assertNotFound();
});

test('a public repository is open to everyone who connected GitHub', function () {
    Repository::factory()->public()->create(['slug' => 'acme/docs']);
    $people = app(RepositoryPeople::class);

    expect($people->entry($this->priya, 'acme/docs'))->toBe(RepositoryEntry::Open)
        ->and($people->entry($this->unlinked, 'acme/docs'))->toBe(RepositoryEntry::GitHubNotConnected);
});

test('the answer says what stands in the way', function () {
    $people = app(RepositoryPeople::class);
    Repository::factory()->create(['slug' => 'acme/unread']);

    expect($people->entry($this->jane, 'acme/janes-notes'))->toBe(RepositoryEntry::Open)
        ->and($people->entry(null, 'acme/janes-notes'))->toBe(RepositoryEntry::NoAccount)
        ->and($people->entry($this->unlinked, 'acme/janes-notes'))->toBe(RepositoryEntry::GitHubNotConnected)
        ->and($people->entry($this->priya, 'acme/janes-notes'))->toBe(RepositoryEntry::Closed)
        ->and($people->entry($this->priya, 'acme/never-heard-of'))->toBe(RepositoryEntry::Closed)
        ->and($people->entry($this->priya, 'acme/unread'))->toBe(RepositoryEntry::NotReadYet)
        ->and($people->entryForAll([$this->jane, $this->priya], 'acme/janes-notes'))->toBe(RepositoryEntry::Closed);
});

test('a read older than a day opens nothing', function () {
    $this->notes->update(['people_read_at' => now()->subHours(RepositoryPeople::VALID_HOURS)->subMinute()]);

    expect(app(RepositoryPeople::class)->canSee($this->jane, $this->notes))->toBeFalse();
});

test('a thread follows its repositories, whoever shares it', function () {
    $team = Thread::factory()->create(['repo' => 'acme/janes-notes', 'visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->jane->id]);
    $shared = Thread::factory()->create(['repo' => 'acme/janes-notes', 'visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->jane->id]);
    ThreadShare::factory()->create(['thread_id' => $shared->id, 'user_id' => $this->priya->id]);
    $workspace = Thread::factory()->create(['repo' => Repository::WORKSPACE_SLUG, 'visibility' => ThreadVisibility::Team]);

    expect(accessSeesThread($this->jane, $team))->toBeTrue()
        ->and(accessSeesThread($this->priya, $team))->toBeFalse()
        ->and(accessSeesThread($this->admin, $team))->toBeFalse()
        ->and(accessSeesThread($this->priya, $shared))->toBeFalse()
        ->and(accessSeesThread($this->unlinked, $workspace))->toBeTrue();

    letOpen($this->notes, RepositoryPermission::Read, $this->priya);

    expect(accessSeesThread($this->priya, $team))->toBeTrue()->and(accessSeesThread($this->priya, $shared))->toBeTrue();
});

test('one hidden repository hides the whole family of threads', function () {
    $open = Repository::factory()->create(['slug' => 'acme/api']);
    letOpen($open, RepositoryPermission::Write, $this->jane, $this->priya);
    $root = Thread::factory()->create(['repo' => 'acme/api', 'owner_user_id' => $this->jane->id]);
    $child = Thread::factory()->child($root)->create(['repo' => 'acme/api']);

    expect(accessSeesThread($this->priya, $root))->toBeTrue()->and(accessSeesThread($this->priya, $child))->toBeTrue();

    ThreadRepository::factory()->context()->create(['thread_id' => $child->id, 'repo' => 'acme/janes-notes']);

    expect(accessSeesThread($this->priya, $root))->toBeFalse()
        ->and(accessSeesThread($this->priya, $child))->toBeFalse()
        ->and(accessSeesThread($this->jane, $root))->toBeTrue();
});

test('one page looks for the hidden families once, however many of its queries leave them out', function () {
    Thread::factory()->create(['repo' => 'acme/janes-notes', 'owner_user_id' => $this->jane->id]);
    $this->actingAs($this->priya);
    $searches = 0;
    DB::listen(function (QueryExecuted $query) use (&$searches): void {
        $searches += str_contains($query->sql, 'repository_root') ? 1 : 0;
    });

    foreach (range(1, 3) as $ignored) {
        expect(Thread::query()->count())->toBe(0)->and(YakTask::query()->count())->toBe(0);
    }

    expect($searches)->toBe(1);
});

/** The changes load the row again: a model that was just created always counts as changed. */
test('a change of a thread counts at once for a person whose hidden families were already looked up', function (Closure $change, bool $seesBefore) {
    $open = Repository::factory()->create(['slug' => 'acme/api']);
    letOpen($open, RepositoryPermission::Write, $this->jane, $this->priya);
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'owner_user_id' => $this->jane->id]);
    $changes = $change($thread, $this->priya);
    expect(accessSeesThread($this->priya, $thread))->toBe($seesBefore);

    $changes();

    expect(accessSeesThread($this->priya, $thread->refresh()))->toBe(! $seesBefore);
})->with([
    'another repository' => [fn (Thread $thread): Closure => fn () => $thread->fresh()->update(['repo' => 'acme/janes-notes']), true],
    'a sub-thread with a hidden repository' => [function (Thread $thread): Closure {
        $hidden = Thread::factory()->create(['repo' => 'acme/janes-notes', 'owner_user_id' => $thread->owner_user_id]);

        return fn () => $hidden->fresh()->forceFill(['root_thread_id' => $thread->id])->save();
    }, true],
    'another owner' => [function (Thread $thread, User $priya): Closure {
        $thread->update(['repo' => 'acme/gone']);

        return fn () => $thread->fresh()->forceFill(['owner_user_id' => $priya->id])->save();
    }, false],
    'an extra repository that is removed' => [function (Thread $thread): Closure {
        $extra = ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/janes-notes']);

        return fn () => $extra->delete();
    }, false],
    'an extra repository that becomes another one' => [function (Thread $thread): Closure {
        $extra = ThreadRepository::factory()->context()->create(['thread_id' => $thread->id, 'repo' => 'acme/janes-notes']);

        return fn () => $extra->fresh()->update(['repo' => 'acme/api']);
    }, false],
]);

test('a new thread in a hidden repository is hidden at once', function () {
    $this->actingAs($this->priya);
    expect(Thread::query()->count())->toBe(0);

    Thread::factory()->create(['repo' => 'acme/janes-notes', 'owner_user_id' => $this->jane->id]);

    expect(Thread::query()->count())->toBe(0);
});

test('the threads of a repository that Yak no longer has stay with their owner', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/gone', 'visibility' => ThreadVisibility::Team, 'owner_user_id' => $this->jane->id]);

    expect(accessSeesThread($this->jane, $thread))->toBeTrue()->and(accessSeesThread($this->priya, $thread))->toBeFalse();
});

test('tasks follow their thread, and alone their repository', function () {
    $thread = Thread::factory()->create(['repo' => 'acme/janes-notes', 'owner_user_id' => $this->jane->id]);
    YakTask::factory()->create(['repo' => 'acme/janes-notes', 'thread_id' => $thread->id]);
    YakTask::factory()->create(['repo' => 'acme/janes-notes', 'thread_id' => null]);

    $this->actingAs($this->jane);
    expect(YakTask::query()->count())->toBe(2);
    $this->actingAs($this->priya);
    expect(YakTask::query()->count())->toBe(0);
});

test('only administrators of the repository, and of Yak when they can open it, manage it', function () {
    $people = app(RepositoryPeople::class);
    letOpen($this->notes, RepositoryPermission::Write, $this->priya);

    expect($people->canAdminister($this->jane, $this->notes))->toBeTrue()
        ->and($people->canAdminister($this->priya, $this->notes))->toBeFalse()
        ->and($people->canAdminister($this->admin, $this->notes))->toBeFalse();

    letOpen($this->notes, RepositoryPermission::Read, $this->admin);

    expect($people->canAdminister($this->admin, $this->notes))->toBeTrue();
});

test('the sync stores who can open the repository and forgets who no longer can', function () {
    config(['yak.channels.github.installation_id' => 42]);
    $this->mock(AppService::class)->shouldReceive('repositoryCollaborators')->with(42, 'acme/janes-notes')->andReturn([102 => RepositoryPermission::Read]);
    askGitHubWhoOpensRepositories();

    SyncRepositoryPeopleJob::dispatchSync($this->notes->id);

    expect(RepositoryPerson::query()->pluck('permission', 'github_id')->all())->toBe([102 => RepositoryPermission::Read])
        ->and(app(RepositoryPeople::class)->canSee($this->jane, $this->notes))->toBeFalse()
        ->and(app(RepositoryPeople::class)->canSee($this->priya, $this->notes))->toBeTrue();
});

test('a failed or empty answer keeps the last read', function (Closure $answer) {
    config(['yak.channels.github.installation_id' => 42]);
    $answer($this->mock(AppService::class)->shouldReceive('repositoryCollaborators'));
    askGitHubWhoOpensRepositories();

    SyncRepositoryPeopleJob::dispatchSync($this->notes->id);

    expect(app(RepositoryPeople::class)->canSee($this->jane, $this->notes))->toBeTrue();
})->with([
    'failed' => [fn ($call) => $call->andThrow(new RuntimeException('GitHub is away'))],
    'empty' => [fn ($call) => $call->andReturn([])],
]);

test('GitHub pages of collaborators are read to the end', function () {
    Http::preventStrayRequests();
    $person = fn (int $id, array $permissions): array => ['id' => $id, 'login' => "person-{$id}", 'permissions' => $permissions];
    Http::fake([
        'api.github.com/app/installations/*' => Http::response(['token' => 'token', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/api/collaborators*' => fn (Request $request) => Http::response((int) $request['page'] === 1
            ? array_map(fn (int $id): array => $person($id, ['pull' => true]), range(1, 100))
            : [$person(101, ['pull' => true, 'push' => true]), $person(102, ['pull' => true, 'push' => true, 'admin' => true]), $person(103, ['pull' => false])]),
    ]);
    GitHubInstallationToken::factory()->create(['installation_id' => 42, 'expires_at' => now()->addHour()]);

    $people = app(AppService::class)->repositoryCollaborators(42, 'acme/api');

    expect($people)->toHaveCount(102)
        ->and($people[1])->toBe(RepositoryPermission::Read)
        ->and($people[101])->toBe(RepositoryPermission::Write)
        ->and($people[102])->toBe(RepositoryPermission::Admin);
});

test('somebody who connects GitHub sees their repositories at once', function () {
    RepositoryPerson::factory()->create(['repository_id' => $this->notes->id, 'github_id' => 777]);
    expect(app(RepositoryPeople::class)->canSee($this->unlinked, $this->notes))->toBeFalse();

    $this->unlinked->forceFill(['github_id' => 777])->save();

    expect(app(RepositoryPeople::class)->canSee($this->unlinked, $this->notes))->toBeTrue();
});

test('an unknown visibility is not public', function () {
    $this->notes->update(['github_visibility' => null]);

    expect(app(RepositoryPeople::class)->canSee($this->priya, $this->notes))->toBeFalse();
    $this->notes->update(['github_visibility' => GitHubVisibility::Public]);
    expect(app(RepositoryPeople::class)->canSee($this->priya, $this->notes))->toBeTrue();
});
