<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Events\ThreadEventBroadcast;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\SyncThreadCiChecksJob;
use App\Jobs\Threads\RerunThreadCiChecksJob;
use App\Jobs\Threads\SyncThreadBranchJob;
use App\Models\ActionRun;
use App\Models\CiFailureClaim;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\SerializableClosure\SerializableClosure;

const CI_CARD_BRANCH_CHECKS = 'api.github.com/repos/org/app/commits/yak*';

const CI_CARD_DEFAULT_CHECKS = 'api.github.com/repos/org/app/commits/main/check-runs*';

beforeEach(function (): void {
    Queue::fake();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/app', 'github_full_name' => 'org/app', 'ci_system' => 'github_actions', 'default_branch' => 'main', 'is_active' => true]);
    $this->user = User::factory()->create();
    $this->behindBy = 0;
    // Null stands for a GitHub that does not answer.
    Http::fake(['api.github.com/repos/org/app/compare/*' => fn () => $this->behindBy === null ? Http::response([], 502) : Http::response(['behind_by' => $this->behindBy])]);
});

/** @param  array<string, mixed>  $attributes */
function ciCardThread(string $state = 'failed', array $attributes = []): Thread
{
    $stop = $state === 'failed' ? ['stop_summary' => TaskStop::ciStillFailing(2, ['Tests'], 'detail')->summary] : [];
    $task = YakTask::factory()->{$state}()->create(['repo' => 'org/app', 'branch_name' => 'yak/ci-1', 'pr_url' => 'https://github.com/org/app/pull/7', 'started_by_user_id' => test()->user->id, ...$stop, ...$attributes]);

    return Thread::query()->findOrFail($task->thread_id);
}

/** @return array<string, mixed> */
function ciCardRun(string $name, ?string $conclusion = 'success', string $status = 'completed', ?string $title = null): array
{
    return ['name' => $name, 'status' => $status, 'conclusion' => $conclusion, 'html_url' => "https://github.com/org/app/runs/{$name}", 'started_at' => '2026-03-11T09:00:00Z', 'completed_at' => $status === 'completed' ? '2026-03-11T09:00:15Z' : null, 'output' => ['title' => $title]];
}

/**
 * @param  list<array<string, mixed>>  $branch
 * @param  list<array<string, mixed>>  $default
 */
function ciCardAnswers(array $branch, array $default = []): void
{
    Http::fake([CI_CARD_BRANCH_CHECKS => Http::response(['check_runs' => $branch]), CI_CARD_DEFAULT_CHECKS => Http::response(['check_runs' => $default])]);
}

/** @return array<string, mixed>|null */
function ciCardRead(Thread $thread): ?array
{
    ThreadCiChecks::sync($thread);

    return ThreadCiChecks::for($thread, test()->user)['data'] ?? null;
}

it('shows running checks while CI runs, without a re-run and without reading the default branch', function (): void {
    $thread = ciCardThread('awaitingCi');
    Http::fake([CI_CARD_BRANCH_CHECKS => Http::response(['check_runs' => [ciCardRun('Tests', null, 'in_progress'), ciCardRun('Lint'), ciCardRun('Docs', 'skipped')]])]);

    $checks = ciCardRead($thread);

    expect($checks['state'])->toBe('running')
        ->and($checks['counts'])->toBe(['failing' => 0, 'passed' => 1, 'skipped' => 1, 'running' => 1])
        ->and(array_column($checks['checks'], 'name'))->toBe(['Tests', 'Lint', 'Docs'])
        ->and($checks['canRerun'])->toBeFalse();
});

it('marks a failure shared with the default branch and offers the re-run only to who can drive the thread', function (): void {
    $thread = ciCardThread('failed', ['ci_diagnosis' => ['why' => 'Advisories.', 'next' => 'Upgrade.']]);
    ciCardAnswers([ciCardRun('Audit', 'failure', title: 'two advisories'), ciCardRun('Tests')], [ciCardRun('Audit', 'failure')]);

    $checks = ciCardRead($thread);

    expect($checks['state'])->toBe('failed')
        ->and($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['checks'][0])->toMatchArray(['name' => 'Audit', 'status' => 'failed', 'title' => 'two advisories', 'durationSeconds' => 15, 'alsoFailsOnDefaultBranch' => true])
        ->and($checks['diagnosis'])->toBe(['why' => 'Advisories.', 'next' => 'Upgrade.'])
        ->and($checks['defaultBranchWait'])->toBeNull()
        ->and($checks['canRerun'])->toBeTrue();

    $thread->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => $this->user->id]);

    expect(ThreadCiChecks::for($thread, $this->user)['data']['canRerun'])->toBeTrue()
        ->and(ThreadCiChecks::for($thread, User::factory()->create())['data']['canRerun'])->toBeFalse()
        ->and(ThreadCiChecks::for($thread, null)['data']['canRerun'])->toBeFalse();
});

it('calls a failure shared only when every failing check also fails on the default branch', function (): void {
    $thread = ciCardThread();
    Http::fake([
        CI_CARD_BRANCH_CHECKS => Http::sequence()
            ->push(['check_runs' => [ciCardRun('Tests', 'failure')]])
            ->push(['check_runs' => [ciCardRun('Audit', 'failure'), ciCardRun('Tests', 'failure')]])
            ->push(['check_runs' => [ciCardRun('Tests', 'failure')]]),
        CI_CARD_DEFAULT_CHECKS => Http::sequence()
            ->push(['check_runs' => [ciCardRun('Tests')]])
            ->push(['check_runs' => [ciCardRun('Audit', 'failure'), ciCardRun('Tests')]])
            ->push([], 500),
    ]);

    $ownFailure = ciCardRead($thread);
    $oneOfTwo = ciCardRead($thread);
    $unreadable = ciCardRead($thread);

    expect($ownFailure['sharedWithDefaultBranch'])->toBeFalse()
        ->and($ownFailure['checks'][0]['alsoFailsOnDefaultBranch'])->toBeFalse()
        ->and($oneOfTwo['sharedWithDefaultBranch'])->toBeFalse()
        ->and(array_column($oneOfTwo['checks'], 'alsoFailsOnDefaultBranch', 'name'))->toBe(['Audit' => true, 'Tests' => false])
        ->and($unreadable['checks'][0]['alsoFailsOnDefaultBranch'])->toBeNull()
        ->and($unreadable['sharedWithDefaultBranch'])->toBeFalse();
});

it('carries the wait of a task parked on the default branch', function (): void {
    $thread = ciCardThread('awaitingCi', ['waiting_on_default_branch_at' => '2026-03-11 08:10:00', 'default_branch_wait_checks' => ['Audit']]);
    ciCardAnswers([ciCardRun('Audit', 'failure'), ciCardRun('Tests')], [ciCardRun('Audit', 'failure')]);

    $checks = ciCardRead($thread);

    expect($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['defaultBranchWait'])->toBe(['since' => '2026-03-11T08:10:00+00:00', 'limitHours' => 24]);
});

it('carries the wait of a later push, also when the default branch runs the same tests under another name', function (): void {
    $thread = ciCardThread('success');
    ThreadRepository::query()->updateOrCreate(['thread_id' => $thread->id, 'repo' => 'org/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'ci_status' => 'failing'])
        ->forceFill(['waiting_on_default_branch_at' => '2026-03-11 08:10:00', 'default_branch_wait_checks' => ['Tests 5']])->save();
    ciCardAnswers([ciCardRun('Tests 2', 'failure')], [ciCardRun('Tests 5', 'failure')]);

    $checks = ciCardRead($thread);

    expect($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['defaultBranchWait'])->toBe(['since' => '2026-03-11T08:10:00+00:00', 'limitHours' => 24]);
});

it('names the fix in another thread only when it covers every failing check', function (array $failing, bool $isNamed): void {
    $thread = ciCardThread('success');
    $fix = YakTask::factory()->create(['repo' => 'org/app', 'source' => 'ci-failure', 'pr_url' => 'https://github.com/org/app/pull/9', 'pr_number' => 9]);
    CiFailureClaim::factory()->create(['repo' => 'org/app', 'job_name' => 'Audit', 'yak_task_id' => $fix->id]);
    ThreadRepository::query()->updateOrCreate(['thread_id' => $thread->id, 'repo' => 'org/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'ci_status' => 'failing'])
        ->forceFill(['ci_checks' => array_map(fn (string $name): array => ['name' => $name, 'state' => 'failing', 'testClasses' => []], $failing), 'waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]])->save();
    ciCardAnswers(array_map(fn (string $name): array => ciCardRun($name, 'failure'), $failing));

    $checks = ciCardRead($thread);

    expect($checks['fix'])->toBe($isNamed ? ['state' => 'open', 'number' => 9, 'url' => 'https://github.com/org/app/pull/9', 'isAwaited' => true] : null)
        ->and($checks['defaultBranchWait'])->toBeNull();
})->with(['all' => [['Audit'], true], 'some' => [['Audit', 'Tests'], false]]);

it('has no card when GitHub cannot be read, nothing ran or everything passed', function (): void {
    $thread = ciCardThread();
    Http::fake([CI_CARD_BRANCH_CHECKS => Http::sequence()
        ->push([], 502)
        ->push(['check_runs' => []])
        ->push(['check_runs' => [ciCardRun('Tests')]])]);

    expect(ciCardRead($thread))->toBeNull()
        ->and(ciCardRead($thread))->toBeNull()
        ->and(ciCardRead($thread))->toBeNull();
    Http::assertSentCount(3);
});

it('reads nothing for a stop that CI did not cause or a repository without GitHub Actions', function (): void {
    $otherStop = TaskStop::yakSideProblem('Sandbox resume failed (exit 1): Error: The container is already running');
    Http::fake();

    expect(ciCardRead(ciCardThread('failed', ['stop_summary' => $otherStop->summary, 'error_log' => $otherStop->detail])))->toBeNull();

    $stoppedOnCi = ciCardThread();
    Repository::query()->where('slug', 'org/app')->update(['ci_system' => 'none']);

    expect(ciCardRead($stoppedOnCi))->toBeNull();
    Http::assertNothingSent();
});

it('shows the checks of a retry that changed nothing and could not re-run CI', function (): void {
    $thread = ciCardThread('failed', ['stop_summary' => TaskStop::yakSideProblem('x')->summary, 'error_log' => 'Retry made no changes to the branch, so CI could not run again on it.']);
    ciCardAnswers([ciCardRun('Audit', 'failure')], [ciCardRun('Audit', 'failure')]);

    expect(ciCardRead($thread)['sharedWithDefaultBranch'])->toBeTrue();
});

it('shows nothing for a branch Yak has not pushed yet, without reporting an error', function (): void {
    $thread = ciCardThread('success', ['pr_url' => null]);
    Http::fake([CI_CARD_BRANCH_CHECKS => Http::response(['message' => 'No commit found for SHA: yak/ci-1', 'status' => '422'], 422)]);
    $this->spy(ExceptionHandler::class);

    ThreadCiChecks::sync($thread);
    $fetched = ThreadCiChecks::for($thread, $this->user);
    (new RefreshRemoteReadJob('thread-ci-checks:org/app:yak/ci-1', new SerializableClosure(static fn (): array => ThreadCiChecks::fetchRunsOrFail(99999, 'org/app', 'yak/ci-1', 'main')), RemoteAudience::forThread($thread)))->handle();

    expect($fetched['state'])->toBe('ready')
        ->and($fetched['data'])->toBeNull()
        ->and(ThreadCiChecks::for($thread, $this->user)['state'])->toBe('ready');
    $this->app->make(ExceptionHandler::class)->shouldNotHaveReceived('report', [Mockery::type(RequestException::class)]);

    $this->withoutVite()->actingAs($this->user)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('ciChecks', null));
});

it('puts the checks card on the thread page from the cache and never reads GitHub while it renders', function (): void {
    $thread = ciCardThread();
    ciCardAnswers([ciCardRun('Tests', 'failure')], [ciCardRun('Tests')]);
    $this->withoutVite()->actingAs($this->user);

    $this->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('card', 'ci_checks')
        ->where('ciChecks.state', 'loading')
        ->where('ciChecks.data', null));
    Queue::assertPushed(RefreshRemoteReadJob::class);
    Http::assertNothingSent();

    ThreadCiChecks::sync($thread);
    $sent = Http::recorded()->count();

    $this->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('card', 'ci_checks')
        ->where('ciChecks.state', 'ready')
        ->where('ciChecks.data.state', 'failed')
        ->where('ciChecks.data.checks.0.name', 'Tests'));

    $this->travel(40)->seconds();
    $stale = ThreadCiChecks::for($thread, $this->user);

    expect($stale['state'])->toBe('refreshing')
        ->and($stale['data']['state'])->toBe('failed');
    Http::assertSentCount($sent);
});

it('keeps the last checks when a read fails and tells the open pages about every failed read', function (): void {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = ciCardThread();
    Http::fake([
        CI_CARD_BRANCH_CHECKS => Http::sequence()
            ->push(['check_runs' => [ciCardRun('Tests', 'failure')]])
            ->whenEmpty(Http::response(['message' => 'ghs_secret_token'], 502)),
        CI_CARD_DEFAULT_CHECKS => Http::response(['check_runs' => [ciCardRun('Tests')]]),
    ]);
    ThreadCiChecks::sync($thread);
    $this->travel(2)->seconds();

    expect(ThreadCiChecks::sync($thread))->toBeTrue()
        ->and(ThreadCiChecks::sync($thread))->toBeTrue();

    $fetched = ThreadCiChecks::for($thread, $this->user);

    expect($fetched['state'])->toBe('unreachable')
        ->and($fetched['data']['state'])->toBe('failed')
        ->and($fetched['error'])->not->toContain('ghs_secret_token');

    Event::assertNotDispatched(ThreadEventBroadcast::class);
    (new SyncThreadCiChecksJob($thread->id))->handle();
    Event::assertDispatched(ThreadEventBroadcast::class);
});

it('reads the checks again when GitHub does not answer in time', function (): void {
    Exceptions::fake();
    Sleep::fake();
    Http::fake([CI_CARD_BRANCH_CHECKS => Http::sequence()
        ->pushFailedConnection('cURL error 28: Resolving timed out after 2000 milliseconds')
        ->push(['check_runs' => [ciCardRun('Tests', null, 'in_progress')]])]);

    expect(ThreadCiChecks::fetchRunsOrFail(99999, 'org/app', 'yak/ci-1', 'main')['runs'])->toHaveCount(1);

    Http::assertSentCount(2);
    Exceptions::assertNothingReported();
});

it('reports a refused read of the checks but not a GitHub that stays silent', function (Closure $answer, int $attempts, int $reports): void {
    Exceptions::fake();
    Sleep::fake();
    Http::fake([CI_CARD_BRANCH_CHECKS => $answer()]);

    expect(fn () => ThreadCiChecks::fetchRunsOrFail(99999, 'org/app', 'yak/ci-1', 'main'))->toThrow(RuntimeException::class, 'GitHub did not answer.');

    Http::assertSentCount($attempts);
    Exceptions::assertReportedCount($reports);
})->with([
    'silent' => [fn () => Http::failedConnection('cURL error 28: Resolving timed out after 2000 milliseconds'), 2, 0],
    'refused' => [fn () => Http::response([], 403), 1, 1],
]);

it('changes the show key only when what the card shows changes', function (): void {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = ciCardThread('awaitingCi');
    Http::fake([
        CI_CARD_BRANCH_CHECKS => Http::sequence()
            ->push(['check_runs' => [ciCardRun('Tests', 'failure')]])
            ->push(['check_runs' => [ciCardRun('Tests', 'failure')]])
            ->push(['check_runs' => [ciCardRun('Tests', null, 'in_progress')]]),
        CI_CARD_DEFAULT_CHECKS => Http::response(['check_runs' => []]),
    ]);
    $keys = [ThreadShowChanged::key($thread->id)];

    foreach (range(1, 3) as $read) {
        (new SyncThreadCiChecksJob($thread->id))->handle();
        $keys[] = ThreadShowChanged::key($thread->id);
    }

    expect($keys[1])->not->toBe($keys[0])
        ->and($keys[2])->toBe($keys[1])
        ->and($keys[3])->not->toBe($keys[2])
        ->and(Event::dispatched(ThreadEventBroadcast::class))->toHaveCount(2);
});

it('queues one re-run and the retry of the read without calling GitHub', function (): void {
    $thread = ciCardThread();
    $this->actingAs($this->user);

    $this->post("/threads/{$thread->public_id}/ci/rerun")->assertRedirect();
    $this->post("/threads/{$thread->public_id}/ci/rerun");
    $this->post("/threads/{$thread->public_id}/ci/refresh")->assertRedirect();

    Queue::assertPushed(RerunThreadCiChecksJob::class, 1);
    Queue::assertPushed(SyncThreadCiChecksJob::class);
    expect(ActionRun::query()->where('kind', 'ci.rerun')->where('status', 'pending')->count())->toBe(1);
});

it('refuses a re-run on a closed thread, in the request and in the job', function (): void {
    $thread = ciCardThread();
    $run = ActionRuns::start($thread, 'ci.rerun', $this->user);
    $thread->update(['status' => 'closed']);
    Http::fake();

    $this->actingAs($this->user)->post("/threads/{$thread->public_id}/ci/rerun")->assertSessionHas('error', 'This thread has no CI to re-run.');
    Queue::assertNotPushed(RerunThreadCiChecksJob::class);

    (new RerunThreadCiChecksJob($run->id, $thread->id))->handle();

    expect($run->refresh()->status)->toBe('failed')
        ->and($run->message)->toBe('This thread has no CI to re-run.');
    Http::assertNothingSent();
});

it('re-runs only the failed workflow runs in the job', function (): void {
    $thread = ciCardThread();
    Http::fake([
        'api.github.com/repos/org/app/actions/runs/7/rerun-failed-jobs' => Http::response([], 201),
        'api.github.com/repos/org/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/app/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/app/actions/runs*' => Http::response(['workflow_runs' => [
            ['id' => 7, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'failure'],
            ['id' => 8, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'success'],
        ]]),
        'api.github.com/repos/org/app/commits/*' => Http::response(['check_runs' => []]),
    ]);
    $run = ActionRuns::start($thread, 'ci.rerun', $this->user);

    (new RerunThreadCiChecksJob($run->id, $thread->id))->handle();

    expect($run->refresh()->status)->toBe('done');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/actions/runs/7/rerun-failed-jobs'));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/actions/runs/8/rerun-failed-jobs'));
});

it('fails a refused re-run with a fixed sentence, never the words of GitHub', function (): void {
    $thread = ciCardThread();
    Http::fake([
        'api.github.com/repos/org/app/actions/runs/7/rerun-failed-jobs' => Http::response(['message' => 'ghs_secret_token is disabled'], 403),
        'api.github.com/repos/org/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/app/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/app/actions/runs*' => Http::response(['workflow_runs' => [['id' => 7, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'failure']]]),
    ]);
    $run = ActionRuns::start($thread, 'ci.rerun', $this->user);

    (new RerunThreadCiChecksJob($run->id, $thread->id))->handle();

    expect($run->refresh()->status)->toBe('failed')
        ->and($run->message)->toContain('did not accept the re-run')
        ->and($run->message)->not->toContain('ghs_secret_token');
});

/** @return array<string, mixed> The answers of GitHub for a check that fails on the branch alone, and for the update of the branch. */
function ciCardSyncAnswers(int $updateStatus = 202): array
{
    return [
        CI_CARD_BRANCH_CHECKS => Http::response(['check_runs' => [ciCardRun('Audit', 'failure')]]),
        CI_CARD_DEFAULT_CHECKS => Http::response(['check_runs' => [ciCardRun('Audit')]]),
        'api.github.com/repos/org/app/pulls/7/update-branch' => Http::response(['message' => 'ghs_secret_token'], $updateStatus),
    ];
}

function ciCardRow(Thread $thread, array $attributes = []): ThreadRepository
{
    return ThreadRepository::query()->updateOrCreate(['thread_id' => $thread->id, 'repo' => 'org/app'], [
        'role' => 'primary', 'sandbox_path' => '/workspace', 'pull_request_url' => 'https://github.com/org/app/pull/7', 'pull_request_number' => 7, 'pull_request_state' => 'open', ...$attributes,
    ]);
}

function ciCardSync(Thread $thread): ActionRun
{
    $run = ActionRuns::start($thread, SyncThreadBranchJob::KIND, test()->user);
    (new SyncThreadBranchJob($run->id, $thread->id))->handle();

    return $run->refresh();
}

it('says how far the branch is behind the base of its pull request, and nothing when GitHub cannot say or the pull request ended', function (): void {
    $thread = ciCardThread();
    ciCardRow($thread, ['pull_request_base_branch' => 'release']);
    Http::fake(ciCardSyncAnswers());
    $this->behindBy = 12;

    expect(ciCardRead($thread))->toMatchArray(['baseBranch' => 'release', 'behindBy' => 12, 'isSynced' => false]);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '/compare/release...'));

    $this->behindBy = null;

    expect(ciCardRead($thread)['behindBy'])->toBeNull();

    $this->behindBy = 12;
    YakTask::query()->where('thread_id', $thread->id)->update(['pr_closed_at' => now()]);

    expect(ciCardRead($thread)['behindBy'])->toBeNull();
});

it('queues one sync without calling GitHub, and refuses it on a closed thread', function (): void {
    $thread = ciCardThread();
    Http::fake();
    $this->actingAs($this->user);

    $this->post("/threads/{$thread->public_id}/ci/sync-branch")->assertRedirect();
    $this->post("/threads/{$thread->public_id}/ci/sync-branch");

    Queue::assertPushed(SyncThreadBranchJob::class, 1);
    $thread->update(['status' => 'closed']);
    $this->post("/threads/{$thread->public_id}/ci/sync-branch")->assertSessionHas('error', 'This thread has no branch to sync.');
    Queue::assertPushed(SyncThreadBranchJob::class, 1);
    Http::assertNothingSent();
});

it('merges the base branch and keeps the card until CI starts on the merge commit', function (): void {
    $thread = ciCardThread();
    $branchChecks = Http::sequence()
        ->push(['check_runs' => [ciCardRun('Audit', 'failure')]])
        ->push(['check_runs' => [ciCardRun('Audit', 'failure')]])
        ->push(['check_runs' => []])
        ->push(['check_runs' => [[...ciCardRun('Audit', null, 'in_progress'), 'html_url' => 'https://github.com/org/app/runs/new']]]);
    $this->behindBy = 12;
    Http::fake([...ciCardSyncAnswers(), CI_CARD_BRANCH_CHECKS => $branchChecks]);
    ciCardRead($thread);

    expect(ciCardSync($thread)->status)->toBe('done');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/pulls/7/update-branch'));

    expect(ThreadCiChecks::for($thread, $this->user)['data'])->toMatchArray(['state' => 'failed', 'behindBy' => 0, 'isSynced' => true])
        ->and(ciCardRead($thread))->toMatchArray(['state' => 'failed', 'isSynced' => true])
        ->and(ciCardRead($thread))->toMatchArray(['state' => 'running', 'isSynced' => false]);
});

it('tells a conflict from a branch that has everything and from a GitHub that refuses', function (int $behindBy, int $updateStatus, string $status, ?string $reason): void {
    $thread = ciCardThread();
    $row = ciCardRow($thread, ['pull_request_mergeable_state' => 'unknown']);
    $this->behindBy = $behindBy;
    Http::fake(ciCardSyncAnswers($updateStatus));

    $run = ciCardSync($thread);

    expect($run->status)->toBe($status)
        ->and($run->result['reason'] ?? null)->toBe($reason)
        ->and((string) $run->message)->not->toContain('ghs_secret_token')
        ->and($row->refresh()->pull_request_mergeable_state)->toBe($reason === SyncThreadBranchJob::CONFLICT ? 'dirty' : 'unknown')
        ->and(ciCardRead($thread)['conflictFix'])->toBe(['rowId' => $row->id, 'isUnderWay' => false]);
})->with([
    'conflict' => [12, 422, 'failed', SyncThreadBranchJob::CONFLICT],
    'nothing to merge' => [0, 422, 'done', null],
    'refused' => [12, 403, 'failed', SyncThreadBranchJob::REFUSED],
]);

it('leaves the branch alone while Yak works on it', function (): void {
    $thread = ciCardThread();
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);
    Http::fake();

    expect(ciCardSync($thread)->message)->toBe('Yak is working on this branch. Sync when it is done.');
    Http::assertNothingSent();
});

it('refuses to sync a thread on a computer', function (): void {
    $thread = ciCardThread();
    $thread->update(['owner_side' => ThreadOwnerSide::Device]);
    Http::fake();

    expect(ciCardSync($thread)->message)->toBe('This thread is on a computer now, so sync the branch there.');
    Http::assertNothingSent();
});

it('refuses to sync a branch whose pull request is merged or closed', function (string $column): void {
    $thread = ciCardThread(attributes: [$column => now()]);
    Http::fake();

    expect(ciCardSync($thread)->message)->toBe('This thread has no branch to sync.');
    Http::assertNothingSent();
})->with(['pr_merged_at', 'pr_closed_at']);
