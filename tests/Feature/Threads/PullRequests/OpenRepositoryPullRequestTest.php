<?php

use App\Channels\GitHub\AppService as GitHubAppService;
use App\Channels\GitHub\PullRequestAuthor;
use App\DataTransferObjects\AgentSummaryParts;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadSource;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\RefreshPullRequestMergeabilityJob;
use App\Jobs\SyncPullRequestDescriptionJob;
use App\Jobs\Threads\CheckCommitChecksStartedJob;
use App\Jobs\Threads\OpenRepositoryPullRequestJob;
use App\Jobs\Threads\RefreshSiblingBlocksJob;
use App\Models\BranchDeployment;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\PullRequestDescription\PullRequestBodyBuilder;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\ThreadPublishGuard;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

function publishFixture(): array
{
    Repository::factory()->create(['slug' => 'acme/api', 'github_full_name' => 'acme/api', 'default_branch' => 'main']);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main', 'ci_system' => 'github_actions']);
    Repository::factory()->create(['slug' => 'acme/docs', 'github_full_name' => 'acme/docs', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['title' => 'Rename the widget', 'branch' => 'yak/rename', 'sandbox_state' => ThreadSandboxState::Running]);
    $primary = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/rename']);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/workspace/web']);
    $docs = ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs', 'sandbox_path' => '/workspace/docs']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'result_summary' => "Renamed the widget everywhere.\n\nMore detail."]);

    return [$thread, $primary, $web, $docs];
}

/** Queues the exec answers for one repo: untracked files, commits ahead, push. */
function queueRepoAnswers(SandboxManager $sandboxes, string $files, string $ahead): void
{
    $sandboxes->queueExecResult(Process::result($files));
    if (trim($files) !== '') {
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result());
    }
    $sandboxes->queueExecResult(Process::result($ahead));
    if ((int) $ahead > 0) {
        $sandboxes->queueExecResult(Process::result());
        $sandboxes->queueExecResult(Process::result("0123456789abcdef0123456789abcdef01234567\n"));
    }
}

function sandboxExecCommands(SandboxManager $sandboxes): Collection
{
    return collect($sandboxes->calls)->where('operation', 'exec')->map(fn ($call) => implode(' ', $call['arguments']['command']));
}

it('pushes a repository whose pull request was merged only when it has later commits', function (string $head, ?int $number, int $pushCount) {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    $sandboxes = app(SandboxManager::class);
    $web->forceFill(['branch' => 'yak/rename', 'pull_request_url' => 'https://github.com/acme/web/pull/9', 'pull_request_number' => 9, 'pull_request_state' => 'merged', 'pull_request_head_sha' => 'aaa'])->save();

    foreach (['', '1', $head, '', $head] as $output) {
        $sandboxes->queueExecResult(Process::result($output));
    }

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($web->refresh()->pull_request_number)->toBe($number)
        ->and(sandboxExecCommands($sandboxes)->filter(fn ($command) => str_contains($command, ' push ')))->toHaveCount($pushCount);
})->with([
    'nothing new' => ['aaa', 9, 0],
    'a later commit' => ['bbb', null, 1],
]);

it('opens the pull request that waited for the owner when its commit passed CI before', function () {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    $head = '0123456789abcdef0123456789abcdef01234567';
    $web->forceFill(['branch' => 'yak/rename', 'last_pushed_sha' => $head, 'last_commit_sha' => $head, 'ci_status' => 'passing'])->save();
    queueRepoAnswers(app(SandboxManager::class), '', '1');

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($web->refresh()->ci_status)->toBe('passing');
    Queue::assertPushed(OpenRepositoryPullRequestJob::class, fn (OpenRepositoryPullRequestJob $job): bool => $job->threadRepositoryId === $web->id);
});

it('pushes only changes repos that have commits and assigns a branch', function () {
    Queue::fake();
    [$thread, , $web, $docs] = publishFixture();
    $sandboxes = app(SandboxManager::class);
    queueRepoAnswers($sandboxes, "src/Widget.php\n.env", '2');

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    $commands = sandboxExecCommands($sandboxes);
    expect($web->refresh()->branch)->toBe('yak/rename')->and($web->ci_status)->toBe('running')
        ->and($web->last_pushed_sha)->toBe('0123456789abcdef0123456789abcdef01234567')
        ->and($commands->first(fn ($command) => str_contains($command, ' add ')))->toContain('src/Widget.php')->not->toContain('.env')
        ->and($commands->first(fn ($command) => str_contains($command, ' push ')))->toContain('-C /workspace/web push origin HEAD:refs/heads/yak/rename')
        ->and($commands->filter(fn ($command) => str_contains($command, '/workspace/docs')))->toBeEmpty()
        ->and($docs->refresh()->branch)->toBeNull();
    Queue::assertPushedOnce(CheckCommitChecksStartedJob::class);
    Queue::assertCount(1);
});

it('gives a changes repo without commits no push and no state', function () {
    [$thread, , $web] = publishFixture();
    $sandboxes = app(SandboxManager::class);
    queueRepoAnswers($sandboxes, '', '0');

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect(sandboxExecCommands($sandboxes)->filter(fn ($command) => str_contains($command, ' push ')))->toBeEmpty()
        ->and($web->refresh()->branch)->toBeNull()->and($web->ci_status)->toBeNull();
});

it('opens a repo with ci_system none without waiting for CI', function () {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    Repository::query()->where('slug', 'acme/web')->update(['ci_system' => 'none']);
    queueRepoAnswers(app(SandboxManager::class), '', '1');

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    Queue::assertPushed(OpenRepositoryPullRequestJob::class, fn ($job) => $job->threadRepositoryId === $web->id);
});

function threadPullRequestBodyIsStructured(string $body): bool
{
    $positions = array_map(
        fn (string $name): int|false => strpos($body, "<!-- yak:{$name} -->"),
        ['header', 'description', 'siblings', 'closing'],
    );

    return ! in_array(false, $positions, true)
        && $positions === collect($positions)->sort()->values()->all()
        && str_starts_with($body, '<!-- yak:header -->')
        && str_contains($body, 'Start a comment with `/yak` to ask for a change.');
}

function mockGitHub(?array $existing, int $creates): void
{
    $github = Mockery::mock(GitHubAppService::class);
    app()->instance(GitHubAppService::class, $github);
    $github->shouldReceive('findOpenPullRequestForBranch')->andReturn($existing);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot');
    $github->shouldReceive('branchCommitMessages')->andReturn(["[7-followup-8] Rename the widget in the web app\n\nAll the labels too.", '1.2.0']);
    $github->shouldReceive('createPullRequest')->times($creates)->withArgs(fn ($installation, $repo, $data) => $repo === 'acme/web' && $data['title'] === 'Rename the widget in the web app' && $data['base'] === 'main' && $data['head'] === 'yak/rename' && threadPullRequestBodyIsStructured($data['body']))
        ->andReturn(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'title' => 'Rename the widget in the web app']);
}

it('opens the pull request once and records it on the row', function () {
    Queue::fake();
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();
    mockGitHub(null, 1);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));
    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh())->pull_request_number->toBe(9)->pull_request_state->toBe('open');
    Queue::assertPushed(RefreshSiblingBlocksJob::class, 1);
    Queue::assertPushed(SyncPullRequestDescriptionJob::class, fn (SyncPullRequestDescriptionJob $job): bool => $job->repoSlug === 'acme/web' && $job->prNumber === 9);
});

it('reuses a pull request that already exists for the branch', function () {
    Queue::fake();
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename'])->save();
    mockGitHub(['number' => 5, 'html_url' => 'https://github.com/acme/web/pull/5', 'title' => 'x'], 0);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh()->pull_request_number)->toBe(5);
});

it('never opens a pull request for a context repo', function () {
    [, , , $docs] = publishFixture();
    $docs->forceFill(['branch' => 'yak/rename-docs'])->save();
    app()->instance(GitHubAppService::class, Mockery::mock(GitHubAppService::class)->shouldNotReceive('createPullRequest')->getMock());

    (new OpenRepositoryPullRequestJob($docs->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($docs->refresh()->pull_request_url)->toBeNull();
});

it('waits until the owner of a private thread agreed to publish', function () {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();
    $web->forceFill(['branch' => 'yak/rename'])->save();
    mockGitHub(null, 1);
    $run = fn () => (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    $run();
    expect($web->refresh()->pull_request_url)->toBeNull();

    ThreadPublishGuard::acknowledge($thread);
    $run();
    expect($web->refresh()->pull_request_number)->toBe(9);
});

it('holds a later pull request of the primary repository of a private thread until the owner agreed', function () {
    Queue::fake();
    [$thread, $primary] = publishFixture();
    $thread->forceFill(['visibility' => ThreadVisibility::Private, 'owner_user_id' => User::factory()->create()->id])->save();
    app()->instance(GitHubAppService::class, Mockery::mock(GitHubAppService::class)->shouldNotReceive('createPullRequest')->getMock());

    (new OpenRepositoryPullRequestJob($primary->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($primary->refresh()->pull_request_url)->toBeNull();
});

it('records the review facts from the pull request response and queues a mergeability refresh', function () {
    Queue::fake();
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename'])->save();
    mockGitHub(['number' => 5, 'html_url' => 'https://github.com/acme/web/pull/5', 'title' => 'x', 'draft' => true, 'head' => ['sha' => 'abc123'], 'created_at' => '2026-11-24T10:00:00Z'], 0);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh())->pull_request_is_draft->toBeTrue()->pull_request_head_sha->toBe('abc123')
        ->and($web->pull_request_opened_at->toIso8601String())->toBe('2026-11-24T10:00:00+00:00');
    Queue::assertPushed(fn (RefreshPullRequestMergeabilityJob $job) => $job->repoFullName === 'acme/web' && $job->prNumber === 5);
});

it('stamps the opened time when the response carries none', function () {
    Queue::fake();
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename'])->save();
    mockGitHub(['number' => 5, 'html_url' => 'https://github.com/acme/web/pull/5', 'title' => 'x'], 0);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh()->pull_request_opened_at)->not->toBeNull();
});

it('opens the pull request even when the description sync throws', function () {
    // The sync queue runs the job inline; the GitHub mock has no pull request to read, so the job throws.
    Queue::fake([RefreshSiblingBlocksJob::class, RefreshPullRequestMergeabilityJob::class]);
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();
    mockGitHub(null, 1);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh()->pull_request_number)->toBe(9);
});

it('starts the body of a thread repository pull request with the header of the thread starter', function () {
    config()->set('yak.channels.github.app_bot_login_override', 'yak-bot');
    [$thread, $primary, $web] = publishFixture();
    $starter = User::factory()->create(['github_login' => 'jane']);
    $root = YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'branch_name' => 'yak/rename', 'author_user_id' => $starter->id, 'source' => 'manual', 'created_at' => now()->subHour()]);
    YakTask::where('thread_id', $thread->id)->whereKeyNot($root->id)->update(['parent_task_id' => $root->id]);
    $web->update(['branch' => 'yak/rename']);
    BranchDeployment::factory()->create(['repository_id' => Repository::where('slug', 'acme/api')->value('id'), 'branch_name' => 'yak/rename', 'hostname' => 'api-rename.yak.test', 'status' => 'running']);

    $body = app(PullRequestBodyBuilder::class)->buildForThreadRepository(AgentSummaryParts::fromMarkdown('Renamed it.'), $thread, $web->refresh());

    expect($body)->toStartWith('<!-- yak:header -->')
        ->toContain('started by **@jane**')
        ->not->toContain('Preview]');

    BranchDeployment::factory()->create(['repository_id' => Repository::where('slug', 'acme/web')->value('id'), 'branch_name' => 'yak/rename', 'hostname' => 'web-rename.yak.test', 'status' => 'running']);

    expect(app(PullRequestBodyBuilder::class)->buildForThreadRepository(AgentSummaryParts::fromMarkdown('Renamed it.'), $thread, $web->refresh()))
        ->toContain('The [Web Preview](https://web-rename.yak.test) serves this branch.');
});

/** Opens the pull request of `$row` with a GitHub mock, and returns the title and body it was opened with. */
function openedPullRequest(ThreadRepository $row, array $commitMessages = []): array
{
    $opened = [];
    $github = Mockery::mock(GitHubAppService::class);
    app()->instance(GitHubAppService::class, $github);
    $github->shouldReceive('findOpenPullRequestForBranch')->andReturn(null);
    $github->shouldReceive('appBotLogin')->andReturn('yak-bot');
    $github->shouldReceive('branchCommitMessages')->andReturn($commitMessages);
    $github->shouldReceive('createPullRequest')->once()->andReturnUsing(function ($installation, $repo, $data) use (&$opened): array {
        $opened = $data;

        return ['number' => 9, 'html_url' => "https://github.com/{$repo}/pull/9", 'title' => $data['title']];
    });

    (new OpenRepositoryPullRequestJob($row->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    return $opened;
}

it('titles and describes another repository by its own commits, never by the task summary', function () {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    YakTask::query()->where('thread_id', $thread->id)->update(['repo' => 'acme/api', 'result_summary' => 'Partly. The panel only reads the projects in the list.']);
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();

    $opened = openedPullRequest($web, ["[7-followup-8] Tag widget errors with the signed-in user\n\nOnly the id.", '[7-followup-8] 3.9.0']);

    expect($opened['title'])->toBe('Tag widget errors with the signed-in user')
        ->and($opened['body'])->toContain("- Tag widget errors with the signed-in user\n- 3.9.0")
        ->not->toContain('Partly');
});

it('titles another repository whose commits GitHub cannot list with the thread title', function () {
    Queue::fake();
    [$thread, , $web] = publishFixture();
    YakTask::query()->where('thread_id', $thread->id)->update(['repo' => 'acme/api']);
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();

    $opened = openedPullRequest($web);

    expect($opened['title'])->toBe('Rename the widget')
        ->and($opened['body'])->not->toContain('Renamed the widget everywhere');
});

it('titles the task repository with the first line of the summary that is not a heading', function () {
    Queue::fake();
    [$thread, $primary] = publishFixture();
    YakTask::query()->where('thread_id', $thread->id)->update(['repo' => 'acme/api', 'result_summary' => "## Summary\n\nRenamed the widget everywhere.\n\n## Changes\n- **API.** Renamed it."]);
    $primary->forceFill(['ci_status' => 'passing'])->save();

    expect(openedPullRequest($primary)['title'])->toBe('Renamed the widget everywhere.');
});

it('titles and describes the task repository by the report of an earlier turn when the newest task only answered', function () {
    Queue::fake();
    [$thread, $primary] = publishFixture();
    $report = "## Summary\n\nRenamed the widget everywhere.";
    $task = YakTask::query()->where('thread_id', $thread->id)->sole();
    $task->update(['repo' => 'acme/api', 'result_summary' => $report]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Completed, 'last_result_event' => ['type' => 'result', 'result' => $report]]);
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/api', 'result_summary' => 'Yes, I built it.']);
    $primary->forceFill(['ci_status' => 'passing'])->save();

    $opened = openedPullRequest($primary, ['Rename']);

    expect($opened['title'])->toBe('Renamed the widget everywhere.')
        ->and($opened['body'])->toContain('Renamed the widget everywhere.')->not->toContain('Yes, I built it');
});

it('titles and describes the task repository by its commits when the summary is a wrap-up line, not a report', function () {
    Queue::fake();
    [$thread, $primary] = publishFixture();
    YakTask::query()->where('thread_id', $thread->id)->update(['repo' => 'acme/api', 'result_summary' => 'The monitor finished with the same results as above. Nothing else to do.']);
    $primary->forceFill(['ci_status' => 'passing'])->save();

    $opened = openedPullRequest($primary, ['[7] Offer a review when only the primary row records the pull request']);

    expect($opened['title'])->toBe('Offer a review when only the primary row records the pull request')
        ->and($opened['body'])->toContain('- Offer a review when only the primary row records the pull request')
        ->not->toContain('monitor finished');
});

it('opens no pull request for a branch that changes nothing', function () {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    [, , $web] = publishFixture();
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();
    Http::fake([
        '*pulls?*' => Http::response([]),
        '*compare/main...yak%2Frename' => Http::response(['status' => 'ahead', 'ahead_by' => 2, 'files' => []]),
        '*/pulls' => Http::response(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9'], 201),
    ]);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    expect($web->refresh()->pull_request_number)->toBeNull();
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST' && str_ends_with($request->url(), '/pulls'));
});

/** Opens the web repo's pull request through the real GitHub service with the given fake for the pulls POST. */
function openWebPullRequestAs(?User $starter, mixed $pullsAnswer, array $threadAttributes = [], ?Thread $thread = null): ThreadRepository
{
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test', 'expires_at' => now()->addHour()]);
    [$fixtureThread, , $web] = publishFixture();
    $fixtureThread->forceFill(['created_by_user_id' => $starter?->id] + $threadAttributes)->save();
    $web->forceFill(['branch' => 'yak/rename', 'ci_status' => 'passing'])->save();
    Http::fake([
        '*pulls?*' => Http::response([]),
        '*compare/*' => Http::response(['files' => [['filename' => 'a.php']]]),
        '*/pulls' => $pullsAnswer,
        '*/assignees/*' => Http::response('', 204),
        '*/issues/9/assignees' => Http::response(['ok' => true], 201),
    ]);

    (new OpenRepositoryPullRequestJob($web->id))->handle(app(GitHubAppService::class), app(ThreadPullRequestSync::class));

    return $web->refresh();
}

function pullsPostTokens(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/pulls'))
        ->map(fn (array $pair): string => $pair[0]->header('Authorization')[0])
        ->values()->all();
}

function starterWithToken(): User
{
    return User::factory()->withGitHub(1, 'alice')->create(['github_access_token' => 'ghu_alice', 'github_access_token_expires_at' => now()->addHour()]);
}

function createdAnswer(): mixed
{
    return Http::response(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9'], 201);
}

it("opens the pull request with the starter's token", function () {
    $web = openWebPullRequestAs(starterWithToken(), createdAnswer());

    expect($web->pull_request_number)->toBe(9)->and(pullsPostTokens())->toBe(['Bearer ghu_alice']);
    Http::recorded()->each(fn (array $pair) => expect($pair[0]->method() === 'POST' && str_ends_with($pair[0]->url(), '/pulls') ? true : ! in_array('Bearer ghu_alice', $pair[0]->header('Authorization'), true))->toBeTrue());
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/assignees'));
});

it('opens as the bot for an automation thread', function () {
    openWebPullRequestAs(starterWithToken(), createdAnswer(), ['source' => ThreadSource::Automation]);

    expect(pullsPostTokens())->toBe(['Bearer ghs_test']);
});

it("uses a sub-thread's root thread starter", function () {
    Queue::fake();
    $starter = starterWithToken();
    $root = Thread::factory()->create(['created_by_user_id' => $starter->id]);
    $child = Thread::factory()->child($root)->create(['created_by_user_id' => User::factory()->create()->id]);

    expect(PullRequestAuthor::forThread($child)->id)->toBe($starter->id);
});

it("falls back to the bot when GitHub refuses the person's token", function () {
    $answers = Http::sequence()->push(['message' => 'Forbidden'], 403)->push(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9'], 201);
    $web = openWebPullRequestAs(starterWithToken(), $answers);

    expect($web->pull_request_number)->toBe(9)->and(pullsPostTokens())->toBe(['Bearer ghu_alice', 'Bearer ghs_test']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/9/assignees') && $request['assignees'] === ['alice']);
});

it('opens as the bot and assigns a starter with no token', function () {
    $starter = User::factory()->withGitHub(1, 'alice')->create();
    openWebPullRequestAs($starter, createdAnswer());

    expect(pullsPostTokens())->toBe(['Bearer ghs_test']);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/issues/9/assignees') && $request['assignees'] === ['alice']);
});

it('clears the stored token and opens as the bot when GitHub answers 401', function () {
    $starter = starterWithToken();
    $answers = Http::sequence()->push(['message' => 'Bad credentials'], 401)->push(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9'], 201);

    $web = openWebPullRequestAs($starter, $answers);

    expect($web->pull_request_number)->toBe(9)->and($starter->refresh()->github_access_token)->toBeNull();
});

it('does not retry as the bot when GitHub answers 422 to the starter', function () {
    expect(fn () => openWebPullRequestAs(starterWithToken(), Http::response(['message' => 'Validation Failed'], 422)))->toThrow(RuntimeException::class, 'Validation Failed');

    expect(pullsPostTokens())->toBe(['Bearer ghu_alice']);
});
