<?php

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Jobs\Threads\SyncLinearIssuesJob;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\YakTask;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;

function linearticketsTaskFromLinear(Thread $thread, string $issueId): void
{
    YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'linear', 'linear_agent_session_id' => "session-{$issueId}", 'context' => json_encode(['title' => 'Fix auth', 'linear_issue_id' => $issueId, 'linear_issue_identifier' => 'ENG-1', 'linear_issue_url' => 'https://linear.app/team/issue/ENG-1'])]);
}

it('links a ticket to the root of a sub-thread, once', function (): void {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();
    $snapshot = LinearIssueSnapshot::fromGraphql(['id' => 'issue-1', 'identifier' => 'ENG-7', 'title' => 'Fix the thing', 'url' => 'https://linear.app/team/issue/ENG-7', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'In Progress', 'type' => 'started'], 'assignee' => ['name' => 'Ada', 'email' => 'ada@example.com']]);

    $row = app(ThreadLinearIssues::class)->link($child, $snapshot, 'linked', null);
    app(ThreadLinearIssues::class)->link($root, $snapshot, 'created', null);

    expect($row->thread_id)->toBe($root->id)
        ->and($row->state_type)->toBe('started')
        ->and($row->assignee_email)->toBe('ada@example.com')
        ->and(app(ThreadLinearIssues::class)->forThread($child)->pluck('id')->all())->toBe([$row->id])
        ->and(ThreadLinearIssue::query()->count())->toBe(1);
});

it('writes the started_thread row when Linear starts a thread', function (): void {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => []])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(['issueId' => 'issue-started-uuid', 'sessionId' => 'session-9']), $secret)->assertSuccessful();

    $row = ThreadLinearIssue::query()->sole();
    expect($row->linear_issue_id)->toBe('issue-started-uuid')
        ->and($row->identifier)->toBe('ENG-42')
        ->and($row->origin)->toBe('started_thread')
        ->and($row->agent_session_id)->toBe('session-9')
        ->and($row->thread_id)->not->toBeNull();
});

it('backfills the tickets of open and closed Linear threads once, through the migration or the command', function (): void {
    $migration = require database_path('migrations/2026_12_15_000002_backfill_thread_linear_issues.php');
    $open = Thread::factory()->create();
    linearticketsTaskFromLinear($open, 'issue-open');
    // The table as it is at the time of the migration, before threads had projects.
    Schema::dropColumns('thread_linear_issues', ['is_project_unread']);
    Queue::fake();

    $migration->up();

    $row = ThreadLinearIssue::query()->sole();
    expect($row->thread_id)->toBe($open->id)
        ->and($row->linear_issue_id)->toBe('issue-open')
        ->and($row->identifier)->toBe('ENG-1')
        ->and($row->title)->toBe('Fix auth')
        ->and($row->origin)->toBe('started_thread')
        ->and($row->agent_session_id)->toBe('session-issue-open');

    $closed = Thread::factory()->closed()->create();
    linearticketsTaskFromLinear($closed, 'issue-closed');

    $this->artisan('yak:backfill-thread-linear-issues')->expectsOutputToContain('Linked 1 Linear tickets.')->assertSuccessful();
    $migration->up();
    $this->artisan('yak:backfill-thread-linear-issues')->expectsOutputToContain('Linked 0 Linear tickets.')->assertSuccessful();

    expect(ThreadLinearIssue::query()->orderBy('id')->pluck('thread_id')->all())->toBe([$open->id, $closed->id]);
    Queue::assertNothingPushed();
});

it('queues the Linear sync when the last pull request merges and makes no Linear call itself', function (): void {
    Queue::fake();
    Http::fake();
    LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();
    ThreadRepository::factory()->withPullRequest(1, 'merged')->create(['thread_id' => $thread->id]);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id]);

    app(ThreadPullRequestSync::class)->closeThreadIfAllEnded($thread);

    Queue::assertPushed(SyncLinearIssuesJob::class, fn (SyncLinearIssuesJob $job): bool => $job->event === 'merged' && $job->subjectId === $thread->id);
    Http::assertNothingSent();
});

it('moves the tickets of a merged family to done when the queued job runs', function (): void {
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear.done_state_id', 'configured-done');
    $thread = Thread::factory()->create();
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'origin' => 'started_thread', 'state_type' => 'started']);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issueUpdate' => ['success' => true]]])]);

    app()->call([new SyncLinearIssuesJob(SyncLinearIssuesJob::MERGED, $thread->id), 'handle']);

    Http::assertSent(fn (Request $request): bool => ($request['variables']['stateId'] ?? null) === 'configured-done');
});
