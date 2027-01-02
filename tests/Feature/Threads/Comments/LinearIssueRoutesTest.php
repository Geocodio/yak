<?php

use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\GitHubVisibility;
use App\Http\Resources\ThreadLinearIssuesData;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\AnswerThreadLinearIssueJob;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Jobs\Threads\RefreshThreadLinearIssuesJob;
use App\Jobs\Threads\UnlinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;

beforeEach(function (): void {
    Queue::fake();
});

it('searches Linear through a remote read, never in the request', function (): void {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();
    LinearOauthConnection::factory()->create();
    $node = fn (string $identifier): array => ['id' => "id-{$identifier}", 'identifier' => $identifier, 'title' => "Ticket {$identifier}", 'url' => "https://linear.app/t/issue/{$identifier}", 'team' => ['id' => 'team-1', 'key' => 'ENG', 'visibility' => 'public'], 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => null];
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => match (true) {
        str_contains($request->body(), 'broken') => Http::response('', 500),
        str_contains($request['query'], 'searchIssues') => Http::response(['data' => ['searchIssues' => ['nodes' => [$node('ENG-9')]]]]),
        default => Http::response(['data' => ['issue' => $node('ENG-7')]]),
    }]);
    $search = fn (string $query) => $this->getJson(route('threads.linear-issues.search', [$thread, 'q' => $query]))->assertOk();

    $search('  ')->assertJson(['state' => 'ready', 'data' => []]);
    foreach (['ENG-7', 'https://linear.app/t/issue/ENG-7', 'login bug', 'broken'] as $query) {
        $search($query)->assertJson(['state' => 'loading']);
    }
    Http::assertNothingSent();
    runRemoteReads();

    $search('ENG-7')->assertJson(['state' => 'ready', 'data' => [['identifier' => 'ENG-7', 'title' => 'Ticket ENG-7', 'url' => 'https://linear.app/t/issue/ENG-7', 'stateName' => 'Todo', 'stateType' => 'unstarted']]]);
    $search('login bug')->assertJsonPath('data.0.identifier', 'ENG-9');
    $search('broken')->assertJson(['state' => 'unreachable', 'data' => null])->assertJsonPath('error', fn ($error) => $error !== null);
});

it('queues one job for each ticket linked and unlinks through the family of a sub-thread', function (): void {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();
    $child = Thread::factory()->child($thread)->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id]);

    foreach (['ENG-7', 'ENG-7', 'eng-8'] as $issue) {
        $this->post(route('threads.linear-issues.store', $thread), ['issue' => $issue])->assertRedirect();
    }
    $row->update(['check_state' => 'asking']);
    $this->post(route('threads.linear-issues.answer', [$child, $row]), ['move' => true])->assertRedirect();
    $this->delete(route('threads.linear-issues.destroy', [$child, $row]))->assertRedirect();
    Queue::assertPushed(AnswerThreadLinearIssueJob::class, fn (AnswerThreadLinearIssueJob $job): bool => $job->rowId === $row->id);

    Queue::assertPushed(LinkThreadLinearIssueJob::class, 2);
    Queue::assertPushed(UnlinkThreadLinearIssueJob::class, fn (UnlinkThreadLinearIssueJob $job): bool => $job->rowId === $row->id);
    expect(ActionRun::query()->where('kind', 'like', 'linear-issue.link:%')->orderBy('id')->pluck('kind')->all())->toBe(['linear-issue.link:ENG-7', 'linear-issue.link:ENG-8'])
        ->and($row->fresh())->not->toBeNull();
});

it('lets only people who may see and drive the thread change its tickets, and only its own tickets', function (): void {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();
    $hidden = Thread::factory()->private()->create();
    $asking = ['check_state' => 'asking', 'refreshed_at' => now()];
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, ...$asking]);
    $hiddenRow = ThreadLinearIssue::factory()->create(['thread_id' => $hidden->id, ...$asking]);
    $settled = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id]);
    $preview = fn (Thread $of, string $identifier) => $this->getJson(route('threads.linear-issues.preview', [$of, $identifier]));
    $changes = fn (Thread $of, ThreadLinearIssue $ticket): array => [
        $this->getJson(route('threads.linear-issues.search', [$of, 'q' => 'x'])),
        $this->post(route('threads.linear-issues.store', $of), ['issue' => 'ENG-7']),
        $this->delete(route('threads.linear-issues.destroy', [$of, $ticket])),
        $this->post(route('threads.linear-issues.create', $of)),
        $this->post(route('threads.linear-issues.answer', [$of, $ticket]), ['move' => true]),
    ];

    $preview($thread, 'ENG-7')->assertNotFound(); // no connection
    LinearOauthConnection::factory()->create();

    foreach ($changes($hidden, $hiddenRow) as $response) {
        $response->assertNotFound();
    }
    $preview($hidden, 'ENG-7')->assertNotFound();
    $preview($thread, 'eng-7')->assertNotFound();
    $this->delete(route('threads.linear-issues.destroy', [$thread, $hiddenRow]))->assertNotFound();
    $this->post(route('threads.linear-issues.answer', [$thread, $hiddenRow]), ['move' => true])->assertNotFound();
    $this->post(route('threads.linear-issues.answer', [$thread, $settled]), ['move' => true])->assertNotFound();

    foreach (['', str_repeat('a', 301)] as $issue) {
        $this->post(route('threads.linear-issues.store', $thread), ['issue' => $issue])->assertSessionHasErrors('issue');
    }
    $this->post(route('threads.linear-issues.answer', [$thread, $row]))->assertSessionHasErrors('move');

    $this->partialMock(ThreadAccess::class, fn ($mock) => $mock->shouldReceive('canDrive')->andReturnFalse());
    foreach ($changes($thread, $row) as $response) {
        $response->assertForbidden();
    }
    Queue::assertNothingPushed();
    expect(ThreadLinearIssuesData::forFamily($thread, auth()->user(), new Collection, null)['canEdit'])->toBeFalse();

    // Reading a ticket needs only the right to read the thread.
    $preview($thread, 'ENG-7')->assertOk();
});

it('links as the person who clicked, not the owner of the thread', function (): void {
    [$owner, $clicker] = User::factory()->count(2)->create()->all();
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'created_by_user_id' => $owner->id]);

    $this->actingAs($clicker)->post(route('threads.linear-issues.store', $thread), ['issue' => 'ENG-7']);

    Queue::assertPushed(LinkThreadLinearIssueJob::class, fn (LinkThreadLinearIssueJob $job): bool => $job->userId === $clicker->id);
});

it('creates no ticket from an idea of a public repository', function (): void {
    LinearOauthConnection::factory()->create();
    $repository = Repository::factory()->create(['github_visibility' => GitHubVisibility::Public]);
    $idea = Thread::factory()->create(['is_idea' => true, 'repo' => $repository->slug]);
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');

    $this->actingAs(User::factory()->create())->post(route('threads.linear-issues.create', $idea))
        ->assertSessionHas('error', 'You cannot create tickets from this thread.');
});

it('creates a ticket through a message of the clicking person, only with a Linear connection', function (): void {
    $user = User::factory()->create();
    $thread = Thread::factory()->create();
    $sent = [];
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturnUsing(function ($to, $by, $input) use (&$sent): ThreadMessageResult {
        $sent = [$to->id, $by->id, $input->text, $input->queueWithoutRepository];

        return new ThreadMessageResult('sent', null, null);
    });

    $this->actingAs($user)->post(route('threads.linear-issues.create', $thread))->assertSessionHas('error', 'Linear is not connected.');
    expect(ThreadLinearIssuesData::forFamily($thread, $user, new Collection, null))->toMatchArray(['canEdit' => true, 'canCreate' => false]);
    LinearOauthConnection::factory()->create();
    $this->post(route('threads.linear-issues.create', $thread))->assertRedirect()->assertSessionMissing('startedRunId');

    expect($sent)->toBe([$thread->id, $user->id, 'Create a Linear ticket from this work.', true]);
});

it('shows the tickets, the held one and the team keys on the page, and queues the answer', function (): void {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();
    LinearOauthConnection::factory()->create();
    $row = ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'check_state' => 'asking', 'state_name' => 'Done', 'state_type' => 'completed', 'refreshed_at' => now(), 'attachment_id' => 'att-1']);
    Http::fake(['api.linear.app/graphql' => Http::response(['data' => ['organization' => ['urlKey' => 'acme'], 'teams' => ['nodes' => [['key' => 'ENG'], ['key' => 'INF']]]]])]);
    $page = fn (Closure $check) => $this->get(route('threads.show', $thread))->assertInertia($check);

    $page(fn (AssertableInertia $props) => $props->missing('linearMentions'));
    Http::assertNothingSent();
    runRemoteReads();

    $page(fn (AssertableInertia $props) => $props
        ->where('familyLinearIssues.canEdit', true)
        ->where('familyLinearIssues.canCreate', true)
        ->where('familyLinearIssues.issues.0.rowId', $row->id)
        ->where('linearIssueCheck', ['rowId' => $row->id, 'identifier' => $row->identifier, 'stateName' => 'Done', 'assigneeName' => null])
        ->where('linearMentions', ['issueUrl' => 'https://linear.app/acme/issue/', 'teamKeys' => ['ENG', 'INF']]));
    Queue::assertNotPushed(RefreshThreadLinearIssuesJob::class);

    $this->post(route('threads.linear-issues.answer', [$thread, $row]), ['move' => false])->assertRedirect();
    Queue::assertPushed(AnswerThreadLinearIssueJob::class, fn (AnswerThreadLinearIssueJob $job): bool => $job->rowId === $row->id && $job->moveIt === false);

    (new AnswerThreadLinearIssueJob(ActionRun::query()->latest('id')->value('id'), $row->id, false))->handle();

    expect($row->fresh()->check_state)->toBe('left')
        ->and(ThreadLinearIssuesData::check(app(ThreadLinearIssues::class)->forThread($thread)))->toBeNull();

    $row->fresh()->update(['check_state' => 'asking']);
    $this->post(route('threads.linear-issues.answer', [$thread, $row]), ['move' => true])->assertRedirect();
    Queue::assertPushed(AnswerThreadLinearIssueJob::class, fn (AnswerThreadLinearIssueJob $job): bool => $job->moveIt === true);
});

it('previews tickets through remote reads and tells a missing ticket from a Linear that does not answer', function (): void {
    $this->actingAs(User::factory()->create());
    $thread = Thread::factory()->create();
    LinearOauthConnection::factory()->create();
    $full = ['id' => 'id-7', 'identifier' => 'ENG-7', 'url' => 'https://linear.app/t/issue/ENG-7', 'team' => ['key' => 'ENG', 'visibility' => 'public'], 'title' => 'Show the limits', 'description' => "<!-- linear:callout -->\n> [!NOTE]\n> Each **library** hides them.", 'priority' => 2, 'priorityLabel' => 'High', 'estimate' => 3, 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-12-01T09:00:00.000Z', 'state' => ['name' => 'Todo', 'type' => 'unstarted'], 'assignee' => ['name' => 'Jane Cooper'], 'labels' => ['nodes' => [['name' => 'Feature']]]];
    $bare = ['id' => 'id-8', 'identifier' => 'ENG-8', 'url' => 'https://linear.app/t/issue/ENG-8', 'team' => ['key' => 'ENG', 'visibility' => 'public'], 'title' => 'Bare', 'description' => null, 'priority' => 0, 'priorityLabel' => 'No priority', 'estimate' => null, 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-10-26T09:00:00.000Z', 'state' => null, 'assignee' => null, 'labels' => ['nodes' => []]];
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => match ($request['variables']['id']) {
        'ENG-7' => Http::response(['data' => ['issue' => $full]]),
        'ENG-8' => Http::response(['data' => ['issue' => $bare]]),
        'ENG-9' => Http::response(['errors' => [['message' => 'Entity not found: Issue']]], 400),
        default => Http::response(['errors' => [['message' => 'Internal error']]], 500),
    }]);
    $preview = fn (string $identifier, array $query = []) => $this->getJson(route('threads.linear-issues.preview', [$thread, $identifier, ...$query]))->assertOk();

    foreach (['ENG-7', 'ENG-8', 'ENG-9', 'ENG-10'] as $identifier) {
        $preview($identifier)->assertJson(['state' => 'loading', 'data' => null]);
    }
    Http::assertNothingSent();
    runRemoteReads();

    $preview('ENG-7')->assertJsonPath('state', 'ready')->assertJsonPath('data', [
        'identifier' => 'ENG-7', 'title' => 'Show the limits', 'stateName' => 'Todo', 'stateType' => 'unstarted', 'priorityLabel' => 'High', 'assigneeName' => 'Jane Cooper', 'estimate' => 3,
        'labels' => ['Feature'], 'excerpt' => 'Each library hides them.', 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-12-01T09:00:00.000Z',
    ]);
    $preview('ENG-8')->assertJsonPath('data.priorityLabel', null)->assertJsonPath('data.assigneeName', null)->assertJsonPath('data.excerpt', '');
    $preview('ENG-9')->assertJson(['state' => 'ready', 'data' => null]);
    $preview('ENG-10')->assertJson(['state' => 'unreachable', 'data' => null]);
    Queue::assertCount(4);
    // A hover card is read by one person, so only that person's page reloads.
    Queue::assertPushed(RefreshRemoteReadJob::class, fn (RefreshRemoteReadJob $job): bool => $job->audience->kind === 'user' && $job->audience->id === auth()->id());
    $preview('ENG-10', ['retry' => 1])->assertJson(['state' => 'loading']);
});

it('reads and links a ticket for the person who asks', function (): void {
    [$member, $other] = User::factory()->count(2)->create()->all();
    $thread = Thread::factory()->create();
    LinearOauthConnection::factory()->create();
    $issue = ['id' => 'id-7', 'identifier' => 'SEC-7', 'title' => 'Rotate the keys', 'url' => 'https://linear.app/t/issue/SEC-7', 'description' => 'Every quarter.', 'priority' => 0, 'createdAt' => '2026-10-26T09:00:00.000Z', 'updatedAt' => '2026-10-26T09:00:00.000Z', 'team' => ['id' => 'team-2', 'key' => 'SEC', 'visibility' => 'private']];
    $team = ['id' => 'team-2', 'key' => 'SEC', 'name' => 'Security', 'visibility' => 'private', 'cyclesEnabled' => false, 'activeCycle' => null, 'cycles' => ['nodes' => []], 'states' => ['nodes' => []]];
    $page = ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => []];
    Http::fake(['api.linear.app/graphql' => fn (Request $request) => Http::response(['data' => match (true) {
        str_contains($request['query'], 'organization') => ['organization' => ['urlKey' => 't'], 'users' => ['nodes' => [['id' => 'person', 'name' => 'Person', 'teams' => ['nodes' => $request['variables']['email'] === $member->email ? [$team] : []]]]]],
        str_contains($request['query'], 'mine:') => ['mine' => $page, 'done' => $page, 'free' => $page, 'rest' => $page],
        str_contains($request['query'], 'searchIssues') => ['searchIssues' => ['nodes' => [$issue]]],
        str_contains($request['query'], 'attachmentCreate') => ['attachmentCreate' => ['success' => true, 'attachment' => ['id' => 'att-1']]],
        default => ['issue' => $issue],
    }])]);
    $read = function (User $person) use ($thread): array {
        $this->actingAs($person);
        $urls = [
            route('threads.linear-issues.search', [$thread, 'q' => 'SEC-7']),
            route('threads.linear-issues.search', [$thread, 'q' => 'rotate']),
            route('threads.linear-issues.preview', [$thread, 'SEC-7']),
        ];
        foreach ($urls as $url) {
            $this->getJson($url)->assertJson(['state' => 'loading', 'data' => null]);
        }
        runRemoteReads();

        return array_map(fn (string $url): mixed => $this->getJson($url)->assertJsonPath('state', 'ready')->json('data'), $urls);
    };
    $link = function (User $person) use ($thread): ActionRun {
        $run = ActionRun::create(['subject_type' => $thread->getMorphClass(), 'subject_id' => $thread->id, 'kind' => LinkThreadLinearIssueJob::kindFor('SEC-7'), 'status' => 'pending', 'heartbeat_at' => now()]);
        (new LinkThreadLinearIssueJob($run->id, $thread->id, $person->id, 'SEC-7'))->handle();

        return $run->refresh();
    };

    [$byName, $byWord, $preview] = $read($member);
    expect([$byName[0]['identifier'], $byWord[0]['identifier'], $preview['excerpt']])->toBe(['SEC-7', 'SEC-7', 'Every quarter.'])
        ->and($read($other))->toBe([[], [], null])
        ->and($link($other)->message)->toBe('Linear has no ticket for that reference.')
        ->and(ThreadLinearIssue::query()->count())->toBe(0)
        ->and($link($member)->status)->toBe('done');
});
