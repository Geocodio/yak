<?php

use App\DataTransferObjects\LinearIssueSnapshot;
use App\DataTransferObjects\LinearProjectSnapshot;
use App\Enums\ThreadVisibility;
use App\Exceptions\ThreadActionRefused;
use App\Jobs\Projects\CatchUpLinearProjectsJob;
use App\Jobs\Projects\FollowLinearProjectJob;
use App\Jobs\Projects\SyncLinearProjectJob;
use App\Models\Project;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Projects\LinearProjectFollower;
use App\Services\Projects\LinearProjects;
use App\Services\Projects\ProjectMoves;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function (): void {
    Mail::fake();
    $this->secret = enableLinearChannel();
    linearConnection();
    $this->owner = User::factory()->create(['email' => 'owner@example.com']);
    $this->search = Project::factory()->inLinear('lin-search')->create(['name' => 'Search']);
    $this->billing = Project::factory()->inLinear('lin-billing')->create(['name' => 'Usage billing']);
    $this->thread = Thread::factory()->create(['created_by_user_id' => $this->owner->id, 'owner_user_id' => $this->owner->id]);
    $this->linear = (object) ['issues' => [], 'projects' => [], 'isDown' => false];
    Http::fake(fn (Request $request) => answerAsLinear($request, $this->linear));
});

function linearProjectNode(?string $id, string $status = 'started', string $visibility = 'public'): ?array
{
    return $id === null ? null : ['id' => $id, 'name' => "Name of {$id}", 'url' => "https://linear.app/acme/project/{$id}", 'status' => ['type' => $status], 'teams' => ['nodes' => [['visibility' => $visibility]]]];
}

function answerAsLinear(Request $request, object $linear): mixed
{
    if ($linear->isDown) {
        return Http::response([], 503);
    }

    $query = (string) $request['query'];
    $variables = $request['variables'] ?? [];

    return Http::response(['data' => match (true) {
        str_contains($query, 'history(first') => ['issue' => isset($linear->issues[$variables['id']]) ? ['id' => $variables['id'], ...$linear->issues[$variables['id']]] : null],
        str_contains($query, 'issues(first') => ['issues' => ['nodes' => array_values(array_map(fn (string $id): array => ['id' => $id, 'project' => $linear->issues[$id]['project']], array_intersect($variables['ids'], array_keys($linear->issues))))]],
        str_contains($query, 'projects(first') => ['projects' => ['pageInfo' => ['hasNextPage' => false, 'endCursor' => null], 'nodes' => array_values(array_filter($linear->projects, fn (array $node): bool => ! isset($variables['filter']['id']) || in_array($node['id'], $variables['filter']['id']['in'], true)))]],
        default => [],
    }]);
}

/** Linear has the ticket in this project now. */
function linearHas(string $issueId, ?string $projectId, string $by = 'owner@example.com', string $status = 'started', string $visibility = 'public'): void
{
    test()->linear->issues[$issueId] = [
        'project' => linearProjectNode($projectId, $status, $visibility),
        'history' => ['nodes' => [
            ['createdAt' => '2026-01-01T10:00:00Z', 'fromProjectId' => null, 'toProjectId' => 'lin-older', 'actor' => ['email' => 'nobody@example.com']],
            ['createdAt' => '2026-01-01T11:00:00Z', 'fromProjectId' => 'lin-older', 'toProjectId' => $projectId, 'actor' => ['email' => $by]],
            ['createdAt' => '2026-01-01T12:00:00Z', 'fromProjectId' => null, 'toProjectId' => null, 'actor' => ['email' => 'renamed@example.com']],
        ]],
    ];
}

function addTicket(Thread $thread, string $issueId): ThreadLinearIssue
{
    return app(ThreadLinearIssues::class)->link($thread, new LinearIssueSnapshot($issueId, strtoupper($issueId), 'A ticket', 'https://linear.app/acme/issue/ENG-1'), 'linked', test()->owner);
}

/** Linear says that the project of the ticket changed. */
function linearSaysMoved(string $issueId): void
{
    postLinearWebhook((string) json_encode(['action' => 'update', 'type' => 'Issue', 'organizationId' => TEST_WORKSPACE_ID, 'data' => ['id' => $issueId], 'updatedFrom' => ['projectId' => 'lin-older']]), test()->secret, 'Issue')->assertOk();
}

it('joins the project of its ticket and follows when the ticket moves', function (): void {
    linearHas('eng-1', 'lin-search');
    addTicket($this->thread, 'eng-1');
    expect($this->thread->refresh()->project_id)->toBe($this->search->id);

    linearHas('eng-1', 'lin-billing');
    linearSaysMoved('eng-1');
    expect($this->thread->refresh()->project_id)->toBe($this->billing->id);

    linearHas('eng-1', null);
    linearSaysMoved('eng-1');
    expect($this->thread->refresh()->project_id)->toBeNull();
});

it('leaves the project when its ticket goes to a Linear project that Yak does not follow', function (string $status, string $visibility): void {
    linearHas('eng-1', 'lin-search');
    addTicket($this->thread, 'eng-1');

    linearHas('eng-1', 'lin-other', status: $status, visibility: $visibility);
    linearSaysMoved('eng-1');

    expect($this->thread->refresh()->project_id)->toBeNull()
        ->and(Project::query()->where('linear_project_id', 'lin-other')->exists())->toBeFalse();
})->with(['completed' => ['completed', 'public'], 'private' => ['started', 'private']]);

it('keeps a ticket when the queue is down', function (): void {
    Queue::shouldReceive('connection')->andThrow(new RuntimeException('The queue is down.'));

    expect(addTicket($this->thread, 'eng-1')->exists)->toBeTrue();
});

it('leaves a thread where a person put it when an old event arrives', function (): void {
    linearHas('eng-1', 'lin-search');
    addTicket($this->thread, 'eng-1');
    app(ProjectMoves::class)->move($this->thread, $this->billing, $this->owner);

    linearSaysMoved('eng-1');
    (new CatchUpLinearProjectsJob)->handle(app(LinearProjectFollower::class));

    expect($this->thread->refresh()->project_id)->toBe($this->billing->id);
});

it('lets the ticket that was added last decide', function (?string $secondProject, string $expected): void {
    linearHas('eng-1', 'lin-search');
    linearHas('eng-2', $secondProject);
    addTicket($this->thread, 'eng-1');
    addTicket($this->thread, 'eng-2');
    expect($this->thread->refresh()->currentProject()?->name)->toBe($expected);

    linearHas('eng-1', 'lin-other');
    linearSaysMoved('eng-1');
    expect($this->thread->refresh()->currentProject()?->name)->toBe($expected);
})->with(['in another project' => ['lin-billing', 'Usage billing'], 'in no project' => [null, 'Search']]);

it('makes a project of a Linear project that Yak does not have, except of one that is over or private', function (string $status, string $visibility, bool $isMade): void {
    linearHas('eng-1', 'lin-new', status: $status, visibility: $visibility);
    $row = addTicket($this->thread, 'eng-1');

    expect(Project::query()->where('linear_project_id', 'lin-new')->value('name'))->toBe($isMade ? 'Name of lin-new' : null)
        ->and($this->thread->refresh()->project_id !== null)->toBe($isMade)
        ->and($row->refresh()->linear_project_name)->toBe($visibility === 'public' ? 'Name of lin-new' : null);
})->with([['started', 'public', true], ['completed', 'public', false], ['canceled', 'public', false], ['started', 'private', false]]);

it('never opens a private thread because of a teammate', function (string $mover, ThreadVisibility $expected): void {
    $this->thread->update(['visibility' => ThreadVisibility::Private]);
    linearHas('eng-1', null);
    addTicket($this->thread, 'eng-1');

    linearHas('eng-1', 'lin-search', $mover);
    linearSaysMoved('eng-1');

    expect($this->thread->refresh()->visibility)->toBe($expected);
})->with([['owner@example.com', ThreadVisibility::Team], ['teammate@example.com', ThreadVisibility::Private]]);

it('moves nothing for tickets from before projects, but knows where they are for a link', function (): void {
    linearHas('eng-1', 'lin-new');
    linearHas('eng-2', 'lin-new');
    ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => 'eng-1']);
    $closed = Thread::factory()->create(['status' => 'closed']);
    ThreadLinearIssue::factory()->create(['thread_id' => $closed->id, 'linear_issue_id' => 'eng-2', 'linear_project_id' => 'lin-new']);
    dispatch_sync(new CatchUpLinearProjectsJob);
    expect($this->thread->refresh()->project_id)->toBeNull();

    $project = Project::factory()->create();
    $linear = LinearProjectSnapshot::fromGraphql(linearProjectNode('lin-new'));
    expect(app(LinearProjects::class)->link($project, $linear, $this->owner)['joined'])->toBe(1)
        ->and($this->thread->refresh()->project_id)->toBe($project->id)
        ->and($closed->refresh()->project_id)->toBeNull()
        ->and(fn () => app(LinearProjects::class)->link(Project::factory()->create(), $linear, $this->owner))->toThrow(ThreadActionRefused::class, 'belongs to the project');
});

it('leaves threads where they are while Linear is down, says since when, and catches up', function (): void {
    linearHas('eng-1', 'lin-search');
    addTicket($this->thread, 'eng-1');
    linearHas('eng-1', 'lin-billing');
    $this->linear->isDown = true;
    $since = now();
    linearSaysMoved('eng-1');
    $this->travel(20)->minutes();
    dispatch_sync(new CatchUpLinearProjectsJob);
    expect($this->thread->refresh()->project_id)->toBe($this->search->id)
        ->and(LinearProjects::failingSince()?->toDateTimeString())->toBe($since->toDateTimeString());

    $this->linear->isDown = false;
    dispatch_sync(new CatchUpLinearProjectsJob);
    expect($this->thread->refresh()->project_id)->toBe($this->billing->id)->and(LinearProjects::failingSince())->toBeNull();
});

it('closes the project when Linear completes it, and learns its number', function (): void {
    $this->linear->projects = [linearProjectNode('lin-search', 'completed')];
    postLinearWebhook((string) json_encode(['action' => 'update', 'type' => 'Project', 'organizationId' => TEST_WORKSPACE_ID, 'data' => ['id' => 'lin-search', 'identifier' => 'P-7', 'status' => ['type' => 'started']]]), $this->secret, 'Project')->assertOk()->assertJson(['queued' => true]);

    expect($this->search->refresh())->close_reason->toBe('linear_completed')->linear_number->toBe('P-7');
});

it('asks Linear only about changes that concern a project of Yak', function (): void {
    Queue::fake();
    ThreadLinearIssue::factory()->create(['thread_id' => $this->thread->id, 'linear_issue_id' => 'eng-1']);
    $post = fn (string $event, array $payload) => postLinearWebhook((string) json_encode(['type' => $event, 'organizationId' => TEST_WORKSPACE_ID, ...$payload]), $this->secret, $event)->assertOk();

    $post('Issue', ['action' => 'update', 'data' => ['id' => 'eng-1'], 'updatedFrom' => ['title' => 'Old']]);
    $post('Issue', ['action' => 'update', 'data' => ['id' => 'eng-9'], 'updatedFrom' => ['projectId' => null]]);
    $post('Project', ['action' => 'update', 'data' => ['id' => 'lin-unknown']]);
    Queue::assertNotPushed(FollowLinearProjectJob::class);
    Queue::assertNotPushed(SyncLinearProjectJob::class);

    $post('Issue', ['action' => 'update', 'data' => ['id' => 'eng-1'], 'updatedFrom' => ['projectId' => null]]);
    Queue::assertPushed(FollowLinearProjectJob::class, 1);
});
