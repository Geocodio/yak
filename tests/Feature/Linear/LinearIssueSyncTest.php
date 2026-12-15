<?php

use App\Enums\NotificationType;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadParticipant;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueCheck;
use App\Services\Linear\LinearIssueSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function fakeLinearForSync(): void
{
    Http::fake(function (Request $request) {
        $assigneeFails = config('yak.test_assignee_fails', false);
        $query = $request['query'] ?? '';

        return match (true) {
            str_contains($query, 'team { states {') => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [
                ['id' => 'state-started', 'name' => 'In Progress', 'type' => 'started', 'position' => 1],
                ['id' => 'state-review', 'name' => 'In Review', 'type' => 'started', 'position' => 2],
                ['id' => 'state-done', 'name' => 'Done', 'type' => 'completed', 'position' => 3],
            ]]]]]]),
            str_contains($query, 'issue(id: $id)') => Http::response(['data' => ['issue' => ['id' => 'issue-a', 'identifier' => 'ENG-1', 'title' => 'Old', 'url' => 'https://linear.app/t/issue/ENG-1', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Done', 'type' => 'completed'], 'assignee' => null]]]),
            str_contains($query, 'users(filter') => Http::response(['data' => ['users' => ['nodes' => [['id' => 'linear-user-1']]]]]),
            str_contains($query, 'agentSessionCreateOnIssue') => Http::response(['data' => ['agentSessionCreateOnIssue' => ['success' => true, 'agentSession' => ['id' => 'opened-session']]]]),
            str_contains($query, 'attachmentCreate') => Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]]),
            str_contains($query, 'issueUpdate') && $assigneeFails && isset($request['variables']['assigneeId']) => Http::response(['errors' => [['message' => 'forbidden']]], 200),
            str_contains($query, 'issueUpdate') => Http::response(['data' => ['issueUpdate' => ['success' => true]]]),
            default => Http::response(['data' => ['agentActivityCreate' => ['success' => true], 'agentSessionUpdate' => ['success' => true]]]),
        };
    });
}

function syncTaskOn(Thread $thread): YakTask
{
    return YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'slack', 'pr_url' => null]);
}

function assertIssueMoved(string $issueId, string $stateId, bool $expected = true): void
{
    $matches = fn (Request $request): bool => str_contains($request['query'] ?? '', 'issueUpdate')
        && ($request['variables']['issueId'] ?? null) === $issueId
        && ($request['variables']['stateId'] ?? null) === $stateId;

    $expected ? Http::assertSent($matches) : Http::assertNotSent($matches);
}

beforeEach(function (): void {
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear', ['started_state_id' => null, 'in_review_state_id' => null, 'done_state_id' => null]);
    fakeLinearForSync();
});

it('moves every linked ticket to its team in-review state when a pull request opens', function (): void {
    $thread = Thread::factory()->create();
    $task = syncTaskOn($thread);
    $first = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'agent_session_id' => 'session-a']);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-b', 'agent_session_id' => 'session-b']);

    app(LinearIssueSync::class)->pullRequestOpened($task, 'https://github.com/org/repo/pull/5');

    assertIssueMoved('issue-a', 'state-review');
    assertIssueMoved('issue-b', 'state-review');
    Http::assertSent(fn (Request $request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'session-a'
        && ($request['variables']['input']['content']['action'] ?? null) === 'Opened pull request');
    expect($first->refresh()->agent_session_id)->toBe('session-a');
});

it('posts no activity text for a private thread', function (): void {
    $thread = Thread::factory()->private()->create();
    $task = syncTaskOn($thread);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'agent_session_id' => 'session-a']);

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Working on the secret thing.');
    app(LinearIssueSync::class)->pullRequestOpened($task, 'https://github.com/org/repo/pull/5');

    assertIssueMoved('issue-a', 'state-review');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'agentActivityCreate')
        || str_contains($request['query'] ?? '', 'agentSessionUpdate')
        || str_contains($request['query'] ?? '', 'agentSessionCreateOnIssue'));
});

it('holds a completed ticket and asks', function (): void {
    $thread = Thread::factory()->create();
    $task = syncTaskOn($thread);
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'state_type' => 'completed', 'state_name' => 'Done']);

    app(LinearIssueSync::class)->linked($row);
    app(LinearIssueSync::class)->pullRequestOpened($task, 'https://github.com/org/repo/pull/5');

    expect($row->refresh()->check_state)->toBe('asking');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'issueUpdate'));
});

it('moves a held ticket when the person says so and leaves it when they do not', function (): void {
    $thread = Thread::factory()->create();
    $task = syncTaskOn($thread);
    $held = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'state_type' => 'completed', 'check_state' => 'asking']);
    $left = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-b', 'state_type' => 'completed', 'check_state' => 'asking']);
    $thread->update(['sandbox_container' => 'sandbox-1']);

    app(LinearIssueCheck::class)->answer($held, true);
    app(LinearIssueCheck::class)->answer($left, false);
    app(LinearIssueSync::class)->workStarted($task);

    expect($held->refresh()->check_state)->toBeNull()
        ->and($left->refresh()->check_state)->toBe('left');
    assertIssueMoved('issue-a', 'state-started');
    assertIssueMoved('issue-b', 'state-started', expected: false);
});

it('keeps a ticket shared by two families in review until both merge', function (): void {
    $first = Thread::factory()->closed()->create();
    $second = Thread::factory()->create();
    ThreadLinearIssue::factory()->create(['thread_id' => $first->id, 'linear_issue_id' => 'shared-issue']);
    ThreadLinearIssue::factory()->create(['thread_id' => $second->id, 'linear_issue_id' => 'shared-issue']);

    app(LinearIssueSync::class)->familyMerged($first);
    assertIssueMoved('shared-issue', 'state-done', expected: false);

    $second->update(['status' => $first->status]);
    app(LinearIssueSync::class)->familyMerged($second);
    assertIssueMoved('shared-issue', 'state-done');
});

it('keeps going when assigning fails', function (): void {
    config()->set('yak.test_assignee_fails', true);
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $owner->id]);
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'linked_by_user_id' => $owner->id]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->attachment_id)->toBe('attachment-1')
        ->and($row->assignee_email)->toBeNull()
        ->and($row->check_state)->toBeNull();
});

it('sets the assignee when the ticket has none', function (): void {
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'linked_by_user_id' => $owner->id]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->assignee_email)->toBe($owner->email);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['assigneeId'] ?? null) === 'linear-user-1');
});

it('opens the agent session on first progress only', function (): void {
    $thread = Thread::factory()->create();
    $task = syncTaskOn($thread);
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'agent_session_id' => null]);

    app(LinearIssueSync::class)->linked($row);
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'agentSessionCreateOnIssue'));

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'First.');
    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Second.');

    expect($row->refresh()->agent_session_id)->toBe('opened-session');
    expect(Http::recorded(fn (Request $request): bool => str_contains($request['query'] ?? '', 'agentSessionCreateOnIssue')))->toHaveCount(1);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'opened-session');
});

it('never holds a ticket that started the thread', function (): void {
    $thread = Thread::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'origin' => 'started_thread', 'state_type' => 'completed']);

    expect(app(LinearIssueCheck::class)->looksOff($row, $thread))->toBeFalse();
});

it('reads a webhook row from Linear before it checks it', function (): void {
    $thread = Thread::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => '4f9d2f1e-5c3a-4b0e-9a57-0c1d2e3f4a5b', 'origin' => 'linked', 'state_type' => null, 'state_name' => null]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh())->state_type->toBe('completed')->team_id->toBe('team-1')->check_state->toBe('asking');
});

it('holds a linked ticket it cannot read', function (): void {
    $thread = Thread::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'not-readable', 'origin' => 'linked', 'state_type' => null, 'state_name' => null]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->check_state)->toBe('asking');
    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'issueUpdate'));
});

it('posts no activity text when the thread is hidden by the visibility scope', function (): void {
    $thread = Thread::factory()->private()->create();
    $task = syncTaskOn($thread);
    ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', 'agent_session_id' => 'session-a']);
    $this->actingAs(User::factory()->create());

    expect(Thread::query()->find($thread->id))->toBeNull();

    app(LinearIssueSync::class)->notify($task->fresh(), NotificationType::Progress, 'Secret progress.');

    Http::assertNotSent(fn (Request $request): bool => str_contains($request['query'] ?? '', 'agentActivityCreate'));
});
