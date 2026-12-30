<?php

use App\Channels\GitHub\AppService;
use App\Channels\GitHub\GitHubAsPerson;
use App\Channels\GitHub\GitHubReviewsAsPerson;
use App\Channels\Linear\LinearIssueClient;
use App\Channels\Linear\LinearIssueLookup;
use App\DataTransferObjects\LinearIssueSnapshot;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\ConnectionAccess;
use App\Enums\ConnectionKind;
use App\Http\Middleware\EnsureAskPerson;
use App\Jobs\Reviews\AskForReviewJob;
use App\Jobs\Reviews\LinkReviewIssueJob;
use App\Jobs\Reviews\UnlinkReviewIssueJob;
use App\Models\ActionRun;
use App\Models\ClaudeAccount;
use App\Models\Connection;
use App\Models\Repository;
use App\Models\ReviewDraft;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Services\Linear\LinearTickets;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\Reviews\ReviewIssues;
use App\Services\Reviews\ReviewReads;
use App\Services\Threads\ThreadMessageSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeReviewGitHub;

/*
 * What the review page reads besides the review itself, and what an author does with their own pull request.
 */
beforeEach(function (): void {
    config(['yak.channels.github.installation_id' => 1]);
    $this->head = str_repeat('a', 40);
    $this->older = str_repeat('b', 40);
    $this->jane = User::factory()->withGitHub(4242, 'jane')->create(['github_access_token' => 'gho_jane', 'email' => 'jane@example.com']);
    $this->repository = Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api']);
    $this->github = FakeReviewGitHub::start($this->head);
    $this->actingAs($this->jane);
});

/** The first read queues the job, which the sync queue runs at once; the second one has its answer. */
function readTwice(string $route, array $query): array
{
    test()->getJson(route($route, ['acme/api', 7, ...$query]))->assertOk();

    return test()->getJson(route($route, ['acme/api', 7, ...$query]))->assertOk()->json();
}

function changedFile(string $path): array
{
    return ['path' => $path, 'oldPath' => null, 'status' => 'modified', 'additions' => 1, 'deletions' => 0, 'patch' => '@@ -1 +1,2 @@'];
}

it('shows the files of the commit on screen, also when GitHub already lists the ones of a newer commit', function (string $newestCommit, string $shown): void {
    $app = $this->mock(AppService::class);
    $app->shouldReceive('listPullRequestFilesOrFail')->andReturn([['filename' => 'newest.php', 'status' => 'added', 'additions' => 1, 'deletions' => 0]]);
    $app->shouldReceive('getPullRequestOrFail')->andReturn(['head' => ['sha' => $newestCommit], 'base' => ['ref' => 'main']]);
    $app->shouldReceive('compareForReview')->with(1, 'acme/api', 'main', $this->head)->andReturn(['commits' => [], 'files' => [changedFile('on-screen.php')], 'isTruncated' => false]);

    expect(readTwice('reviews.files', ['head' => $this->head, 'base' => 'main'])['data'])->toMatchArray(['isRewritten' => false])
        ->and(readTwice('reviews.files', ['head' => $this->head, 'base' => 'main'])['data']['files'][0]['path'])->toBe($shown);
})->with([
    'nothing was pushed' => [str_repeat('a', 40), 'newest.php'],
    'a push came in between' => [str_repeat('c', 40), 'on-screen.php'],
]);

it('opens under the name on GitHub when the slug differs from it', function (): void {
    $this->repository->update(['slug' => 'billing']);

    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('repository.slug', 'billing'));
});

it('counts the last run of a check, and each of two checks that only share a name', function (): void {
    $check = fn (string $workflow, string $event, string $conclusion): array => ['__typename' => 'CheckRun', 'name' => 'build', 'status' => 'COMPLETED', 'conclusion' => $conclusion, 'detailsUrl' => null,
        'checkSuite' => ['app' => ['slug' => 'github-actions'], 'workflowRun' => ['event' => $event, 'workflow' => ['name' => $workflow]]]];
    $this->github->pull['head'] = ['nodes' => [['commit' => ['statusCheckRollup' => ['contexts' => ['nodes' => [
        $check('App', 'push', 'FAILURE'), $check('App', 'push', 'SUCCESS'), $check('App', 'pull_request', 'FAILURE'), $check('Docs', 'push', 'FAILURE'), $check('Docs', 'pull_request', 'SUCCESS'),
    ]]]]]]];

    expect(array_column(app(GitHubReviewsAsPerson::class)->pullRequest($this->jane, 'acme/api', 7)['checks'], 'state'))->toBe(['passing', 'failing', 'failing', 'passing']);
});

it('shows what changed since a commit, and says when a force push took that commit away', function (bool $isPartOfBranch, ?int $status): void {
    $app = $this->mock(AppService::class);
    $status === null
        ? $app->shouldReceive('isAncestor')->andReturn($isPartOfBranch)
        : $app->shouldReceive('isAncestor')->andThrow(new RequestException(new ClientResponse(new Response($status))));
    $app->shouldReceive('compareForReview')->andReturn(['commits' => [], 'files' => [changedFile('since.php')], 'isTruncated' => false]);

    $data = readTwice('reviews.files', ['head' => $this->head, 'base' => 'main', 'from' => $this->older])['data'];

    expect($data['isRewritten'])->toBe(! $isPartOfBranch)
        ->and(array_column($data['files'], 'path'))->toBe($isPartOfBranch ? ['since.php'] : []);
})->with(['still part of the branch' => [true, null], 'on another line of history' => [false, null], 'gone from GitHub' => [false, 404]]);

it('says when GitHub cut the list of changed files', function (int $files, bool $isTruncated): void {
    $app = $this->mock(AppService::class);
    $app->shouldReceive('isAncestor')->andReturn(true);
    $app->shouldReceive('compareForReview')->andReturn(['commits' => [], 'files' => array_map(fn (int $index): array => changedFile("file{$index}.php"), range(1, $files)), 'isTruncated' => true]);

    expect(readTwice('reviews.files', ['head' => $this->head, 'base' => 'main', 'from' => $this->older])['data']['isTruncated'])->toBe($isTruncated);
})->with(['many commits with few files' => [2, false], 'as many files as GitHub gives' => [300, true]]);

it('takes a server error of GitHub for no force push', function (): void {
    $this->mock(AppService::class)->shouldReceive('isAncestor')->andThrow(new RequestException(new ClientResponse(new Response(502))));

    expect(readTwice('reviews.files', ['head' => $this->head, 'base' => 'main', 'from' => $this->older]))->toMatchArray(['state' => 'unreachable', 'data' => null]);
});

it('reads no file outside of the repository', function (string $path): void {
    $this->getJson(route('reviews.content', ['acme/api', 7, 'head' => $this->head, 'path' => $path]))->assertJsonValidationErrors('path');

    Http::assertNothingSent();
})->with(['../../../other/contents/.env', 'app/../../../../other', './a', '/etc', 'a//b', 'a/..']);

it('finds and links only the issues that the person can see in Linear', function (bool $isPrivate): void {
    linearConnection();
    $issue = new LinearIssueSnapshot('issue-1', 'SEC-3', 'Rotate the keys', 'https://linear.app/acme/issue/SEC-3', teamKey: 'SEC', isTeamPrivate: $isPrivate);
    $linear = $this->mock(LinearIssueClient::class);
    $linear->shouldReceive('isReference')->andReturn(false);
    $linear->shouldReceive('searchOrFail')->andReturn([$issue]);
    $linear->shouldReceive('lookup')->andReturn(LinearIssueLookup::found($issue));
    $linear->shouldReceive('ticketsOrFail')->andReturn(['person' => 'Jane', 'urlKey' => 'acme', 'cutOff' => [], 'teams' => [['key' => 'ENG', 'name' => 'Engineering', 'hasCycles' => false, 'active' => null, 'next' => null]], 'tickets' => []]);
    $linear->shouldReceive('ticketsOfPullRequestOrFail')->andReturn([]);
    $linear->shouldReceive('addThreadAttachment')->times($isPrivate ? 0 : 1)->andReturn('attachment-1');

    expect(array_column(readTwice('reviews.linear-issues', ['q' => 'keys'])['data'], 'identifier'))->toBe($isPrivate ? [] : ['SEC-3']);

    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk();
    $this->postJson(route('reviews.link-issue', ['acme/api', 7]), ['identifier' => 'SEC-3'])->assertStatus(202);
    expect(ActionRun::query()->where('kind', LinkReviewIssueJob::kindFor($this->repository->id, 7))->sole()->status)->toBe($isPrivate ? 'failed' : 'done');
})->with([true, false]);

it('unlinks an issue in Linear and takes it off the page', function (bool $isPrivate, bool $isDetached, string $status, array $left): void {
    linearConnection();
    $issue = new LinearIssueSnapshot('issue-1', 'SEC-3', 'Rotate the keys', 'https://linear.app/acme/issue/SEC-3', teamKey: 'SEC', isTeamPrivate: $isPrivate);
    $linear = $this->mock(LinearIssueClient::class);
    $linear->shouldReceive('lookup')->andReturn(LinearIssueLookup::found($issue));
    $linear->shouldReceive('ticketsOrFail')->andReturn(['person' => 'Jane', 'urlKey' => 'acme', 'cutOff' => [], 'teams' => [], 'tickets' => []]);
    $linear->shouldReceive('ticketsOfPullRequestOrFail')->andReturn(['SEC-3']);
    $linear->shouldReceive('detachPullRequest')->times($isPrivate ? 0 : 1)->with('https://github.com/acme/api/pull/7', 'issue-1')->andReturn($isDetached);
    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk();
    $pull = ReviewReads::knownPull($this->jane, $this->repository, 7);
    $key = "review-issues:{$this->repository->id}:7:" . sha1(implode(',', ReviewIssues::named($pull)));
    RemoteRead::put($key, ['SEC-3']);

    $this->deleteJson(route('reviews.unlink-issue', ['acme/api', 7]), ['identifier' => 'SEC-3'])->assertStatus(202);

    expect(ActionRun::query()->where('kind', UnlinkReviewIssueJob::kindFor($this->repository->id, 7))->sole()->status)->toBe($status)
        ->and(RemoteRead::lastGood($key))->toBe($left);
})->with([
    'an issue the person can see' => [false, true, 'done', []],
    'Linear refuses' => [false, false, 'failed', ['SEC-3']],
    'an issue of a private team' => [true, true, 'failed', ['SEC-3']],
]);

it('does not take the unlink of a second issue for the one that still runs', function (): void {
    Queue::fake();
    $unlink = fn (string $identifier): TestResponse => $this->deleteJson(route('reviews.unlink-issue', ['acme/api', 7]), ['identifier' => $identifier]);

    $unlink('SEC-3')->assertStatus(202);
    $unlink('SEC-3')->assertStatus(202);
    $unlink('SEC-4')->assertUnprocessable()->assertJsonPath('message', 'Yak is still unlinking another issue. Try again in a moment.');

    Queue::assertPushed(UnlinkReviewIssueJob::class, 1);
});

it('keeps the commit that an author calls good, and the thread list knows it too', function (): void {
    $this->github->pull['viewerDidAuthor'] = true;
    $row = ThreadRepository::factory()->for(Thread::factory()->create(['repo' => 'acme/api']))->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
    $this->get(route('reviews.show', ['acme/api', 7]));

    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])->assertOk()->assertJsonPath('selfReview.sha', $this->head);

    expect($row->refresh()->pull_request_reviewed_marks)->toBe(['jane' => $this->head])
        ->and($this->github->sent)->toBe([]);
});

it('does not take a self-review of the pull request of somebody else', function (): void {
    $this->get(route('reviews.show', ['acme/api', 7]));

    $this->postJson(route('reviews.self-review', ['acme/api', 7]), ['head_sha' => $this->head])->assertForbidden();
    $this->postJson(route('reviews.fixes', ['acme/api', 7]), ['send_key' => (string) Str::uuid()])->assertForbidden();
    expect(ReviewDraft::query()->whereNotNull('self_reviewed_sha')->exists())->toBeFalse();
});

it('gives the fixes of an author to the thread that made the pull request', function (): void {
    $this->github->pull['viewerDidAuthor'] = true;
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
    $this->get(route('reviews.show', ['acme/api', 7]));
    $comment = ['place' => 'code:app/Export.php:RIGHT:18', 'body' => 'Compare the days in the time zone of the owner.', 'head_sha' => $this->head];
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), $comment)->assertOk()->assertJsonPath('comments.0.state', 'kept');
    $sendKey = (string) Str::uuid();
    $text = "Fix these points from my review of pull request #7.\n\nTwo things.\n\n1. On `app/Export.php`, line 18:\n   Compare the days in the time zone of the owner.";
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', null, $thread->public_id))->withArgs(fn (Thread $to, User $user, ThreadMessageInput $input): bool => $to->is($thread) && $user->is($this->jane) && $input->text === $text && $input->sendKey === $sendKey);

    $this->postJson(route('reviews.fixes', ['acme/api', 7]), ['message' => 'Two things.', 'send_key' => $sendKey])->assertOk()->assertJsonPath('threadUrl', route('threads.show', $thread, absolute: false));

    expect(ReviewDraft::query()->sole()->comments()->exists())->toBeFalse()
        ->and($this->github->mutations)->toBe([]);
});

it('starts one thread for the fixes, also when the answer got lost and the person tries again', function (?string $message): void {
    $this->github->pull['viewerDidAuthor'] = true;
    $this->get(route('reviews.show', ['acme/api', 7]));
    Queue::fake();
    $this->mock(ThreadMessageSender::class)->shouldNotReceive('send');
    ClaudeAccount::factory()->system()->default()->create();
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), ['place' => 'all', 'body' => 'Use the time zone of the owner.'])->assertOk();
    $request = ['message' => $message, 'send_key' => (string) Str::uuid()];

    $first = $this->postJson(route('reviews.fixes', ['acme/api', 7]), $request)->assertOk()->json('threadUrl');
    ThreadRepository::query()->sole()->forceFill(['pull_request_number' => 7])->save();

    expect($this->postJson(route('reviews.fixes', ['acme/api', 7]), $request)->assertOk()->json('threadUrl'))->toBe($first)
        ->and(Thread::query()->count())->toBe(1);
})->with(['with a message' => 'Two things.', 'with comments only' => null]);

it('answers a second try with the thread that got the comments', function (): void {
    $this->github->pull['viewerDidAuthor'] = true;
    $thread = Thread::factory()->create(['repo' => 'acme/api', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
    $this->get(route('reviews.show', ['acme/api', 7]));
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), ['place' => 'all', 'body' => 'Use the time zone of the owner.'])->assertOk();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', null, $thread->public_id));
    $request = ['send_key' => (string) Str::uuid()];

    foreach (['first', 'after a lost answer'] as $try) {
        $this->postJson(route('reviews.fixes', ['acme/api', 7]), $request)->assertOk()->assertJsonPath('threadUrl', route('threads.show', $thread, absolute: false));
    }

    $this->postJson(route('reviews.fixes', ['acme/api', 7]), ['send_key' => (string) Str::uuid()])->assertUnprocessable();
});

it('keeps the words of a private issue out of the thread that gets the fixes', function (bool $isPrivate, string $point, string $issue = 'SEC-3', bool $isLimited = false): void {
    $this->github->pull['viewerDidAuthor'] = true;
    linearIssueOfTeam('SEC-3', $isPrivate, ['SEC']);
    app(LinearTickets::class)->readForReview($this->jane, 'SEC-3');

    if ($isLimited) {
        Connection::factory()->create(['kind' => ConnectionKind::Linear, 'access' => ConnectionAccess::Chosen])->users()->attach($this->jane);
    }

    $thread = Thread::factory()->create(['repo' => 'acme/api', 'created_by_user_id' => $this->jane->id, 'owner_user_id' => $this->jane->id]);
    ThreadRepository::factory()->for($thread)->changes()->withPullRequest(7)->create(['repo' => 'acme/api']);
    $this->get(route('reviews.show', ['acme/api', 7]));
    $this->putJson(route('reviews.comments.save', ['acme/api', 7, (string) Str::uuid()]), ['place' => "issue:{$issue}:1", 'body' => 'This part is missing.', 'quote' => 'The old keys'])->assertOk();
    $this->mock(ThreadMessageSender::class)->shouldReceive('send')->once()->andReturn(new ThreadMessageResult('sent', null, $thread->public_id))->withArgs(fn (Thread $to, User $user, ThreadMessageInput $input): bool => str_ends_with($input->text, $point));

    $this->postJson(route('reviews.fixes', ['acme/api', 7]), ['send_key' => (string) Str::uuid()])->assertOk();
})->with([
    'of a private team' => [true, "\n\n1. On the issue, line 1:\n   This part is missing."],
    'of a public team' => [false, "\n\n1. On SEC-3, line 1:\n   > The old keys\n   This part is missing."],
    'that Yak never read' => [false, "\n\n1. On the issue, line 1:\n   This part is missing.", 'OPS-9'],
    'of a connection for chosen people' => [false, "\n\n1. On the issue, line 1:\n   This part is missing.", 'SEC-3', true],
]);

it('asks somebody for a review as the person, and shows why GitHub refused', function (bool $isTaken): void {
    $this->mock(GitHubAsPerson::class)->shouldReceive('requestReviewers')->with(Mockery::on(fn (User $user): bool => $user->is($this->jane)), 'acme/api', 7, ['noor'])->andReturn(['ok' => $isTaken, 'status' => $isTaken ? 201 : 422, 'message' => $isTaken ? null : 'Reviews may only be requested from collaborators.']);
    $run = ActionRuns::start($this->jane, AskForReviewJob::kindFor($this->repository->id, 7), $this->jane);

    AskForReviewJob::dispatchSync($run->id, $this->jane->id, $this->repository->id, 7, 'noor');

    expect($run->refresh()->status)->toBe($isTaken ? 'done' : 'failed')
        ->and($run->message)->toBe($isTaken ? null : 'Reviews may only be requested from collaborators.');
})->with([true, false]);

it('shows, finds and links no issue for a person the Linear connection is not for', function (): void {
    linearConnection();
    Connection::factory()->create(['kind' => ConnectionKind::Linear, 'access' => ConnectionAccess::Chosen]);
    $linear = $this->mock(LinearIssueClient::class);
    // Linear would find the issue, so only the rule of the connection stops the link.
    $linear->shouldReceive('lookup')->andReturn(LinearIssueLookup::found(new LinearIssueSnapshot('issue-1', 'SEC-3', 'Rotate the keys', 'https://linear.app/acme/issue/SEC-3', teamKey: 'SEC', isTeamPrivate: false)));
    $linear->shouldNotReceive('searchOrFail', 'ticketsOfPullRequestOrFail', 'addThreadAttachment');

    $this->getJson(route('reviews.linear-issues', ['acme/api', 7, 'q' => 'keys']))->assertNotFound();
    $this->get(route('reviews.show', ['acme/api', 7]))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->where('issues.canLink', false)->where('issues.items', []));
    $this->postJson(route('reviews.link-issue', ['acme/api', 7]), ['identifier' => 'SEC-3'])->assertStatus(202);
    expect(ActionRun::query()->where('kind', LinkReviewIssueJob::kindFor($this->repository->id, 7))->sole())
        ->status->toBe('failed')
        ->message->toBe('Linear did not find this issue.');
});

it('knows the private teams of a person whose ticket list Yak has not read yet', function (): void {
    linearConnection();
    Queue::fake();
    $this->mock(LinearIssueClient::class)->shouldReceive('ticketsOrFail')->once()->andReturn(['person' => 'Jane', 'urlKey' => 'acme', 'cutOff' => [], 'teams' => [['key' => 'SEC', 'name' => 'Security', 'hasCycles' => false, 'active' => null, 'next' => null]], 'tickets' => []]);

    expect(app(LinearTickets::class)->canSee($this->jane, new LinearIssueSnapshot('issue-1', 'SEC-3', 'Rotate the keys', 'https://linear.app/acme/issue/SEC-3', teamKey: 'SEC', isTeamPrivate: true)))->toBeTrue();
});

it('takes no change from a page that another person opened', function (): void {
    $this->putJson(route('reviews.viewed', ['acme/api', 7]), ['paths' => ['a.php'], 'is_viewed' => true], [EnsureAskPerson::PERSON_HEADER => (string) ($this->jane->id + 1)])->assertStatus(409);
});
