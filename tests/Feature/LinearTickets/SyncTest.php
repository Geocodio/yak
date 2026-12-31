<?php

use App\Enums\NotificationType;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadParticipant;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Linear\LinearIssueCheck;
use App\Services\Linear\LinearIssueSync;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/** Linear with one team. Set a flag on the answer to make one call fail. */
function linearticketsSyncFake(): stdClass
{
    $fails = (object) ['attachment' => false, 'assignee' => false, 'session' => false, 'issueMissing' => false];

    Http::fake(['api.linear.app/graphql' => function (Request $request) use ($fails) {
        $query = $request['query'];
        $refused = Http::response(['errors' => [['message' => 'forbidden']]]);

        return match (true) {
            str_contains($query, 'team { states {') => Http::response(['data' => ['issue' => ['team' => ['states' => ['nodes' => [
                ['id' => 'state-started', 'name' => 'In Progress', 'type' => 'started', 'position' => 1],
                ['id' => 'state-review', 'name' => 'In Review', 'type' => 'started', 'position' => 2],
                ['id' => 'state-done', 'name' => 'Done', 'type' => 'completed', 'position' => 3],
            ]]]]]]),
            str_contains($query, 'issue(id: $id)') => Http::response(['data' => ['issue' => $fails->issueMissing ? null : ['id' => 'issue-a', 'identifier' => 'ENG-1', 'title' => 'Old', 'url' => 'https://linear.app/t/issue/ENG-1', 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Done', 'type' => 'completed'], 'assignee' => null]]]),
            str_contains($query, 'users(filter') => Http::response(['data' => ['users' => ['nodes' => [['id' => 'linear-user-1']]]]]),
            str_contains($query, 'agentSessionCreateOnIssue') => $fails->session ? $refused : Http::response(['data' => ['agentSessionCreateOnIssue' => ['success' => true, 'agentSession' => ['id' => 'opened-session']]]]),
            str_contains($query, 'attachmentCreate') => $fails->attachment ? Http::response('boom', 500) : Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-1']]]]),
            str_contains($query, 'issueUpdate') => $fails->assignee && isset($request['variables']['assigneeId']) ? $refused : Http::response(['data' => ['issueUpdate' => ['success' => true]]]),
            default => Http::response(['data' => ['agentActivityCreate' => ['success' => true], 'agentSessionUpdate' => ['success' => true]]]),
        };
    }]);

    return $fails;
}

function linearticketsSyncTask(Thread $thread, array $attributes = []): YakTask
{
    return YakTask::factory()->create(['thread_id' => $thread->id, 'source' => 'slack', 'pr_url' => null, ...$attributes]);
}

function linearticketsRow(Thread $thread, array $attributes = []): ThreadLinearIssue
{
    return ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'linear_issue_id' => 'issue-a', ...$attributes]);
}

/** How often Linear was asked for a mutation, or to move an issue to a state. */
function linearticketsCalls(string $text): int
{
    return Http::recorded(fn (Request $request): bool => str_contains($request['query'], $text))->count();
}

/** @return list<string> the states each move of the issue asked for */
function linearticketsMoves(string $issueId = 'issue-a'): array
{
    return Http::recorded(fn (Request $request): bool => isset($request['variables']['stateId']) && $request['variables']['issueId'] === $issueId)
        ->map(fn (array $pair): string => $pair[0]['variables']['stateId'])->values()->all();
}

beforeEach(function (): void {
    LinearOauthConnection::factory()->create();
    config()->set('yak.channels.linear', ['started_state_id' => null, 'in_review_state_id' => null, 'done_state_id' => null, 'cancelled_state_id' => null]);
    $this->fails = linearticketsSyncFake();
});

it('moves every linked ticket to in review and tells its session when a pull request opens', function (): void {
    $thread = Thread::factory()->create();
    $first = linearticketsRow($thread, ['agent_session_id' => 'session-a']);
    linearticketsRow($thread, ['linear_issue_id' => 'issue-b', 'agent_session_id' => 'session-b']);

    app(LinearIssueSync::class)->pullRequestOpened(linearticketsSyncTask($thread), 'https://github.com/org/repo/pull/5');

    expect(linearticketsMoves('issue-a'))->toBe(['state-review'])
        ->and(linearticketsMoves('issue-b'))->toBe(['state-review'])
        ->and($first->refresh()->agent_session_id)->toBe('session-a');
    Http::assertSent(fn (Request $request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'session-a'
        && ($request['variables']['input']['content']['action'] ?? null) === 'Opened pull request');
});

it('says nothing to a ticket that waits for an answer', function (): void {
    $thread = Thread::factory()->create();
    $task = linearticketsSyncTask($thread);
    linearticketsRow($thread, ['check_state' => 'asking']);
    linearticketsRow($thread, ['linear_issue_id' => 'issue-b', 'check_state' => 'asking', 'agent_session_id' => 'session-b']);

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Working.');
    app(LinearIssueSync::class)->pullRequestOpened($task, 'https://github.com/org/repo/pull/5');
    app(LinearIssueSync::class)->cancelled($task);

    expect(linearticketsCalls('agentSessionCreateOnIssue'))->toBe(0)
        ->and(linearticketsCalls('agentActivityCreate'))->toBe(0)
        ->and(linearticketsCalls('agentSessionUpdate'))->toBe(0)
        ->and(linearticketsCalls('issueUpdate'))->toBe(0);
});

it('posts no activity text for a private thread, also when the reader cannot see it', function (bool $isStranger): void {
    $thread = Thread::factory()->private()->create();
    $task = linearticketsSyncTask($thread);
    linearticketsRow($thread, ['agent_session_id' => 'session-a']);

    if ($isStranger) {
        $this->actingAs(User::factory()->create());
        expect(Thread::query()->find($thread->id))->toBeNull();
        $task = $task->fresh();
    }

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Secret progress.');
    app(LinearIssueSync::class)->pullRequestOpened($task, 'https://github.com/org/repo/pull/5');
    app(LinearIssueSync::class)->cancelled($task);

    expect(linearticketsMoves())->toContain('state-review')
        ->and(linearticketsCalls('agentActivityCreate'))->toBe(0)
        ->and(linearticketsCalls('agentSessionUpdate'))->toBe(0)
        ->and(linearticketsCalls('agentSessionCreateOnIssue'))->toBe(0);
})->with(['for its own people' => false, 'for a stranger' => true]);

it('holds a completed ticket and moves it to done on merge only after a person releases it, once', function (): void {
    $thread = Thread::factory()->create(['sandbox_container' => 'sandbox-1']);
    $row = linearticketsRow($thread, ['state_type' => 'completed', 'state_name' => 'Done']);

    app(LinearIssueSync::class)->linked($row);
    app(LinearIssueSync::class)->pullRequestOpened(linearticketsSyncTask($thread), 'https://github.com/org/repo/pull/5');

    expect($row->refresh()->check_state)->toBe('asking')
        ->and(linearticketsCalls('issueUpdate'))->toBe(0);

    app(LinearIssueCheck::class)->answer($row, true);
    expect($row->refresh()->state_type)->toBe('started');

    app(LinearIssueSync::class)->familyMerged($thread);
    app(LinearIssueSync::class)->familyMerged($thread);

    expect(linearticketsMoves())->toBe(['state-started', 'state-done'])
        ->and($row->refresh()->state_type)->toBe('completed');
});

it('moves a held ticket when the person says so, even without a thread link, and never when they do not', function (): void {
    $this->fails->attachment = true;
    $thread = Thread::factory()->create(['sandbox_container' => 'sandbox-1']);
    $held = linearticketsRow($thread, ['state_type' => 'completed', 'check_state' => 'asking']);
    $left = linearticketsRow($thread, ['linear_issue_id' => 'issue-b', 'state_type' => 'completed', 'check_state' => 'asking']);

    app(LinearIssueCheck::class)->answer($held, true);
    app(LinearIssueCheck::class)->answer($left, false);
    app(LinearIssueSync::class)->workStarted(linearticketsSyncTask($thread));

    expect($held->refresh()->check_state)->toBeNull()
        ->and($left->refresh()->check_state)->toBe('left')
        ->and(linearticketsMoves('issue-a'))->toContain('state-started')
        ->and(linearticketsMoves('issue-b'))->toBe([]);
});

it('keeps a ticket shared by two families in review until both merge', function (): void {
    $first = Thread::factory()->closed()->create();
    $second = Thread::factory()->create();
    linearticketsRow($first);
    linearticketsRow($second);

    app(LinearIssueSync::class)->familyMerged($first);
    expect(linearticketsMoves())->toBe([]);

    $second->update(['status' => $first->status]);
    app(LinearIssueSync::class)->familyMerged($second);
    expect(linearticketsMoves())->toBe(['state-done']);
});

it('leaves the thread name out of the thread link on a private thread', function (): void {
    foreach ([['private', 'Secret plan'], ['team', 'Open plan']] as [$visibility, $name]) {
        app(LinearIssueSync::class)->linked(linearticketsRow(Thread::factory()->create(['visibility' => $visibility, 'title' => $name])));
    }

    $titles = Http::recorded(fn (Request $request): bool => str_contains($request['query'], 'attachmentCreate'))
        ->map(fn (array $pair): string => $pair[0]['variables']['input']['title'])->values()->all();
    expect($titles)->toBe(['Yak thread', 'Yak thread: Open plan']);
});

it('assigns a linked ticket that has no assignee, and keeps going when that fails', function (bool $isRefused): void {
    $this->fails->assignee = $isRefused;
    $owner = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $owner->id]);
    ThreadParticipant::factory()->create(['thread_id' => $thread->id, 'user_id' => $owner->id]);
    $row = linearticketsRow($thread, ['linked_by_user_id' => $owner->id]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->attachment_id)->toBe('attachment-1')
        ->and($row->assignee_email)->toBe($isRefused ? null : $owner->email)
        ->and($row->check_state)->toBeNull();
    Http::assertSent(fn (Request $request): bool => ($request['variables']['assigneeId'] ?? null) === 'linear-user-1');
})->with(['assigned' => false, 'refused' => true]);

it('gives the ticket to the person with their address in Linear', function (): void {
    $jane = User::factory()->create(['linear_email' => 'jane@old.example']);
    $thread = Thread::factory()->create(['created_by_user_id' => $jane->id]);
    $row = linearticketsRow($thread, ['linked_by_user_id' => $jane->id]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->assignee_email)->toBe('jane@old.example')
        ->and(app(LinearIssueCheck::class)->looksOff($row, $thread))->toBeFalse();
    Http::assertSent(fn (Request $request): bool => ($request['variables']['email'] ?? null) === 'jane@old.example');
});

it('holds a ticket assigned to someone outside the thread, but never the one that started it', function (): void {
    $thread = Thread::factory()->create();
    $row = linearticketsRow($thread, ['assignee_email' => 'stranger@example.com']);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->check_state)->toBe('asking')
        ->and(app(LinearIssueCheck::class)->looksOff($row->fill(['origin' => 'started_thread', 'state_type' => 'completed']), $thread))->toBeFalse();
});

it('reads a row without a state from Linear before it checks it', function (): void {
    $row = linearticketsRow(Thread::factory()->create(), ['linear_issue_id' => '4f9d2f1e-5c3a-4b0e-9a57-0c1d2e3f4a5b', 'state_type' => null, 'state_name' => null]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh())->state_type->toBe('completed')->team_id->toBe('team-1')->check_state->toBe('asking');
});

it('holds a ticket that it cannot read, and assigns nobody', function (string $issueId, string $origin): void {
    $this->fails->issueMissing = true;
    $owner = User::factory()->create();
    $row = linearticketsRow(Thread::factory()->create(['created_by_user_id' => $owner->id]), ['linear_issue_id' => $issueId, 'origin' => $origin, 'state_type' => null, 'state_name' => null]);

    app(LinearIssueSync::class)->linked($row);

    expect($row->refresh()->check_state)->toBe('asking')
        ->and(linearticketsCalls('users(filter'))->toBe(0)
        ->and(linearticketsCalls('issueUpdate'))->toBe(0);
})->with([
    'an id that is no reference' => ['not-readable', 'linked'],
    'Linear answers with nothing' => ['4f9d2f1e-5c3a-4b0e-9a57-0c1d2e3f4a5b', 'created'],
]);

it('opens one agent session and starts an unstarted ticket on the first progress', function (): void {
    $thread = Thread::factory()->create();
    $task = linearticketsSyncTask($thread);
    $row = linearticketsRow($thread, ['agent_session_id' => null]);

    app(LinearIssueSync::class)->linked($row);
    expect(linearticketsCalls('agentSessionCreateOnIssue'))->toBe(0);

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'First.');
    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Second.');

    expect($row->refresh()->agent_session_id)->toBe('opened-session')
        ->and(linearticketsCalls('agentSessionCreateOnIssue'))->toBe(1)
        ->and(linearticketsMoves())->toBe(['state-started']);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['input']['agentSessionId'] ?? null) === 'opened-session');
});

it('does not ask for an agent session again within the hour after a failed open', function (): void {
    $this->fails->session = true;
    $thread = Thread::factory()->create();
    $task = linearticketsSyncTask($thread);
    linearticketsRow($thread);

    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'One.');
    app(LinearIssueSync::class)->notify($task, NotificationType::Progress, 'Two.');

    expect(linearticketsCalls('agentSessionCreateOnIssue'))->toBe(1);
});

it('moves a ticket linked in the middle of the work to where the work is', function (bool $hasPullRequest, string $state): void {
    $thread = Thread::factory()->create(['sandbox_container' => 'sandbox-1']);

    if ($hasPullRequest) {
        ThreadRepository::factory()->withPullRequest()->create(['thread_id' => $thread->id]);
    }

    app(LinearIssueSync::class)->linked(linearticketsRow($thread));

    expect(linearticketsMoves())->toBe([$state]);
})->with(['still working' => [false, 'state-started'], 'pull request open' => [true, 'state-review']]);

it('does not move a ticket to done on a result while there is still open work, and opens no session on an acknowledgment', function (string $openWork): void {
    config()->set('yak.channels.linear.done_state_id', 'configured-done');
    $thread = Thread::factory()->create();
    $task = linearticketsSyncTask($thread);
    $row = linearticketsRow($thread, ['origin' => 'started_thread', 'state_type' => 'started']);

    $openWork === 'a pull request'
        ? ThreadRepository::factory()->withPullRequest()->create(['thread_id' => $thread->id])
        : linearticketsRow(Thread::factory()->create());

    app(LinearIssueSync::class)->notify($task, NotificationType::Acknowledgment, 'On it.');
    expect($row->refresh()->agent_session_id)->toBeNull();

    app(LinearIssueSync::class)->notify($task, NotificationType::Result, 'Answered.');

    expect(linearticketsMoves())->toBe([])
        ->and($row->refresh()->agent_session_id)->toBe('opened-session');
})->with(['a pull request', 'another family']);

it('moves the ticket to cancelled only when the first Linear task of the root thread is cancelled, and always updates the session', function (string $case, array $moves): void {
    config()->set('yak.channels.linear.cancelled_state_id', 'configured-cancelled');
    $root = Thread::factory()->create();
    $thread = $case === 'sub-thread' ? Thread::factory()->child($root)->create() : $root;
    $task = linearticketsSyncTask($thread, ['source' => 'linear']);

    if ($case === 'follow-up from the web') {
        $task = linearticketsSyncTask($thread, ['source' => 'web', 'parent_task_id' => $task->id]);
    }

    linearticketsRow($root, ['origin' => $case === 'linked ticket' ? 'linked' : 'started_thread', 'agent_session_id' => 'session-a']);

    app(LinearIssueSync::class)->cancelled($task);

    expect(linearticketsMoves())->toBe($moves)
        ->and(linearticketsCalls('agentSessionUpdate'))->toBe(1);
})->with([
    ['first task', ['configured-cancelled']],
    ['sub-thread', []],
    ['follow-up from the web', []],
    ['linked ticket', []],
]);
