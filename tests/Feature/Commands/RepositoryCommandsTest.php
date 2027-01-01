<?php

use App\Jobs\SendPreviewRepairMessagesJob;
use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Models\PreviewRepair;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

/** @param  array<string, mixed>  $overrides */
function migrationFakes(array $overrides = []): void
{
    configureFakeGitHubApp();
    fakeYakFiles([]);
    Http::fake($overrides + gitHubTokenFake() + [
        'api.github.com/repos/acme/api/branches/main' => Http::response(['commit' => ['sha' => 'base', 'commit' => ['tree' => ['sha' => 'tree']]]]),
        'api.github.com/repos/acme/api/git/blobs' => Http::response(['sha' => 'blob'], 201),
        'api.github.com/repos/acme/api/git/trees' => Http::response(['sha' => 'tree2'], 201),
        'api.github.com/repos/acme/api/git/commits' => Http::response(['sha' => 'commit'], 201),
        'api.github.com/repos/acme/api/git/refs' => Http::response(['ref' => 'x'], 201),
        'api.github.com/repos/acme/api/git/refs/heads/*' => Http::response(['ref' => 'x']),
        'api.github.com/repos/acme/api/pulls?*' => Http::response([]),
        'api.github.com/repos/acme/api/pulls' => Http::response(['number' => 12, 'html_url' => 'https://github.com/acme/api/pull/12'], 201),
        'api.github.com/repos/acme/api/issues/12/labels' => Http::response([]),
        'api.github.com/repos/acme/api/compare/*' => Http::response([], 404),
    ]);
}

function repositoryToMigrate(array $attributes = []): Repository
{
    return Repository::factory()->create($attributes + ['slug' => 'api', 'github_full_name' => 'acme/api', 'default_branch' => 'main', 'is_active' => true]);
}

it('opens a migration pull request for each active repository it is asked for', function () {
    migrationFakes();
    repositoryToMigrate();
    repositoryToMigrate(['slug' => 'other', 'github_full_name' => 'acme/other']);
    repositoryToMigrate(['slug' => 'idle', 'github_full_name' => 'acme/idle', 'is_active' => false]);

    $this->artisan('yak:migrate-config', ['--repo' => 'api'])->expectsOutputToContain('https://github.com/acme/api/pull/12')->doesntExpectOutputToContain('(already open)')->assertExitCode(0);

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/pulls') && $request['title'] === 'Move Yak settings into .yak/' && $request['head'] === 'yak/config-migration');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'acme/other'));

    $this->artisan('yak:migrate-config', ['--repo' => 'idle'])->assertExitCode(0);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'acme/idle'));
});

it('lists the files on a dry run and writes nothing', function () {
    migrationFakes();
    repositoryToMigrate();

    $this->artisan('yak:migrate-config', ['--dry-run' => true])->expectsOutputToContain('.yak/config.yml')->assertExitCode(0);

    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'git/blobs'));
});

it('skips a repository that already has .yak/ files', function () {
    migrationFakes();
    repositoryToMigrate();
    fakeYakFiles(['config.yml' => "version: 1\n"]);

    $this->artisan('yak:migrate-config')->expectsOutputToContain('already has .yak/ files')->assertExitCode(0);

    Http::assertNothingSent();
});

it('goes on to the next repository when one fails, and exits 1', function (Closure $breakIt, string $message) {
    migrationFakes(['api.github.com/repos/acme/broken/*' => Http::response(['message' => 'nope'], 500)]);
    repositoryToMigrate(['slug' => 'broken', 'github_full_name' => 'acme/broken']);
    repositoryToMigrate();
    $breakIt();

    $this->artisan('yak:migrate-config')
        ->expectsOutputToContain($message)
        ->expectsOutputToContain('https://github.com/acme/api/pull/12')
        ->assertExitCode(1);
})->with([
    'GitHub rejects it' => [fn () => null, 'broken:'],
    'its files cannot be read' => [fn () => fakeUnreachableYakRead(['broken']), 'Could not read .yak/ for broken'],
]);

function identityFakes(): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/repos/acme/api' => Http::response(['id' => 111, 'full_name' => 'acme/api', 'clone_url' => 'https://github.com/acme/api.git']),
        // GitHub answers a request for an old name with the repository as it is now.
        'api.github.com/repos/acme/installer' => Http::response(['id' => 555, 'full_name' => 'acme/infrastructure', 'clone_url' => 'https://github.com/acme/infrastructure.git']),
        'api.github.com/repos/acme/gone' => Http::response([], 404),
    ]);
}

function namedRepository(string $name): Repository
{
    return Repository::factory()->create(['slug' => $name, 'github_full_name' => $name, 'git_url' => "https://github.com/{$name}.git", 'github_repo_id' => null]);
}

it('records the GitHub id of each repository and follows a rename, past one GitHub cannot resolve', function () {
    identityFakes();
    [$gone, $same, $renamed] = [namedRepository('acme/gone'), namedRepository('acme/api'), namedRepository('acme/installer')];

    $this->artisan('yak:sync-github-repo-identity')->expectsOutputToContain('updated 2 of 3 repositories (1 unreachable).')->assertSuccessful();

    expect($gone->refresh()->only('github_repo_id', 'github_full_name'))->toBe(['github_repo_id' => null, 'github_full_name' => 'acme/gone'])
        ->and($same->refresh()->only('github_repo_id', 'github_full_name'))->toBe(['github_repo_id' => 111, 'github_full_name' => 'acme/api'])
        ->and($renamed->refresh()->only('github_repo_id', 'github_full_name', 'git_url', 'slug'))->toBe([
            'github_repo_id' => 555, 'github_full_name' => 'acme/infrastructure', 'git_url' => 'https://github.com/acme/infrastructure.git', 'slug' => 'acme/installer',
        ]);
});

it('only reports a rename on a dry run', function () {
    identityFakes();
    $renamed = namedRepository('acme/installer');

    $this->artisan('yak:sync-github-repo-identity --dry-run')
        ->expectsOutputToContain('acme/installer → acme/infrastructure')
        ->expectsOutputToContain('would update 1 of 1')
        ->assertSuccessful();

    expect($renamed->refresh()->github_repo_id)->toBeNull()
        ->and($renamed->github_full_name)->toBe('acme/installer');
});

it('fails to sync identities without a GitHub installation', function () {
    config()->set('yak.channels.github.installation_id', 0);
    namedRepository('acme/api');

    $this->artisan('yak:sync-github-repo-identity')->assertFailed();

    Http::assertNothingSent();
});

it('queues one review sync for each open pull request that threads hold', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app']);
    ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'app']);
    ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'app']);
    ThreadRepository::factory()->withPullRequest(8, 'merged')->create(['repo' => 'app']);
    $isForSeven = fn (SyncPullRequestReviewThreadsJob $job): bool => $job->repoFullName === 'acme/app' && $job->prNumber === 7;

    $this->artisan('yak:sync-teammate-reviews')->expectsOutput('Queued 1 pull requests.')->assertSuccessful();
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 1);
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, $isForSeven);

    Queue::fake();
    (require database_path('migrations/2027_01_04_000003_sync_teammate_reviews_for_open_pull_requests.php'))->up();
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, $isForSeven);
});

function factsPullRequest(int $number, string $state = 'open'): ThreadRepository
{
    return ThreadRepository::factory()->for(Thread::factory()->create())->withPullRequest($number)->create(['repo' => 'acme-app', 'pull_request_state' => $state]);
}

/** @param  array<string, mixed>  $fakes */
function factsFakes(array $fakes): void
{
    configureFakeGitHubApp();
    config()->set('yak.channels.github.app_bot_login_override', 'yak-bot[bot]');
    Repository::factory()->create(['slug' => 'acme-app', 'github_full_name' => 'acme/app']);
    Http::fake(gitHubTokenFake() + $fakes + ['api.github.com/graphql' => Http::response([])]);
}

it('fills the review queue facts of open pull requests only', function () {
    $review = fn (string $login, string $state, string $commit): array => ['user' => ['login' => $login], 'state' => $state, 'commit_id' => $commit];
    factsFakes([
        'api.github.com/repos/acme/app/pulls/7/reviews*' => Http::response([
            $review('Alex', 'APPROVED', 'abc'),
            $review('Alex', 'COMMENTED', 'def'),
            $review('teammate', 'CHANGES_REQUESTED', 'def'),
            $review('yak-bot[bot]', 'APPROVED', 'abc'),
        ]),
        'api.github.com/repos/acme/app/pulls/7' => Http::response(['number' => 7, 'draft' => true, 'head' => ['sha' => 'abc'], 'created_at' => '2026-02-20T10:00:00Z', 'mergeable_state' => 'clean']),
    ]);
    $row = factsPullRequest(7);
    factsPullRequest(8, 'merged');
    ThreadRepository::factory()->for(Thread::factory()->create())->create(['repo' => 'acme-app', 'pull_request_state' => 'open']);

    $this->artisan('yak:refresh-pull-request-facts')->expectsOutputToContain('Refreshed 1, failed 0.')->assertSuccessful();

    $row->refresh();
    expect($row->pull_request_is_draft)->toBeTrue()
        ->and($row->pull_request_head_sha)->toBe('abc')
        ->and($row->pull_request_opened_at?->toIso8601String())->toBe('2026-02-20T10:00:00+00:00')
        ->and($row->pull_request_mergeable_state)->toBe('clean')
        ->and($row->pull_request_reviews)->toBe([
            'alex' => ['state' => 'approved', 'commitSha' => 'abc'],
            'teammate' => ['state' => 'changes_requested', 'commitSha' => 'def'],
        ]);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'pulls/8'));
});

it('goes on to the next pull request when one is gone or fails', function () {
    factsFakes([
        'api.github.com/repos/acme/app/pulls/6' => Http::response([], 404),
        'api.github.com/repos/acme/app/pulls/7*' => Http::response([], 500),
        'api.github.com/repos/acme/app/pulls/8/reviews*' => Http::response([]),
        'api.github.com/repos/acme/app/pulls/8' => Http::response(['number' => 8, 'head' => ['sha' => 'zzz'], 'mergeable_state' => 'dirty']),
    ]);
    factsPullRequest(6);
    factsPullRequest(7);
    $last = factsPullRequest(8);

    $this->artisan('yak:refresh-pull-request-facts')
        ->expectsOutput('acme/app#6: not found')
        ->expectsOutputToContain('Failed acme/app#7')
        ->expectsOutput('acme/app#8: refreshed')
        ->expectsOutputToContain('Refreshed 1, failed 1.')
        ->assertSuccessful();

    expect($last->refresh()->pull_request_head_sha)->toBe('zzz');
});

function openPreviewRepair(array $attributes): PreviewRepair
{
    $previewRepair = PreviewRepair::factory()->for(Repository::factory()->create())->recipeWithOpenPullRequest()->create($attributes);
    $previewRepair->task->update(['pr_url' => 'https://github.com/acme/site/pull/101']);

    return $previewRepair;
}

it('reminds once of a repair pull request after three days of new failures', function () {
    Queue::fake([SendPreviewRepairMessagesJob::class]);
    $previewRepair = openPreviewRepair(['last_notified_at' => now()->subDays(3)->subMinute(), 'last_failed_at' => now()->subHour()]);

    $this->artisan('yak:preview-repair:sweep')->expectsOutputToContain('Reminded 1 preview repair(s).')->assertSuccessful();
    $this->artisan('yak:preview-repair:sweep')->expectsOutputToContain('Reminded 0 preview repair(s).')->assertSuccessful();

    Queue::assertPushed(SendPreviewRepairMessagesJob::class, 1);
    Queue::assertPushed(SendPreviewRepairMessagesJob::class, fn (SendPreviewRepairMessagesJob $job): bool => $job->previewRepairId === $previewRepair->id && $job->event === 'reminder');
    expect($previewRepair->fresh()->last_notified_at->getTimestamp())->toBe(now()->getTimestamp());
});

it('does not remind without new failures, too early or after the merge', function (int $notifiedDaysAgo, int $failedHoursAgo, bool $isMerged) {
    Queue::fake([SendPreviewRepairMessagesJob::class]);
    $previewRepair = openPreviewRepair(['last_notified_at' => now()->subDays($notifiedDaysAgo), 'last_failed_at' => now()->subHours($failedHoursAgo)]);
    if ($isMerged) {
        $previewRepair->task->update(['pr_merged_at' => now()]);
    }

    $this->artisan('yak:preview-repair:sweep')->assertSuccessful();

    Queue::assertNothingPushed();
})->with([
    'no failure since the last message' => [4, 120, false],
    'two days' => [2, 1, false],
    'merged' => [4, 1, true],
]);
