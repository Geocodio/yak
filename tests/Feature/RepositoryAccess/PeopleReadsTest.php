<?php

use App\Channels\GitHub\AppService;
use App\Enums\AutomationRunState;
use App\Enums\GitHubVisibility;
use App\Enums\RepositoryMode;
use App\Enums\RepositoryPermission;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Models\ActionRun;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Repository;
use App\Models\RepositoryPerson;
use App\Models\Thread;
use App\Models\User;
use App\Services\Repositories\RepositoryPeople;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
 * When Yak reads from GitHub who can open a repository, and what a person sees until it did.
 */
beforeEach(function (): void {
    config(['yak.channels.github.installation_id' => 42]);
    $this->jane = User::factory()->withGitHub(101, 'jane')->create();
    $this->priya = User::factory()->withGitHub(102, 'priya')->create();
    $this->api = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'git_url' => 'https://github.com/acme/api.git', 'people_read_at' => null]);
    $this->peopleOfApi = fn (): array => RepositoryPerson::query()->where('repository_id', $this->api->id)->orderBy('github_id')->pluck('github_id')->all();
    // Jane is a collaborator. Everybody in $members may read an internal repository without being one.
    $this->gitHub = function (array $members = [], ?Closure $whileReading = null) {
        $github = $this->mock(AppService::class);
        $github->shouldReceive('repositoryCollaborators')->andReturn([101 => RepositoryPermission::Admin]);
        $github->shouldReceive('collaboratorPermission')->andReturnUsing(function (int $installation, string $repository, string $login) use ($members, $whileReading): ?array {
            $whileReading === null ? null : $whileReading();
            $id = User::query()->where('github_login', $login)->value('github_id');

            return in_array($login, $members, true) ? ['user' => ['id' => $id, 'permissions' => ['pull' => true]]] : null;
        });
        askGitHubWhoOpensRepositories();

        return $github;
    };
    $this->stateOf = fn (User $viewer): ?string => $this->actingAs($viewer)->get('/repos')->inertiaProps('repositoryAccess.state');
});

test('"Check again" reads every repository, and looks the person who asks up in an internal one', function () {
    ($this->gitHub)();
    $this->api->update(['github_visibility' => GitHubVisibility::Internal]);
    app(RepositoryPeople::class)->sync($this->api->fresh());
    expect(($this->peopleOfApi)())->toBe([101])->and(($this->stateOf)($this->priya))->toBe('ready');

    // The members were read a moment ago, so only a look at this person finds the access that they just got.
    ($this->gitHub)(['priya']);
    $other = Repository::factory()->create(['slug' => 'acme/other', 'github_full_name' => 'acme/other', 'people_read_at' => null]);

    $this->actingAs($this->priya)->post(route('repository-access.check'))->assertRedirect();

    expect(ActionRun::query()->sole()->status)->toBe('done')
        ->and(app(RepositoryPeople::class)->canSee($this->priya, $this->api))->toBeTrue()
        ->and(Repository::query()->withoutVisibilityScope()->whereKey($other->id)->value('people_read_at'))->not->toBeNull();
});

test('the repository picker answers a repository that the person cannot open like an unknown one', function () {
    askGitHubWhoOpensRepositories();
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    $answer = fn (User $viewer, string $repo): array => $this->actingAs($viewer)->getJson(route('threads.repository-access', ['repo' => $repo]))->assertOk()->json();
    Queue::fake();

    expect($answer($this->jane, 'acme/api')['state'])->toBe('loading')
        ->and($answer($this->priya, 'acme/api'))->toBe(['allowed' => false, 'reason' => 'Install the Yak GitHub app on acme/api, or ask an admin.', 'state' => 'ready']);
});

test('"Check again" says so when GitHub does not answer', function () {
    $this->mock(AppService::class)->shouldReceive('repositoryCollaborators')->andThrow(new RuntimeException('GitHub is away'));
    askGitHubWhoOpensRepositories();

    $this->actingAs($this->priya)->post(route('repository-access.check'))->assertRedirect();

    expect(ActionRun::query()->sole())->status->toBe('failed')->message->toBe('GitHub does not answer. Try again in a moment.');
});

test('the page says what a person without repositories waits for', function () {
    ($this->gitHub)();
    expect(($this->stateOf)($this->priya))->toBe('reading')
        ->and(($this->stateOf)(User::factory()->create()))->toBe('not_connected');

    Cache::put(RepositoryPeople::FAILED_KEY, true, 600);
    expect(($this->stateOf)($this->priya))->toBe('unreachable');

    $this->api->update(['people_read_at' => now()->subMinutes(RepositoryPeople::LATE_MINUTES)->subMinute()]);
    expect(($this->stateOf)($this->priya))->toBe('late');

    $this->api->update(['people_read_at' => now()->subHours(RepositoryPeople::VALID_HOURS)->subMinute()]);
    expect(($this->stateOf)($this->priya))->toBe('unreachable');

    $this->api->update(['people_read_at' => now()]);
    expect(($this->stateOf)($this->priya))->toBe('ready');
});

test('somebody who connects GitHub while the members are read keeps what they can open', function () {
    $this->api->update(['github_visibility' => GitHubVisibility::Internal]);
    ($this->gitHub)([], fn () => RepositoryPerson::query()->firstOrCreate(['repository_id' => $this->api->id, 'github_id' => 777], ['permission' => RepositoryPermission::Read]));

    app(RepositoryPeople::class)->sync($this->api->fresh());
    app(RepositoryPeople::class)->sync($this->api->fresh());

    expect(($this->peopleOfApi)())->toBe([101, 777]);
});

test('an internal repository keeps its members when it gets another address', function () {
    ($this->gitHub)(['priya'])->shouldReceive('getRepositoryVisibility')->with(42, 'acme/renamed')->andReturn('internal');
    $this->api->update(['github_visibility' => GitHubVisibility::Internal]);
    app(RepositoryPeople::class)->sync($this->api->fresh());

    $this->api->fresh()->update(['github_full_name' => 'acme/renamed', 'git_url' => 'https://github.com/acme/renamed.git']);
    expect($this->api->fresh()->github_visibility)->toBeNull();
    app(RepositoryPeople::class)->sync($this->api->fresh());

    expect(($this->peopleOfApi)())->toBe([101, 102]);
});

test('every ten minutes and after each release, Yak reads all repositories again', function () {
    Queue::fake();
    $off = Repository::factory()->create(['is_active' => false]);
    $schedule = collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === 'repositories:sync-people');

    expect($schedule->expression)->toBe('*/10 * * * *');

    $schedule->run(app());
    $this->artisan('yak:resume')->assertSuccessful();

    Queue::assertPushed(SyncRepositoryPeopleJob::class, fn (SyncRepositoryPeopleJob $job): bool => $job->repositoryId === $off->id);
    // The jobs of the schedule still wait, so the release adds no second one.
    Queue::assertPushedTimes(SyncRepositoryPeopleJob::class, 2);
});

test('a release starts the first read of a repository', function () {
    Queue::fake();

    $this->artisan('yak:resume')->assertSuccessful();

    Queue::assertPushed(SyncRepositoryPeopleJob::class, fn (SyncRepositoryPeopleJob $job): bool => $job->repositoryId === $this->api->id);
});

test('the list of automations reads the repositories of all its threads at once', function () {
    ($this->gitHub)();
    letOpen($this->api, RepositoryPermission::Write, $this->jane);
    $automation = Automation::factory()->active()->time()->create(['created_by_user_id' => $this->jane->id, 'repository_mode' => RepositoryMode::All]);
    $addRuns = fn (int $count) => AutomationRun::factory()->count($count)->sequence(fn (): array => ['thread_id' => Thread::factory()->create(['repo' => 'acme/api'])->id])->create(['automation_id' => $automation->id, 'repository' => 'acme/api', 'state' => AutomationRunState::Quiet]);
    $queries = function (): int {
        app(RepositoryPeople::class)->forget();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $runs = $this->actingAs($this->jane)->get(route('automations.index'))->inertiaProps('automations.0.runs');
        DB::disableQueryLog();
        expect(array_column($runs, 'threadId'))->each->not->toBeNull();

        return count(DB::getQueryLog());
    };
    $addRuns(1);
    $queries();
    $few = $queries();
    $addRuns(8);

    expect($queries())->toBe($few);
});
