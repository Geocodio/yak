<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\TaskMode;
use App\Enums\TaskRunKind;
use App\Enums\UsageWindow;
use App\Http\Resources\ClaudeAccountRoutesData;
use App\Jobs\Repositories\RerunPullRequestReviewJob;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountRoute;
use App\Models\ClaudeAccountUsageSample;
use App\Models\PrReview;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\User;
use App\Models\UserRepositorySetting;
use App\Models\YakTask;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['name' => 'Jane Cooper']);
    $this->member = User::factory()->create();
    $this->shared = ClaudeAccount::factory()->system()->default()->create(['validated_at' => now(), 'name' => 'Yak Acme']);
    $this->personal = ClaudeAccount::factory()->for($this->admin, 'owner')->create(['validated_at' => now(), 'name' => 'Personal']);
    Repository::factory()->create(['slug' => 'acme/web']);
    Repository::factory()->create(['slug' => 'acme/app']);
    $this->actingAs($this->admin);
    $this->route = fn (string $repo, string $work, ?int $accountId) => $this->put(route('settings.claude-accounts.routes.update'), ['routes' => [['repo' => $repo, 'work' => $work, 'claude_account_id' => $accountId]]]);
});

function reviewStoppedOnAccount(ClaudeAccount $account, int $number, string $reason = 'usage_limit', array $run = []): YakTask
{
    $url = "https://github.com/acme/web/pull/{$number}";
    $review = YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/web', 'external_id' => $url, 'context' => json_encode(['pr_number' => $number])]);
    TaskRun::factory()->create(['yak_task_id' => $review->id, 'claude_account_id' => $account->id, 'kind' => TaskRunKind::ReviewDeep, 'error_subtype' => $reason, ...$run]);

    return $review;
}

it('lets an admin route team work to their own account and take the route back', function () {
    ($this->route)('acme/web', 'reviews', $this->personal->id)->assertSessionHasNoErrors();

    $cells = collect(ClaudeAccountRoutesData::for($this->admin)['repositories'])->keyBy('slug')->map->cells;
    expect($cells['acme/web']['reviews'])->toBe(['accountId' => $this->personal->id, 'routeId' => $this->personal->id])
        ->and($cells['acme/web']['setup'])->toBe(['accountId' => $this->shared->id, 'routeId' => null])
        ->and($cells['acme/app']['reviews'])->toBe(['accountId' => $this->shared->id, 'routeId' => null]);

    ($this->route)('acme/web', 'reviews', null);
    expect(ClaudeAccountRoute::query()->count())->toBe(0);
});

it('refuses team work from a member and the account of another person from everyone', function () {
    $theirs = ClaudeAccount::factory()->for($this->member, 'owner')->create(['validated_at' => now()]);
    ($this->route)('*', 'reviews', $theirs->id)->assertSessionHasErrors('routes.0.claude_account_id');
    ($this->route)('acme/web', 'threads', $theirs->id)->assertSessionHasErrors('routes.0.claude_account_id');

    $this->actingAs($this->member);
    ($this->route)('*', 'reviews', $theirs->id)->assertForbidden();
    $this->put(route('settings.claude-accounts.routes.update'), ['routes' => [
        ['repo' => 'acme/web', 'work' => 'threads', 'claude_account_id' => $theirs->id],
        ['repo' => 'acme/web', 'work' => 'setup', 'claude_account_id' => $theirs->id],
    ]])->assertForbidden();
    expect(ClaudeAccountRoute::query()->count())->toBe(0)->and(UserRepositorySetting::query()->count())->toBe(0);
});

it('refuses a route with an unknown repository or work, or an account that cannot run it', function () {
    ($this->route)('acme/missing', 'reviews', $this->shared->id)->assertSessionHasErrors('routes.0.repo');
    ($this->route)('acme/web', 'lunch', $this->shared->id)->assertSessionHasErrors('routes.0.work');
    $unchecked = ClaudeAccount::factory()->system()->create(['validated_at' => null]);
    ($this->route)('acme/web', 'reviews', $unchecked->id)->assertSessionHasErrors('routes.0.claude_account_id');
    $this->personal->update(['status' => 'invalid']);
    ($this->route)('acme/web', 'reviews', $this->personal->id)->assertSessionHasErrors('routes.0.claude_account_id');
    $this->put(route('settings.claude-accounts.routes.update'), ['routes' => [['repo' => 'acme/web', 'work' => 'reviews']]])->assertSessionHasErrors('routes.0.claude_account_id');
    $this->put(route('settings.claude-accounts.routes.update'), ['routes' => []])->assertSessionHasErrors('routes');

    expect(ClaudeAccountRoute::query()->count())->toBe(0);
});

it('saves the thread choice of each person as their own setting and keeps the model they chose', function () {
    $this->actingAs($this->member);
    $mine = ClaudeAccount::factory()->for($this->member, 'owner')->create(['validated_at' => now()]);
    UserRepositorySetting::factory()->create(['user_id' => $this->member->id, 'repo' => 'acme/web', 'claude_account_id' => $this->shared->id, 'model' => 'opus']);

    ($this->route)('acme/web', 'threads', $mine->id);
    ($this->route)('*', 'threads', $mine->id);
    $setting = UserRepositorySetting::query()->sole();
    expect($setting->claude_account_id)->toBe($mine->id)->and($setting->model)->toBe('opus')->and($mine->fresh()->is_default)->toBeTrue();

    ($this->route)('acme/web', 'threads', null);
    ($this->route)('*', 'threads', $this->shared->id);
    expect($setting->fresh()->claude_account_id)->toBeNull()
        ->and($setting->fresh()->model)->toBe('opus')
        ->and($mine->fresh()->is_default)->toBeFalse()
        ->and($this->shared->fresh()->is_default)->toBeTrue();

    // A setting that holds nothing else goes away.
    ($this->route)('acme/app', 'threads', $mine->id);
    ($this->route)('acme/app', 'threads', null);
    expect(UserRepositorySetting::query()->where('repo', 'acme/app')->count())->toBe(0);
});

it('takes only the default shared account or an own one for the threads of all repositories', function () {
    $this->personal->markDefaultFor($this->admin);
    $other = ClaudeAccount::factory()->system()->create(['validated_at' => now()]);

    ($this->route)('*', 'threads', $other->id)->assertSessionHasErrors('routes.0.claude_account_id');
    expect($this->personal->fresh()->is_default)->toBeTrue();

    ($this->route)('acme/web', 'threads', $other->id)->assertSessionHasNoErrors();
    ($this->route)('*', 'observations', $other->id)->assertSessionHasNoErrors();
    ($this->route)('*', 'threads', $this->shared->id)->assertSessionHasNoErrors();

    expect(ClaudeAccountRoutesData::for($this->admin)['defaults']['threads'])->toBe(['accountId' => $this->shared->id, 'routeId' => null]);
});

it('shows a teammate only whose account runs the work', function () {
    ($this->route)('acme/web', 'reviews', $this->personal->id);
    reviewStoppedOnAccount($this->personal, 4);
    $this->personal->update(['usage_limit_resets_at' => now()->addDay()]);

    $grid = ClaudeAccountRoutesData::for($this->member);
    $account = collect($grid['accounts'])->firstWhere('id', $this->personal->id);

    expect($account)->toMatchArray(['name' => "Jane's account", 'isMine' => false, 'canManage' => false, 'usable' => true, 'weekly' => null, 'stop' => null, 'standIn' => null, 'stoppedReviews' => [], 'waitingThreads' => 0])
        ->and(json_encode($grid))->not->toContain('Personal')
        ->and($grid['canRouteTeamWork'])->toBeFalse()
        ->and($grid['sharedAccountId'])->toBe($this->shared->id)
        ->and($grid['fallbackAccountId'])->toBeNull();
});

it('names the teammate whose account covers the shared one, and nothing more', function () {
    $cover = ClaudeAccount::factory()->for($this->admin, 'owner')->create(['validated_at' => now(), 'name' => 'Cover']);
    $this->shared->forceFill(['covered_by_account_id' => $cover->id, 'covered_until' => now()->addHour()])->save();

    $accounts = collect(ClaudeAccountRoutesData::for($this->member)['accounts'])->keyBy('id');

    expect($accounts[$this->shared->id]['standIn'])->toBe(['accountId' => $cover->id, 'until' => now()->addHour()->toIso8601String()])
        ->and($accounts[$cover->id])->toMatchArray(['name' => "Jane's account", 'weekly' => null, 'fiveHour' => null]);
});

it('totals the last week of team work per repository, the busiest first', function () {
    $run = fn (array $state) => TaskRun::factory()->create(['cost_usd' => 4, 'recorded_cost_usd' => 0, 'repo' => 'acme/web', ...$state]);
    $run(['kind' => TaskRunKind::Review]);
    $run(['kind' => TaskRunKind::ReviewDeep]);
    $run(['kind' => TaskRunKind::Setup]);
    $run(['kind' => TaskRunKind::Initial, 'source' => 'sentry']);
    $run(['kind' => TaskRunKind::Initial, 'source' => 'dashboard']);
    $run(['kind' => TaskRunKind::Review, 'started_at' => now()->subDays(9)]);

    $repositories = ClaudeAccountRoutesData::for($this->admin)['repositories'];

    expect(array_column($repositories, 'slug'))->toBe(['acme/web', 'acme/app'])
        ->and($repositories[0]['costs'])->toBe(['reviews' => 8.0, 'observations' => 4.0, 'setup' => 4.0])
        ->and($repositories[1]['costs'])->toBe(['reviews' => 0.0, 'observations' => 0.0, 'setup' => 0.0]);
});

it('hides the cost of work on the own account of a person from everyone else', function () {
    $run = fn (ClaudeAccount $account, float $cost, TaskRunKind $kind) => TaskRun::factory()->create(['claude_account_id' => $account->id, 'cost_usd' => $cost, 'recorded_cost_usd' => 0, 'repo' => 'acme/web', 'kind' => $kind]);
    $run($this->personal, 4, TaskRunKind::Review);
    $run($this->shared, 1, TaskRunKind::Review);
    $run($this->shared, 2, TaskRunKind::Setup);
    $costs = fn (User $viewer): array => collect(ClaudeAccountRoutesData::for($viewer)['repositories'])->firstWhere('slug', 'acme/web')['costs'];

    expect($costs($this->admin))->toBe(['reviews' => 5.0, 'observations' => 0.0, 'setup' => 2.0])
        ->and($costs($this->member))->toBe(['reviews' => 1.0, 'observations' => 0.0, 'setup' => 2.0]);

    // The account that ran the work counts, wherever the work is routed now.
    ($this->route)('acme/web', 'reviews', $this->personal->id);
    expect($costs($this->member)['reviews'])->toBe(1.0);
});

it('names the weekly limit also when it resets within five hours', function () {
    ClaudeAccountUsageSample::factory()->for($this->personal)->create(['window' => UsageWindow::SevenDay, 'utilisation' => 1.0, 'resets_at' => now()->addHours(3)]);
    $window = fn () => collect(ClaudeAccountRoutesData::for($this->admin)['accounts'])->firstWhere('id', $this->personal->id)['stop']['window'];
    expect($window())->toBe('seven_day');

    $this->personal->update(['usage_limit_resets_at' => now()->addHour()]);
    expect($window())->toBe('five_hour');

    $this->personal->update(['usage_limit_resets_at' => now()->addHours(6)]);
    expect($window())->toBe('seven_day');

    $this->personal->update(['status' => 'invalid']);
    expect(collect(ClaudeAccountRoutesData::for($this->admin)['accounts'])->firstWhere('id', $this->personal->id))
        ->toMatchArray(['usable' => false, 'stop' => ['reason' => 'secret', 'window' => null, 'resetsAt' => null]]);
});

it('lets the shared account stand in until the limit resets, only when the owner asks', function () {
    $this->post(route('settings.claude-accounts.stand-in.store', $this->personal))->assertStatus(409);
    $this->personal->update(['usage_limit_resets_at' => now()->addDay()]);
    $this->actingAs($this->member)->post(route('settings.claude-accounts.stand-in.store', $this->personal))->assertForbidden();
    expect($this->personal->fresh()->standIn()->id)->toBe($this->personal->id);

    $this->actingAs($this->admin)->post(route('settings.claude-accounts.stand-in.store', $this->personal))->assertRedirect();
    expect($this->personal->fresh()->standIn()->id)->toBe($this->shared->id)
        ->and($this->personal->fresh()->covered_until->toDateTimeString())->toBe(now()->addDay()->toDateTimeString());

    $this->actingAs($this->member)->delete(route('settings.claude-accounts.stand-in.destroy', $this->personal))->assertForbidden();
    expect($this->personal->fresh()->standIn()->id)->toBe($this->shared->id);

    $this->actingAs($this->admin)->delete(route('settings.claude-accounts.stand-in.destroy', $this->personal))->assertRedirect();
    expect($this->personal->fresh()->standIn()->id)->toBe($this->personal->id);
});

it('does not let a shared account at its own limit stand in', function () {
    $this->personal->update(['usage_limit_resets_at' => now()->addDay()]);
    $this->shared->update(['usage_limit_resets_at' => now()->addHour()]);

    $this->post(route('settings.claude-accounts.stand-in.store', $this->personal))->assertStatus(409);
    expect($this->personal->fresh()->covered_by_account_id)->toBeNull();
});

it('runs the stopped reviews again only when asked, and skips the ones that ran or closed since', function () {
    Queue::fake();
    reviewStoppedOnAccount($this->personal, 3, 'auth_failed');
    reviewStoppedOnAccount($this->personal, 4);
    reviewStoppedOnAccount($this->personal, 5);
    YakTask::factory()->create(['mode' => TaskMode::Review, 'repo' => 'acme/web', 'external_id' => 'https://github.com/acme/web/pull/5']);
    reviewStoppedOnAccount($this->personal, 6);
    PrReview::factory()->create(['pr_url' => 'https://github.com/acme/web/pull/6', 'pr_merged_at' => now()]);
    reviewStoppedOnAccount($this->shared, 7);
    reviewStoppedOnAccount($this->personal, 8);
    YakTask::query()->where('external_id', 'https://github.com/acme/web/pull/8')->update(['pr_url' => 'https://github.com/acme/web/pull/8']);
    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/web/pull/8', merged: true);
    TaskRun::factory()->create(['yak_task_id' => reviewStoppedOnAccount($this->personal, 9)->id, 'claude_account_id' => $this->personal->id, 'kind' => TaskRunKind::ReviewDeep]);
    reviewStoppedOnAccount($this->personal, 10, run: ['started_at' => now()->subDays(9)]);

    expect(collect(ClaudeAccountRoutesData::for($this->admin)['accounts'])->firstWhere('id', $this->personal->id)['stoppedReviews'])
        ->toBe([['repo' => 'acme/web', 'number' => 3], ['repo' => 'acme/web', 'number' => 4]]);
    Queue::assertNothingPushed();

    $this->actingAs($this->member)->post(route('settings.claude-accounts.stopped-reviews.run', $this->personal))->assertForbidden();
    Queue::assertNothingPushed();
    $this->actingAs($this->admin)->post(route('settings.claude-accounts.stopped-reviews.run', $this->personal))->assertRedirect();
    Queue::assertPushed(RerunPullRequestReviewJob::class, 2);
    Queue::assertPushed(RerunPullRequestReviewJob::class, fn (RerunPullRequestReviewJob $job): bool => $job->number === 4);

    Queue::fake();
    Repository::query()->where('slug', 'acme/web')->update(['is_active' => false]);
    $this->post(route('settings.claude-accounts.stopped-reviews.run', $this->personal))->assertRedirect();
    Queue::assertNothingPushed();
});

it('copies the accounts of unattended work into routes, except the ones that do not work', function () {
    Repository::query()->where('slug', 'acme/web')->update(['unattended_claude_account_id' => $this->shared->id]);
    Repository::query()->where('slug', 'acme/app')->update(['unattended_claude_account_id' => ClaudeAccount::factory()->system()->invalid()->create()->id]);
    Repository::factory()->create(['unattended_claude_account_id' => ClaudeAccount::factory()->system()->create(['expires_at' => now()->subDay()])->id]);
    $migration = require database_path('migrations/2027_01_01_000009_create_claude_account_routes_table.php');
    $migration->down();
    $migration->up();

    expect(ClaudeAccountRoute::query()->orderBy('work')->get()->map(fn (ClaudeAccountRoute $route): string => "{$route->repo} {$route->work->value} {$route->claude_account_id}")->all())
        ->toBe(["acme/web observations {$this->shared->id}", "acme/web reviews {$this->shared->id}", "acme/web setup {$this->shared->id}"]);
});

it('gives the repository settings the routes of that repository alone and drops them with the repository', function () {
    ($this->route)('acme/web', 'setup', $this->personal->id);
    ($this->route)('*', 'setup', $this->personal->id);
    $repository = Repository::query()->where('slug', 'acme/web')->sole();

    $this->get(route('repos.settings.show', ['repository' => $repository, 'section' => 'accounts']))
        ->assertInertia(fn (Assert $page) => $page
            ->has('claudeAccounts.routing.repositories', 1)
            ->where('claudeAccounts.routing.repositories.0.cells.setup.routeId', $this->personal->id));

    $repository->delete();

    expect(ClaudeAccountRoute::query()->pluck('repo')->all())->toBe(['*']);
});
