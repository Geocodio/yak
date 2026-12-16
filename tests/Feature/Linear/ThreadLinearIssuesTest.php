<?php

use App\DataTransferObjects\LinearIssueSnapshot;
use App\Jobs\Webhooks\ProcessWebhookJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Services\Linear\ThreadLinearIssues;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

function linearIssueSnapshot(string $id = 'issue-1'): LinearIssueSnapshot
{
    return LinearIssueSnapshot::fromGraphql([
        'id' => $id,
        'identifier' => 'ENG-7',
        'title' => 'Fix the thing',
        'url' => 'https://linear.app/team/issue/ENG-7',
        'team' => ['id' => 'team-1'],
        'state' => ['name' => 'In Progress', 'type' => 'started'],
        'assignee' => ['name' => 'Ada', 'email' => 'ada@example.com'],
    ]);
}

it('links a ticket to the root of a sub-thread', function () {
    $root = Thread::factory()->create();
    $child = Thread::factory()->child($root)->create();

    $row = app(ThreadLinearIssues::class)->link($child, linearIssueSnapshot(), 'linked', null);

    expect($row->thread_id)->toBe($root->id)
        ->and($row->state_type)->toBe('started')
        ->and($row->assignee_email)->toBe('ada@example.com')
        ->and(app(ThreadLinearIssues::class)->forThread($child)->pluck('id')->all())->toBe([$row->id])
        ->and($root->linearIssues()->count())->toBe(1);
});

it('does not link the same ticket twice', function () {
    $thread = Thread::factory()->create();

    app(ThreadLinearIssues::class)->link($thread, linearIssueSnapshot(), 'linked', null);
    app(ThreadLinearIssues::class)->link($thread, linearIssueSnapshot(), 'created', null);

    expect(ThreadLinearIssue::query()->count())->toBe(1);
});

it('writes the started_thread row when Linear starts a thread', function () {
    $secret = enableLinearChannel();
    linearConnection();
    Queue::fake()->except(ProcessWebhookJob::class);
    Http::fake(['*' => Http::response(['data' => []])]);
    Repository::factory()->default()->create();

    postLinearWebhook(agentSessionCreatedPayload(['issueId' => 'issue-started-uuid', 'sessionId' => 'session-9']), $secret)
        ->assertSuccessful();

    $row = ThreadLinearIssue::query()->sole();

    expect($row->linear_issue_id)->toBe('issue-started-uuid')
        ->and($row->identifier)->toBe('ENG-42')
        ->and($row->origin)->toBe('started_thread')
        ->and($row->agent_session_id)->toBe('session-9')
        ->and($row->thread_id)->not->toBeNull();
});
