<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Jobs\BackfillPullRequestDescriptionJob;
use App\Jobs\BackfillPullRequestDescriptionsJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

function backfillCommandGitHub(array $pullRequests): MockInterface
{
    return test()->mock(GitHubAppService::class, function (MockInterface $mock) use ($pullRequests): void {
        $mock->shouldReceive('getPullRequest')->andReturnUsing(fn (int $installation, string $repo, int $number): array => $pullRequests[$number] ?? []);
        $mock->shouldNotReceive('updatePullRequest');
    });
}

beforeEach(function () {
    config()->set('yak.channels.github.installation_id', 77);
    Queue::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web']);
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
});

it('lists one line per pull request on a dry run and writes nothing', function () {
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 3, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 4, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/api', 'pr_number' => 5, 'source' => 'manual']);
    $github = backfillCommandGitHub([
        3 => ['state' => 'open', 'body' => "**Source:** slack\n\n<!-- yak:description -->\nx\n<!-- /yak:description -->"],
        4 => ['state' => 'open', 'body' => "<!-- yak:header -->\nh\n<!-- /yak:header -->"],
        5 => ['state' => 'closed', 'body' => ''],
    ]);

    $this->artisan('yak:backfill-pr-descriptions --dry-run')
        ->expectsOutput('acme/api#5: closed')
        ->expectsOutput('acme/web#3: would rebuild')
        ->expectsOutput('acme/web#4: already new')
        ->expectsOutput('1 to rebuild, 1 already new, 1 closed')
        ->assertSuccessful();

    Queue::assertNothingPushed();
});

it('queues the fan-out job without flags', function () {
    $this->artisan('yak:backfill-pr-descriptions')->assertSuccessful();

    Queue::assertPushed(BackfillPullRequestDescriptionsJob::class, fn (BackfillPullRequestDescriptionsJob $job): bool => $job->repoSlug === null);
    Queue::assertNotPushed(BackfillPullRequestDescriptionJob::class);
});

it('queues the fan-out job for one repository', function () {
    $this->artisan('yak:backfill-pr-descriptions --repo=acme/web')->assertSuccessful();

    Queue::assertPushed(BackfillPullRequestDescriptionsJob::class, fn (BackfillPullRequestDescriptionsJob $job): bool => $job->repoSlug === 'acme/web');
});

it('queues one backfill job for one pull request', function () {
    $this->artisan('yak:backfill-pr-descriptions --repo=acme/web --pr=3')->assertSuccessful();

    Queue::assertPushed(BackfillPullRequestDescriptionJob::class, fn (BackfillPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 3);
    Queue::assertNotPushed(BackfillPullRequestDescriptionsJob::class);
});

it('needs a repository with a pull request number', function () {
    $this->artisan('yak:backfill-pr-descriptions --pr=3')->assertFailed();

    Queue::assertNothingPushed();
});

it('says so on a dry run of a pull request Yak did not open', function () {
    backfillCommandGitHub([]);

    $this->artisan('yak:backfill-pr-descriptions --dry-run --repo=acme/web --pr=3')
        ->expectsOutput('acme/web#3: not a Yak pull request')
        ->expectsOutput('0 to rebuild, 0 already new, 0 closed')
        ->assertSuccessful();
});

it('delays job N by 30 times N seconds, ordered by repository and number', function () {
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 9, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/api', 'pr_number' => 2, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 4, 'source' => 'manual']);

    (new BackfillPullRequestDescriptionsJob)->handle();

    $pushed = Queue::pushed(BackfillPullRequestDescriptionJob::class)->values();

    expect($pushed->map(fn (BackfillPullRequestDescriptionJob $job): string => $job->uniqueId())->all())->toBe(['acme/api#2', 'acme/web#4', 'acme/web#9'])
        ->and($pushed->map(fn (BackfillPullRequestDescriptionJob $job) => $job->delay)->all())->toBe([0, 30, 60]);
});

it('picks the open pull requests Yak opened, once each', function () {
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 1, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 1, 'source' => 'manual']);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 2, 'source' => 'manual', 'pr_closed_at' => now()]);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 3, 'source' => 'manual', 'pr_merged_at' => now()]);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 4, 'source' => 'manual', 'targets_external_pr' => true]);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => 5, 'source' => 'manual', 'mode' => 'review']);
    YakTask::factory()->create(['repo' => 'acme/web', 'pr_number' => null, 'source' => 'manual']);
    ThreadRepository::factory()->for(Thread::factory()->create())->changes()->create(['repo' => 'acme/api'])->forceFill(['pull_request_number' => 7, 'pull_request_state' => 'open'])->save();
    ThreadRepository::factory()->for(Thread::factory()->create())->changes()->create(['repo' => 'acme/api'])->forceFill(['pull_request_number' => 8, 'pull_request_state' => 'merged'])->save();
    ThreadRepository::factory()->for(Thread::factory()->create())->changes()->create(['repo' => 'acme/web'])->forceFill(['pull_request_number' => 1, 'pull_request_state' => 'open'])->save();

    expect(BackfillPullRequestDescriptionsJob::openPullRequests())->toBe([
        ['repo' => 'acme/api', 'number' => 7],
        ['repo' => 'acme/web', 'number' => 1],
    ])->and(BackfillPullRequestDescriptionsJob::openPullRequests('acme/api'))->toBe([['repo' => 'acme/api', 'number' => 7]]);
});

it('queues the fan-out job only when the migration runs in production', function () {
    $migration = require database_path('migrations/2026_12_20_000001_queue_pull_request_description_backfill.php');

    foreach (['testing', 'local', 'staging'] as $environment) {
        app()->detectEnvironment(fn (): string => $environment);
        $migration->up();
    }

    Queue::assertNothingPushed();

    app()->detectEnvironment(fn (): string => 'production');
    $migration->up();
    Queue::assertPushed(BackfillPullRequestDescriptionsJob::class, fn (BackfillPullRequestDescriptionsJob $job): bool => now()->addMinutes(5)->diffInSeconds($job->delay, false) > -5 && now()->addMinutes(5)->diffInSeconds($job->delay, false) < 5);

    app()->detectEnvironment(fn (): string => 'testing');
});

it('does not fail the migration when the queue cannot be reached', function () {
    $migration = require database_path('migrations/2026_12_20_000001_queue_pull_request_description_backfill.php');
    $this->mock(Dispatcher::class, fn (MockInterface $mock) => $mock->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down')));
    app()->detectEnvironment(fn (): string => 'production');

    try {
        expect(fn () => $migration->up())->not->toThrow(Throwable::class);
    } finally {
        app()->detectEnvironment(fn (): string => 'testing');
    }
});
