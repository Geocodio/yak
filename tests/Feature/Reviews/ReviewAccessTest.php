<?php

use App\Enums\ConnectionAccess;
use App\Enums\ConnectionKind;
use App\Enums\RepositoryPermission;
use App\Models\Artifact;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadConnectionUse;
use App\Models\ThreadLinearIssue;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\FakeReviewGitHub;

/*
 * What the review page keeps from a person who can open the pull request, but not everything around it.
 */
beforeEach(function (): void {
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane', 'email' => 'jane@example.com']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->github = FakeReviewGitHub::start(str_repeat('a', 40));
    $this->actingAs($this->jane);
});

/** The thread that made the pull request, with a screenshot of its walkthrough. */
function threadWithScreenshot(): Thread
{
    $thread = Thread::factory()->create(['repo' => 'acme/api']);
    $task = YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'pr_url' => 'https://github.com/acme/api/pull/7']);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'type' => 'screenshot', 'role' => 'screenshot', 'filename' => 'page.png', 'caption' => 'The page']);

    return $thread;
}

function reviewProp(string $name): mixed
{
    return test()->get(route('reviews.show', ['acme/api', 7]))->assertOk()->inertiaProps($name);
}

it('shows no video of a thread that also works in a repository the person cannot open', function (): void {
    $thread = threadWithScreenshot();
    $secret = Repository::factory()->create(['slug' => 'acme/secret']);
    askGitHubWhoOpensRepositories();
    letOpen($this->repository, RepositoryPermission::Write, $this->jane);
    letOpen($secret, RepositoryPermission::Write, User::factory()->create());

    expect(reviewProp('video.screenshots.0.caption'))->toBe('The page');

    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/secret']);

    expect(reviewProp('video'))->toBeNull();
});

it('shows a video that can hold answers of a sensitive connection only to who may use the connection', function (): void {
    $connection = Connection::factory()->sensitive()->create(['access' => ConnectionAccess::Chosen]);
    ThreadConnectionUse::factory()->create(['root_thread_id' => threadWithScreenshot()->id, 'connection_id' => $connection->id]);

    expect(reviewProp('video'))->toBeNull();

    $connection->users()->attach($this->jane);

    expect(reviewProp('video.screenshots.0.caption'))->toBe('The page');
});

it('shows no word of an issue of a private team to somebody outside of it, not even while Linear answers', function (): void {
    linearIssueOfTeam('SEC-3', isPrivate: true, teamsOfPerson: ['ENG']);

    foreach (range(1, 5) as $visit) {
        expect(json_encode(reviewProp('issues')))->not->toContain('SEC-3')->not->toContain('keys');
    }

    expect(reviewProp('issues'))->toMatchArray(['state' => 'ready', 'items' => []]);
});

it('gives the lines of a description and of an issue to comment on', function (): void {
    linearIssueOfTeam('ENG-3', isPrivate: false, teamsOfPerson: ['ENG']);
    reviewProp('issues');

    expect(reviewProp('pull.data.pull.bodyHtml'))->toContain('data-line="1"')
        ->and(json_encode(reviewProp('issues')))->toContain('data-line=\\"1\\"');
});

it('shows and finds no issue for a person whom the Linear connection leaves out', function (): void {
    linearIssueOfTeam('ENG-3', isPrivate: false, teamsOfPerson: ['ENG']);
    $connection = Connection::factory()->create(['kind' => ConnectionKind::Linear, 'access' => ConnectionAccess::Chosen]);

    expect(reviewProp('issues'))->toBe(['canLink' => false, 'state' => 'ready', 'items' => []]);
    $this->getJson(route('reviews.linear-issues', ['acme/api', 7, 'q' => 'keys']))->assertNotFound();

    $connection->users()->attach($this->jane);
    reviewProp('issues');

    expect(reviewProp('issues'))->toMatchArray(['canLink' => true])->and(reviewProp('issues.items.0.identifier'))->toBe('ENG-3');
});

it('says what links an issue, because only a link in Linear alone can be taken off', function (string $title, bool $isInThread, string $origin): void {
    linearIssueOfTeam('ENG-3', isPrivate: false, teamsOfPerson: ['ENG']);
    $this->github->pull['title'] = $title;

    if ($isInThread) {
        $thread = Thread::factory()->create(['repo' => 'acme/api']);
        ThreadRepository::factory()->for($thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
        ThreadLinearIssue::factory()->create(['thread_id' => $thread->id, 'identifier' => 'ENG-3']);
    }

    reviewProp('issues');
    reviewProp('issues');

    expect(reviewProp('issues.items.0'))->toMatchArray(['identifier' => 'ENG-3', 'origin' => $origin]);
})->with([
    'only Linear' => ['Export invoices', false, 'linear'],
    'the text' => ['ENG-3: Export invoices', false, 'text'],
    'the thread' => ['Export invoices', true, 'thread'],
]);

it('takes no change of a page that belongs to somebody else', function (): void {
    $beside = ['X-Ask-Person' => (string) User::factory()->create()->id];
    $id = (string) Str::uuid();

    $this->putJson(route('reviews.comments.save', ['acme/api', 7, $id]), ['place' => 'all', 'body' => 'Mine', 'head_sha' => str_repeat('a', 40)], $beside)->assertConflict();
    $this->postJson(route('reviews.submit', ['acme/api', 7]), ['event' => 'APPROVE', 'message' => '', 'head_sha' => str_repeat('a', 40)], $beside)->assertConflict();
    $this->postJson(route('reviews.merge', ['acme/api', 7]), ['head_sha' => str_repeat('a', 40)], $beside)->assertConflict();

    expect($this->github->mutations)->toBe([]);
});

it('waits for the teams of a person before it leaves out an issue of a private team', function (): void {
    linearIssueOfTeam('SEC-3', isPrivate: true, teamsOfPerson: ['SEC']);

    // Each visit gets one answer of Linear further: the issues, the issue, the teams.
    for ($visit = 1; ($issues = reviewProp('issues'))['items'] === [] && $visit < 6; $visit++) {
        expect($issues['state'])->toBe('loading');
    }

    expect($issues['items'][0]['data']['bodyHtml'])->toContain('The old keys are in the backup.');
});

it('gives an image of the pull request, and no other upload', function (): void {
    $shown = '6f0c1c52-6f3e-4a55-9d0e-0b7f0a1f3c11';
    $other = '0b7f0a1f-9d0e-4a55-6f3e-6f0c1c523c11';
    $this->github->pull['body'] = "![The page](https://github.com/user-attachments/assets/{$shown})";
    Http::fake([
        // GitHub signs whatever the text names, so the text must be the one of the pull request.
        'api.github.com/markdown' => fn (Request $request) => Http::response('<img src="https://private-user-images.githubusercontent.com/1/' . Str::between($request['text'], 'assets/', ')') . '.png?jwt=abc">'),
        'private-user-images.githubusercontent.com/*' => Http::response('png-bytes', 200, ['Content-Type' => 'image/png']),
    ]);
    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk();

    $this->get(route('reviews.images.show', ['acme/api', 7, $shown]))->assertOk()->assertContent('png-bytes');
    $sent = Http::recorded()->count();
    $this->get(route('reviews.images.show', ['acme/api', 7, $other]))->assertNotFound();

    expect(Http::recorded()->count())->toBe($sent);
});
