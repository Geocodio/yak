<?php

use App\DataTransferObjects\ThreadMessageResult;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\AnswerThreadLinearIssueJob;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Jobs\Threads\RefreshThreadLinearIssuesJob;
use App\Jobs\Threads\UnlinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

function linearNode(string $identifier = 'ENG-7', string $stateType = 'unstarted'): array
{
    return ['id' => "id-{$identifier}", 'identifier' => $identifier, 'title' => "Ticket {$identifier}", 'url' => "https://linear.app/t/issue/{$identifier}", 'team' => ['id' => 'team-1'], 'state' => ['name' => 'Todo', 'type' => $stateType], 'assignee' => null];
}

beforeEach(function (): void {
    $this->user = User::factory()->create();
    $this->thread = Thread::factory()->create();
    Http::preventStrayRequests();
});

it('resolves identifiers and links through a remote read that never calls Linear in the request', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'ENG-7']))
        ->assertOk()->assertJson(['state' => 'loading']);
    Queue::assertPushed(RefreshRemoteReadJob::class);

    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => Http::response(str_contains($request['query'], 'searchIssues')
        ? ['data' => ['searchIssues' => ['nodes' => [linearNode('ENG-9')]]]]
        : ['data' => ['issue' => linearNode('ENG-7')]])]);
    Queue::pushed(RefreshRemoteReadJob::class)->first()->handle();

    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'ENG-7']))
        ->assertJson(['state' => 'ready', 'data' => [['identifier' => 'ENG-7', 'title' => 'Ticket ENG-7', 'url' => 'https://linear.app/t/issue/ENG-7', 'stateName' => 'Todo', 'stateType' => 'unstarted']]]);

    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'https://linear.app/t/issue/ENG-7']))->assertJson(['state' => 'loading']);
    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'login bug']))->assertJson(['state' => 'loading']);
    Queue::pushed(RefreshRemoteReadJob::class)->last()->handle();
    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'login bug']))->assertJsonPath('data.0.identifier', 'ENG-9');

    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => '  ']))->assertJson(['state' => 'ready', 'data' => []]);
});

it('queues linking and unlinking for people who can drive the thread', function (): void {
    Queue::fake();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id]);

    $this->actingAs($this->user)->post(route('threads.linear-issues.store', $this->thread), ['issue' => 'ENG-7'])->assertRedirect();
    $this->actingAs($this->user)->post(route('threads.linear-issues.store', $this->thread), ['issue' => 'ENG-7']);
    $this->delete(route('threads.linear-issues.destroy', [$this->thread, $row]))->assertRedirect();

    Queue::assertPushed(LinkThreadLinearIssueJob::class, 1);
    Queue::assertPushed(UnlinkThreadLinearIssueJob::class, fn ($job) => $job->rowId === $row->id);
    expect(ActionRun::query()->where('kind', LinkThreadLinearIssueJob::kindFor('ENG-7'))->count())->toBe(1)
        ->and($row->fresh())->not->toBeNull();
});

it('starts a run and a job for each ticket picked, even while the first is still linking', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->post(route('threads.linear-issues.store', $this->thread), ['issue' => 'ENG-7'])->assertRedirect();
    $this->actingAs($this->user)->post(route('threads.linear-issues.store', $this->thread), ['issue' => 'eng-8'])->assertRedirect();

    Queue::assertPushed(LinkThreadLinearIssueJob::class, 2);
    expect(ActionRun::query()->pluck('kind')->all())->toEqualCanonicalizing(['linear-issue.link:ENG-7', 'linear-issue.link:ENG-8']);
});

it('links the ticket and adds the thread link when the job runs', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => Http::response(str_contains($request['query'], 'attachmentCreate')
        ? ['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'att-1']]]]
        : ['data' => ['issue' => linearNode('ENG-7', 'started')]])]);
    $run = ActionRun::create(['subject_type' => $this->thread->getMorphClass(), 'subject_id' => $this->thread->id, 'kind' => LinkThreadLinearIssueJob::kindFor('ENG-7'), 'status' => 'pending', 'heartbeat_at' => now()]);

    (new LinkThreadLinearIssueJob($run->id, $this->thread->id, $this->user->id, 'ENG-7'))->handle();

    $row = ThreadLinearIssue::query()->where('thread_id', $this->thread->id)->sole();
    expect($row->identifier)->toBe('ENG-7')->and($row->origin)->toBe('linked')->and($row->attachment_id)->toBe('att-1')
        ->and($run->refresh()->status)->toBe('done');
});

it('fails the run when Linear has no such ticket', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => null]])]);
    $run = ActionRun::create(['subject_type' => $this->thread->getMorphClass(), 'subject_id' => $this->thread->id, 'kind' => LinkThreadLinearIssueJob::kindFor('ENG-7'), 'status' => 'pending', 'heartbeat_at' => now()]);

    (new LinkThreadLinearIssueJob($run->id, $this->thread->id, $this->user->id, 'ENG-404'))->handle();

    expect(ThreadLinearIssue::query()->count())->toBe(0)->and($run->refresh()->status)->toBe('failed');
});

it('fails the run with an unreachable message when Linear cannot be reached', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response('', 500)]);
    $run = ActionRun::create(['subject_type' => $this->thread->getMorphClass(), 'subject_id' => $this->thread->id, 'kind' => LinkThreadLinearIssueJob::kindFor('ENG-7'), 'status' => 'pending', 'heartbeat_at' => now()]);

    (new LinkThreadLinearIssueJob($run->id, $this->thread->id, $this->user->id, 'ENG-7'))->handle();

    expect($run->refresh()->status)->toBe('failed')->and($run->refresh()->message)->toContain('could not be reached');
});

it('removes the attachment and the row when the unlink job runs', function (): void {
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['attachmentDelete' => ['success' => true]]])]);
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'attachment_id' => 'att-1']);
    $run = ActionRun::create(['subject_type' => $this->thread->getMorphClass(), 'subject_id' => $this->thread->id, 'kind' => UnlinkThreadLinearIssueJob::kindFor($row->id), 'status' => 'pending', 'heartbeat_at' => now()]);

    (new UnlinkThreadLinearIssueJob($run->id, $row->id))->handle();

    expect(ThreadLinearIssue::query()->count())->toBe(0);
    Http::assertSent(fn (Request $request): bool => ($request['variables']['id'] ?? null) === 'att-1');
});

it('refuses a person who cannot see the thread', function (): void {
    Queue::fake();
    $hidden = Thread::factory()->private(User::factory()->create())->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $hidden->id]);

    $this->actingAs($this->user);
    $this->getJson(route('threads.linear-issues.search', [$hidden, 'q' => 'x']))->assertNotFound();
    $this->post(route('threads.linear-issues.store', $hidden), ['issue' => 'ENG-7'])->assertNotFound();
    $this->delete(route('threads.linear-issues.destroy', [$hidden, $row]))->assertNotFound();
    $this->post(route('threads.linear-issues.create', $hidden))->assertNotFound();
    $this->post(route('threads.linear-issues.answer', [$hidden, $row]), ['move' => true])->assertNotFound();

    Queue::assertNothingPushed();
});

it('does not unlink a ticket of another thread', function (): void {
    Queue::fake();
    $other = ThreadLinearIssue::factory()->create();

    $this->actingAs($this->user)->delete(route('threads.linear-issues.destroy', [$this->thread, $other]))->assertNotFound();

    Queue::assertNothingPushed();
});

it('queues the create message as the clicking person', function (): void {
    LinearOauthConnection::factory()->create();
    $sent = null;
    $this->mock(ThreadMessageSender::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('send')->once()->andReturnUsing(function ($thread, $user, $input) use (&$sent) {
            $sent = [$thread->id, $user->id, $input->text, $input->queueWithoutRepository];

            return new ThreadMessageResult('sent', null, null);
        });
    });

    $this->actingAs($this->user)->post(route('threads.linear-issues.create', $this->thread))->assertRedirect();

    expect($sent)->toBe([$this->thread->id, $this->user->id, 'Create a Linear ticket from this work.', true]);
});

it('disables create without a Linear connection', function (): void {
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');

    $this->actingAs($this->user)->post(route('threads.linear-issues.create', $this->thread))->assertSessionHas('error');
    $this->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('familyLinearIssues.canCreate', false)->where('familyLinearIssues.canEdit', true));
});

it('sends a null state name, not an empty one, when Linear gave none', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'check_state' => 'asking', 'state_name' => null, 'state_type' => null, 'refreshed_at' => now()]);

    $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page->where('linearIssueCheck.stateName', null));
});

it('answers the check and shows it on the page', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'check_state' => 'asking', 'state_name' => 'Done', 'state_type' => 'completed', 'refreshed_at' => now()]);

    $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('familyLinearIssues.canCreate', true)
        ->where('familyLinearIssues.issues.0.rowId', $row->id)
        ->where('linearIssueCheck', ['rowId' => $row->id, 'identifier' => $row->identifier, 'stateName' => 'Done', 'assigneeName' => null]));
    Queue::assertNotPushed(RefreshThreadLinearIssuesJob::class);

    $this->post(route('threads.linear-issues.answer', [$this->thread, $row]), ['move' => false])->assertRedirect();
    Queue::assertPushed(AnswerThreadLinearIssueJob::class, fn ($job) => $job->rowId === $row->id && $job->moveIt === false);

    (new AnswerThreadLinearIssueJob(ActionRun::query()->latest('id')->value('id'), $row->id, false))->handle();
    expect($row->fresh()->check_state)->toBe('left');
    $this->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page->where('linearIssueCheck', null));
});

it('queues a refresh for stale tickets and does the reading in the job', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    $stale = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'refreshed_at' => now()->subMinutes(5)]);
    $gone = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '22222222-2222-4222-8222-222222222222', 'refreshed_at' => now()->subMinutes(5)]);

    $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertOk();
    Queue::assertPushed(RefreshThreadLinearIssuesJob::class, fn ($job) => $job->rootThreadId === $this->thread->id);

    Http::fake(['api.linear.app/graphql' => fn (Request $request) => Http::response(['data' => ['issue' => $request['variables']['id'] === '22222222-2222-4222-8222-222222222222' ? null : linearNode('ENG-7', 'completed')]])]);
    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect($stale->fresh()->state_type)->toBe('completed')->and($stale->fresh()->refreshed_at->gt(now()->subMinute()))->toBeTrue()
        ->and($gone->fresh())->toBeNull();
});

it('keeps a ticket when Linear fails to answer and unlinks it only when Linear says it is gone', function (mixed $response, bool $isKept): void {
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'refreshed_at' => now()->subMinutes(5)]);
    Http::fake(['api.linear.app/graphql' => $response]);

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect(ThreadLinearIssue::query()->whereKey($row->id)->exists())->toBe($isKept);
})->with([
    'server error' => [fn () => Http::response('', 500), true],
    'graphql errors' => [fn () => Http::response(['data' => null, 'errors' => [['message' => 'Rate limited']]]), true],
    'connection failure' => [fn () => throw new ConnectionException('timeout'), true],
    'ticket is gone' => [fn () => Http::response(['data' => ['issue' => null]]), false],
]);

it('shows a failed search as unreachable instead of an empty result', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response('', 500)]);
    $url = route('threads.linear-issues.search', [$this->thread, 'q' => 'login bug']);

    $this->actingAs($this->user)->getJson($url);
    Queue::pushed(RefreshRemoteReadJob::class)->first()->handle();

    $this->getJson($url)->assertJson(['state' => 'unreachable', 'data' => null])->assertJsonPath('error', fn ($error) => $error !== null);
});

it('answers 403 to a person who can view but cannot drive the thread', function (): void {
    Queue::fake();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id]);
    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());

    $this->actingAs($this->user);
    $this->getJson(route('threads.linear-issues.search', [$this->thread, 'q' => 'x']))->assertForbidden();
    $this->delete(route('threads.linear-issues.destroy', [$this->thread, $row]))->assertForbidden();
    $this->post(route('threads.linear-issues.create', $this->thread))->assertForbidden();

    Queue::assertNothingPushed();
});

it('stamps a ticket Linear could not answer for, so the page does not reload in a loop', function (): void {
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'refreshed_at' => now()->subMinutes(5), 'attachment_id' => 'attachment-1']);
    $revision = $this->thread->fresh()->page_revision;
    Http::fake(['api.linear.app/graphql' => Http::response('', 500)]);

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect($row->fresh()->refreshed_at->gt(now()->subMinute()))->toBeTrue()
        ->and($this->thread->fresh()->page_revision)->toBe($revision);
});

it('unlinks a ticket when Linear answers with an entity-not-found error', function (): void {
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'refreshed_at' => now()->subMinutes(5)]);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => null, 'errors' => [['message' => 'Entity not found: Issue']]])]);

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect(ThreadLinearIssue::query()->whereKey($row->id)->exists())->toBeFalse()
        ->and($this->thread->fresh()->page_revision)->toBeGreaterThan(0);
});

it('reloads open pages only when a ticket changed', function (): void {
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'identifier' => 'ENG-7', 'title' => 'Ticket ENG-7', 'url' => 'https://linear.app/t/issue/ENG-7', 'team_id' => 'team-1', 'state_name' => 'Todo', 'state_type' => 'unstarted', 'refreshed_at' => now()->subMinutes(5), 'attachment_id' => 'attachment-1']);
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['data' => ['issue' => linearNode('ENG-7', 'unstarted')]])
        ->push(['data' => ['issue' => linearNode('ENG-7', 'completed')]]),
    ]);
    $revision = $this->thread->fresh()->page_revision;

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect($this->thread->fresh()->page_revision)->toBe($revision);

    $row->forceFill(['refreshed_at' => now()->subMinutes(10)])->save();

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect($this->thread->fresh()->page_revision)->toBe($revision + 1);
});

it('retries a thread link that failed earlier unless the ticket is held', function (): void {
    LinearOauthConnection::factory()->create();
    $open = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '11111111-1111-4111-8111-111111111111', 'identifier' => 'ENG-7', 'refreshed_at' => now()->subMinutes(5), 'attachment_id' => null]);
    $held = ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => '22222222-2222-4222-8222-222222222222', 'identifier' => 'ENG-8', 'refreshed_at' => now()->subMinutes(5), 'attachment_id' => null, 'check_state' => 'asking']);
    Http::fake(fn (Request $request) => str_contains($request['query'], 'attachmentCreate')
        ? Http::response(['data' => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'attachment-9']]]])
        : Http::response(['data' => ['issue' => linearNode('ENG-7')]]));

    app()->call([new RefreshThreadLinearIssuesJob($this->thread->id), 'handle']);

    expect($open->fresh()->attachment_id)->toBe('attachment-9')
        ->and($held->fresh()->attachment_id)->toBeNull();
});

it('gives the page the workspace team keys once a job has read them', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['organization' => ['urlKey' => 'acme'], 'teams' => ['nodes' => [['key' => 'ENG'], ['key' => 'INF']]]]])]);

    $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('linearMentions'));
    Http::assertNothingSent();
    runRemoteReads();

    $this->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page
        ->where('linearMentions', ['issueUrl' => 'https://linear.app/acme/issue/', 'teamKeys' => ['ENG', 'INF']]));
});

it('leaves the team keys out without a connection or when Linear refuses', function (): void {
    Queue::fake();
    $this->actingAs($this->user)->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('linearMentions'));
    Queue::assertNotPushed(RefreshRemoteReadJob::class);

    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['errors' => [['message' => 'Rate limited']]], 400)]);
    $this->get(route('threads.show', $this->thread));
    runRemoteReads();
    $this->get(route('threads.show', $this->thread))->assertInertia(fn (AssertableInertia $page) => $page->missing('linearMentions'));
});

it('previews a ticket through a remote read that never calls Linear in the request', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => [
        'identifier' => 'ENG-7', 'title' => 'Show the limits', 'description' => "<!-- linear:callout -->\n> [!NOTE]\n> Each **library** hides them.", 'priority' => 2, 'priorityLabel' => 'High', 'estimate' => 3,
        'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-12-01T09:00:00.000Z', 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => ['name' => 'Jane Cooper'], 'labels' => ['nodes' => [['name' => 'Feature']]],
    ]]])]);
    $url = route('threads.linear-issues.preview', [$this->thread, 'ENG-7']);

    $this->actingAs($this->user)->getJson($url)->assertOk()->assertJson(['state' => 'loading', 'data' => null]);
    Http::assertNothingSent();
    runRemoteReads();

    $this->getJson($url)->assertJsonPath('state', 'ready')->assertJsonPath('data', [
        'identifier' => 'ENG-7', 'title' => 'Show the limits', 'stateName' => 'Todo', 'stateType' => 'unstarted', 'priorityLabel' => 'High', 'assigneeName' => 'Jane Cooper', 'estimate' => 3,
        'labels' => ['Feature'], 'excerpt' => 'Each library hides them.', 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-12-01T09:00:00.000Z',
    ]);
});

it('previews a ticket that has only a title', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['issue' => ['identifier' => 'ENG-8', 'title' => 'Bare', 'description' => null, 'priority' => 0, 'priorityLabel' => 'No priority', 'estimate' => null, 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-10-26T09:00:00.000Z', 'state' => null, 'assignee' => null, 'labels' => ['nodes' => []]]]])]);

    $this->actingAs($this->user)->getJson(route('threads.linear-issues.preview', [$this->thread, 'ENG-8']));
    runRemoteReads();

    $this->getJson(route('threads.linear-issues.preview', [$this->thread, 'ENG-8']))
        ->assertJsonPath('data.priorityLabel', null)->assertJsonPath('data.assigneeName', null)->assertJsonPath('data.excerpt', '');
});

it('tells a ticket that does not exist from a Linear that does not answer, and retries only when asked', function (): void {
    Queue::fake();
    LinearOauthConnection::factory()->create();
    Http::fake(['api.linear.app/graphql' => Http::sequence()
        ->push(['errors' => [['message' => 'Entity not found: Issue']]], 400)
        ->push(['errors' => [['message' => 'Internal error']]], 500)]);
    $gone = route('threads.linear-issues.preview', [$this->thread, 'ENG-9']);
    $failed = route('threads.linear-issues.preview', [$this->thread, 'ENG-10']);

    $this->actingAs($this->user)->getJson($gone);
    $this->getJson($failed);
    runRemoteReads();

    $this->getJson($gone)->assertJson(['state' => 'ready', 'data' => null]);
    $this->getJson($failed)->assertJson(['state' => 'unreachable', 'data' => null]);
    Queue::assertPushed(RefreshRemoteReadJob::class, 2);
    $this->getJson($failed . '?retry=1')->assertJson(['state' => 'loading']);
});

it('previews nothing for a hidden thread or without a connection', function (): void {
    Queue::fake();
    $this->actingAs($this->user)->getJson(route('threads.linear-issues.preview', [$this->thread, 'ENG-7']))->assertNotFound();

    LinearOauthConnection::factory()->create();
    $hidden = Thread::factory()->create(['visibility' => 'private', 'created_by_user_id' => User::factory()->create()->id]);
    $this->getJson(route('threads.linear-issues.preview', [$hidden, 'ENG-7']))->assertNotFound();
    Queue::assertNotPushed(RefreshRemoteReadJob::class);
});
