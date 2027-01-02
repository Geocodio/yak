<?php

use App\Http\Resources\ThreadLinearIssuesData;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Jobs\Threads\RefreshThreadLinearIssuesJob;
use App\Jobs\Threads\UnlinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\ThreadLinearIssues;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function commentAreaLinearNode(string $identifier, string $stateType = 'unstarted'): array
{
    return ['id' => '99999999-9999-4999-8999-999999999999', 'identifier' => $identifier, 'title' => "Ticket {$identifier}", 'url' => "https://linear.app/t/issue/{$identifier}", 'team' => ['id' => 'team-1', 'key' => 'ENG', 'visibility' => 'public'], 'state' => ['name' => 'Todo', 'type' => $stateType], 'assignee' => null];
}

/** A linked row that matches {@see commentAreaLinearNode()} of its identifier and was last read five minutes ago. */
function commentAreaStaleRow(Thread $thread, string $linearId, array $attributes = []): ThreadLinearIssue
{
    return ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => $linearId, 'team_id' => 'team-1', 'state_name' => 'Todo', 'state_type' => 'unstarted', 'attachment_id' => 'attachment-1', 'refreshed_at' => now()->subMinutes(5), ...$attributes]);
}

it('links a ticket, fails the run with the reason when it cannot, and unlinks again', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => match (true) {
        str_contains($request['query'], 'attachmentCreate') => Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'att-1']]]]),
        str_contains($request['query'], 'attachmentDelete') => Http::response(['data' => ['attachmentDelete' => ['success' => true]]]),
        ($request['variables']['id'] ?? null) === 'ENG-404' => Http::response(['data' => ['issue' => null]]),
        ($request['variables']['id'] ?? null) === 'ENG-500' => Http::response('', 500),
        default => Http::response(['data' => ['issue' => commentAreaLinearNode('ENG-7', 'started')]]),
    }]);
    $thread = Thread::factory()->create();
    $user = User::factory()->create();
    $start = fn (string $kind): ActionRun => ActionRun::create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => $kind, 'status' => 'pending', 'heartbeat_at' => now()]);
    $link = function (string $reference) use ($thread, $user, $start): ActionRun {
        $run = $start(LinkThreadLinearIssueJob::kindFor($reference));
        (new LinkThreadLinearIssueJob($run->id, $thread->id, $user->id, $reference))->handle();

        return $run->refresh();
    };

    expect($link('ENG-404')->status)->toBe('failed')
        ->and($link('ENG-500')->message)->toContain('could not be reached')
        ->and(ActionRun::query()->orderBy('id')->first()->message)->toBe('Linear has no ticket for that reference.')
        ->and(ThreadLinearIssue::query()->count())->toBe(0)
        ->and($link('ENG-7')->status)->toBe('done');

    $row = ThreadLinearIssue::query()->sole();
    expect([$row->thread_id, $row->identifier, $row->origin, $row->attachment_id, $row->linked_by_user_id])->toBe([$thread->id, 'ENG-7', 'linked', 'att-1', $user->id]);

    (new UnlinkThreadLinearIssueJob($start(UnlinkThreadLinearIssueJob::kindFor($row->id))->id, $row->id))->handle();

    expect(ThreadLinearIssue::query()->count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => str_contains($request['query'], 'attachmentDelete') && $request['variables']['id'] === 'att-1');
});

it('keeps tickets Linear cannot answer for, stamped and without a page reload', function (): void {
    LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();
    $ids = ['11111111-1111-4111-8111-111111111111', '22222222-2222-4222-8222-222222222222', '33333333-3333-4333-8333-333333333333'];
    foreach ($ids as $id) {
        commentAreaStaleRow($thread, $id);
    }
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => match ($request['variables']['id']) {
        $ids[0] => Http::response('', 500),
        $ids[1] => Http::response(['data' => null, 'errors' => [['message' => 'Rate limited']]]),
        default => throw new ConnectionException('timeout'),
    }]);
    $revision = $thread->fresh()->page_revision;

    app()->call([new RefreshThreadLinearIssuesJob($thread->id), 'handle']);

    expect(ThreadLinearIssue::query()->where('refreshed_at', '>', now()->subMinute())->count())->toBe(3)
        ->and($thread->fresh()->page_revision)->toBe($revision);
});

it('queues a refresh of stale tickets, which updates them and unlinks those Linear no longer knows', function (): void {
    Queue::fake();
    $connection = LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();
    $changed = commentAreaStaleRow($thread, '11111111-1111-4111-8111-111111111111', ['identifier' => 'ENG-7']);
    $gone = commentAreaStaleRow($thread, '22222222-2222-4222-8222-222222222222');
    $notFound = commentAreaStaleRow($thread, '33333333-3333-4333-8333-333333333333');
    $starter = commentAreaStaleRow($thread, '44444444-4444-4444-8444-444444444444', ['origin' => 'started_thread']);
    $fresh = commentAreaStaleRow($thread, '55555555-5555-4555-8555-555555555555', ['refreshed_at' => now()]);

    ThreadLinearIssuesData::forFamily($thread, null, app(ThreadLinearIssues::class)->forThread($thread), $connection);

    Queue::assertPushed(RefreshThreadLinearIssuesJob::class, fn (RefreshThreadLinearIssuesJob $job): bool => $job->rootThreadId === $thread->id);

    Http::fake(['api.linear.app/graphql' => fn (Request $request) => match ($request['variables']['id']) {
        $changed->linear_issue_id => Http::response(['data' => ['issue' => commentAreaLinearNode('ENG-7', 'completed')]]),
        $notFound->linear_issue_id => Http::response(['data' => null, 'errors' => [['message' => 'Entity not found: Issue']]]),
        default => Http::response(['data' => ['issue' => null]]),
    }]);
    $revision = $thread->fresh()->page_revision;

    app()->call([new RefreshThreadLinearIssuesJob($thread->id), 'handle']);

    expect(ThreadLinearIssue::query()->orderBy('id')->pluck('id')->all())->toBe([$changed->id, $starter->id, $fresh->id])
        ->and($changed->fresh()->state_type)->toBe('completed')
        ->and($changed->fresh()->refreshed_at->gt(now()->subMinute()))->toBeTrue()
        ->and($gone->fresh())->toBeNull()
        ->and($thread->fresh()->page_revision)->toBe($revision + 1);
    Http::assertSentCount(4);

    // A changed state reloads the page also when no ticket is unlinked.
    $changed->fresh()->forceFill(['refreshed_at' => now()->subMinutes(5), 'state_type' => 'unstarted'])->save();
    $revision = $thread->fresh()->page_revision;

    app()->call([new RefreshThreadLinearIssuesJob($thread->id), 'handle']);

    expect($thread->fresh()->page_revision)->toBe($revision + 1);
});

it('reloads no page for an unchanged ticket and retries a missing thread link unless the ticket is held', function (): void {
    LinearOauthConnection::factory()->create();
    $thread = Thread::factory()->create();
    $open = commentAreaStaleRow($thread, '11111111-1111-4111-8111-111111111111', ['identifier' => 'ENG-7', 'title' => 'Ticket ENG-7', 'attachment_id' => null]);
    $held = commentAreaStaleRow($thread, '22222222-2222-4222-8222-222222222222', ['identifier' => 'ENG-8', 'title' => 'Ticket ENG-8', 'attachment_id' => null, 'check_state' => 'asking']);
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => str_contains($request['query'], 'attachmentCreate')
        ? Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-9']]]])
        : Http::response(['data' => ['issue' => commentAreaLinearNode($request['variables']['id'] === $open->linear_issue_id ? 'ENG-7' : 'ENG-8')]])]);
    $revision = $thread->fresh()->page_revision;

    app()->call([new RefreshThreadLinearIssuesJob($thread->id), 'handle']);

    expect($thread->fresh()->page_revision)->toBe($revision)
        ->and($open->fresh()->attachment_id)->toBe('attachment-9')
        ->and($held->fresh()->attachment_id)->toBeNull();
});

it('reads no team keys without a connection and shows none when Linear refuses', function (): void {
    Queue::fake();
    $thread = Thread::factory()->create();

    expect(ThreadLinearIssuesData::mentions($thread, null))->toBeNull();
    Queue::assertNotPushed(RefreshRemoteReadJob::class);

    $connection = LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['errors' => [['message' => 'Rate limited']]], 400)]);

    expect(ThreadLinearIssuesData::mentions($thread, $connection))->toBeNull();
    runRemoteReads();
    expect(ThreadLinearIssuesData::mentions($thread, $connection))->toBeNull();
});
