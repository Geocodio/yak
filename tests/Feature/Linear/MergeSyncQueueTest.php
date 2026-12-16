<?php

use App\Jobs\Threads\SyncLinearIssuesJob;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('queues the Linear sync when the last pull request merges and makes no Linear call itself', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->withPullRequest(1, 'merged')->create(['thread_id' => $thread->id]);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id]);

    app(ThreadPullRequestSync::class)->closeThreadIfAllEnded($thread);

    Queue::assertPushed(SyncLinearIssuesJob::class, fn (SyncLinearIssuesJob $job): bool => $job->event === 'merged' && $job->subjectId === $thread->id);
});

it('moves the tickets of a merged family to done when the queued job runs', function (): void {
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.done_state_id', 'configured-done');
    $thread = Thread::factory()->create();
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'origin' => 'started_thread', 'state_type' => 'started']);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issueUpdate' => ['success' => true]]])]);

    app()->call([new SyncLinearIssuesJob(SyncLinearIssuesJob::MERGED, $thread->id), 'handle']);

    Http::assertSent(fn (Request $request): bool => ($request['variables']['stateId'] ?? null) === 'configured-done');
});
