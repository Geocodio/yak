<?php

use App\Jobs\SyncPullRequestReviewThreadsJob;
use App\Models\Repository;
use App\Models\ThreadRepository;
use Illuminate\Support\Facades\Queue;

it('queues one sync per open pull request a thread holds', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app']);
    ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'app']);
    ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'app']);
    ThreadRepository::factory()->withPullRequest(8, 'merged')->create(['repo' => 'app']);

    $this->artisan('yak:sync-teammate-reviews')->expectsOutput('Queued 1 pull requests.')->assertSuccessful();

    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, 1);
    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, fn (SyncPullRequestReviewThreadsJob $job): bool => $job->repoFullName === 'acme/app' && $job->prNumber === 7);
});

it('queues the sync for an open held pull request when its migration runs', function () {
    Queue::fake();
    Repository::factory()->create(['slug' => 'app', 'github_full_name' => 'acme/app']);
    ThreadRepository::factory()->withPullRequest(7)->create(['repo' => 'app']);

    (require database_path('migrations/2027_01_04_000003_sync_teammate_reviews_for_open_pull_requests.php'))->up();

    Queue::assertPushed(SyncPullRequestReviewThreadsJob::class, fn (SyncPullRequestReviewThreadsJob $job): bool => $job->repoFullName === 'acme/app' && $job->prNumber === 7);
});
