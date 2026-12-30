<?php

use App\DataTransferObjects\TaskStop;
use App\Events\ThreadEventBroadcast;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\SyncThreadCiChecksJob;
use App\Jobs\Threads\RerunThreadCiChecksJob;
use App\Models\ActionRun;
use App\Models\CiFailureClaim;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadShowChanged;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\SerializableClosure\SerializableClosure;

beforeEach(function () {
    $this->withoutVite();
    Queue::fake();
    Cache::flush();
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    Repository::factory()->create(['slug' => 'org/app', 'github_full_name' => 'org/app', 'ci_system' => 'github_actions', 'default_branch' => 'main', 'is_active' => true]);
    $this->user = User::factory()->create();
});

function ciThread(User $user, string $state = 'awaitingCi', array $attributes = []): Thread
{
    $stop = $state === 'failed' ? ['stop_summary' => TaskStop::ciStillFailing(2, ['Tests'], 'detail')->summary] : [];
    $task = YakTask::factory()->{$state}()->create(['repo' => 'org/app', 'branch_name' => 'yak/ci-1', 'pr_url' => 'https://github.com/org/app/pull/7', 'started_by_user_id' => $user->id, ...$stop, ...$attributes]);

    return Thread::query()->findOrFail($task->thread_id);
}

function checkRun(string $name, string $status = 'completed', ?string $conclusion = 'success', array $extra = []): array
{
    return ['name' => $name, 'status' => $status, 'conclusion' => $conclusion, 'html_url' => "https://github.com/org/app/runs/{$name}", 'started_at' => '2026-11-27T10:00:00Z', 'completed_at' => $status === 'completed' ? '2026-11-27T10:00:15Z' : null, ...$extra];
}

/** What the checks card shows once the job that reads GitHub has run. */
function readThreadChecks(Thread $thread, User $user): ?array
{
    ThreadCiChecks::sync($thread);

    return ThreadCiChecks::for($thread, $user)['data'] ?? null;
}

function fakeChecks(array $branch, array|int $default = []): void
{
    Http::fake([
        'api.github.com/repos/org/app/commits/yak*' => Http::response(['check_runs' => $branch]),
        'api.github.com/repos/org/app/commits/main/check-runs*' => is_int($default) ? Http::response([], $default) : Http::response(['check_runs' => $default]),
    ]);
}

it('shows running checks while CI runs', function () {
    $thread = ciThread($this->user);
    fakeChecks([checkRun('Tests', 'in_progress', null), checkRun('Lint'), checkRun('Docs', 'completed', 'skipped')]);

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['state'])->toBe('running')
        ->and($checks['counts'])->toBe(['failing' => 0, 'passed' => 1, 'skipped' => 1, 'running' => 1])
        ->and(array_column($checks['checks'], 'name'))->toBe(['Tests', 'Lint', 'Docs'])
        ->and($checks['canRerun'])->toBeFalse();
});

it('marks a failure that also happens on the default branch as shared', function () {
    $thread = ciThread($this->user, 'failed', ['ci_diagnosis' => ['why' => 'Advisories.', 'next' => 'Upgrade.']]);
    fakeChecks(
        [checkRun('Audit', 'completed', 'failure', ['output' => ['title' => 'two advisories']]), checkRun('Tests')],
        [checkRun('Audit', 'completed', 'failure')],
    );

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['state'])->toBe('failed')
        ->and($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['checks'][0])->toMatchArray(['name' => 'Audit', 'status' => 'failed', 'title' => 'two advisories', 'durationSeconds' => 15, 'alsoFailsOnDefaultBranch' => true])
        ->and($checks['diagnosis'])->toBe(['why' => 'Advisories.', 'next' => 'Upgrade.'])
        ->and($checks['canRerun'])->toBeTrue();
});

it('carries the wait of a task parked on the default branch', function () {
    $thread = ciThread($this->user, 'awaitingCi', ['waiting_on_default_branch_at' => '2026-11-27 14:10:00', 'default_branch_wait_checks' => ['Audit']]);
    fakeChecks([checkRun('Audit', 'completed', 'failure'), checkRun('Tests')], [checkRun('Audit', 'completed', 'failure')]);

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['defaultBranchWait'])->toBe(['since' => '2026-11-27T14:10:00+00:00', 'limitHours' => 24]);
});

it('carries the wait of a later push, also when the default branch runs the same tests under another name', function () {
    $thread = ciThread($this->user, 'success');
    ThreadRepository::query()->updateOrCreate(['thread_id' => $thread->id, 'repo' => 'org/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'ci_status' => 'failing'])
        ->forceFill(['waiting_on_default_branch_at' => '2026-11-27 14:10:00', 'default_branch_wait_checks' => ['Tests 5']])->save();
    fakeChecks([checkRun('Tests 2', 'completed', 'failure')], [checkRun('Tests 5', 'completed', 'failure')]);

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['sharedWithDefaultBranch'])->toBeTrue()
        ->and($checks['defaultBranchWait'])->toBe(['since' => '2026-11-27T14:10:00+00:00', 'limitHours' => 24]);
});

it('names the fix in another thread only when it covers every failing check', function (array $failing, ?array $expected) {
    $thread = ciThread($this->user, 'success');
    $fix = YakTask::factory()->create(['repo' => 'org/app', 'source' => 'ci-failure', 'pr_url' => 'https://github.com/org/app/pull/9', 'pr_number' => 9]);
    CiFailureClaim::factory()->create(['repo' => 'org/app', 'job_name' => 'Audit', 'yak_task_id' => $fix->id]);
    ThreadRepository::query()->updateOrCreate(['thread_id' => $thread->id, 'repo' => 'org/app'], ['role' => 'primary', 'sandbox_path' => '/workspace', 'ci_status' => 'failing'])
        ->forceFill(['ci_checks' => array_map(fn (string $name): array => ['name' => $name, 'state' => 'failing', 'testClasses' => []], $failing), 'waiting_on_default_branch_at' => now(), 'awaited_fix_task_ids' => [$fix->id]])->save();
    fakeChecks(array_map(fn (string $name): array => checkRun($name, 'completed', 'failure'), $failing));

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['fix'])->toBe($expected)->and($checks['defaultBranchWait'])->toBeNull();
})->with([
    'all' => [['Audit'], ['state' => 'open', 'number' => 9, 'url' => 'https://github.com/org/app/pull/9', 'isAwaited' => true]],
    'some' => [['Audit', 'Tests'], null],
]);

it('carries no wait for a shared failure Yak is not waiting on', function () {
    $thread = ciThread($this->user, 'failed');
    fakeChecks([checkRun('Audit', 'completed', 'failure')], [checkRun('Audit', 'completed', 'failure')]);

    expect(readThreadChecks($thread, $this->user)['defaultBranchWait'])->toBeNull();
});

it('marks a failure the default branch passes as caused by the branch', function () {
    $thread = ciThread($this->user, 'failed');
    fakeChecks([checkRun('Tests', 'completed', 'failure')], [checkRun('Tests')]);

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['sharedWithDefaultBranch'])->toBeFalse()
        ->and($checks['checks'][0]['alsoFailsOnDefaultBranch'])->toBeFalse();
});

it('does not call the failure shared while one of two failing checks passes on the default branch', function () {
    $thread = ciThread($this->user, 'failed');
    fakeChecks(
        [checkRun('Audit', 'completed', 'failure'), checkRun('Tests', 'completed', 'failure')],
        [checkRun('Audit', 'completed', 'failure'), checkRun('Tests')],
    );

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['sharedWithDefaultBranch'])->toBeFalse()
        ->and(array_column($checks['checks'], 'alsoFailsOnDefaultBranch', 'name'))->toBe(['Audit' => true, 'Tests' => false]);
});

it('leaves the default branch comparison open when it cannot be read', function () {
    $thread = ciThread($this->user, 'failed');
    fakeChecks([checkRun('Tests', 'completed', 'failure')], 500);

    $checks = readThreadChecks($thread, $this->user);

    expect($checks['checks'][0]['alsoFailsOnDefaultBranch'])->toBeNull()
        ->and($checks['sharedWithDefaultBranch'])->toBeFalse();
});

it('shows nothing when GitHub cannot be read, nothing ran, or everything passed', function () {
    $thread = ciThread($this->user, 'failed');

    fakeChecks([], 200);
    expect(readThreadChecks($thread, $this->user))->toBeNull();

    Cache::flush();
    Http::fake(['api.github.com/*' => Http::response([], 502)]);
    expect(readThreadChecks($thread, $this->user))->toBeNull();

    Cache::flush();
    fakeChecks([checkRun('Tests')]);
    expect(readThreadChecks($thread, $this->user))->toBeNull();
});

it('shows nothing for a branch Yak has not pushed yet, without reporting an error', function () {
    $thread = ciThread($this->user, 'success', ['pr_url' => null]);
    Http::fake(['api.github.com/repos/org/app/commits/yak*' => Http::response(['message' => 'No commit found for SHA: yak/ci-1', 'status' => '422'], 422)]);
    $this->spy(ExceptionHandler::class);

    ThreadCiChecks::sync($thread);
    $fetched = ThreadCiChecks::for($thread, $this->user);
    (new RefreshRemoteReadJob('thread-ci-checks:org/app:yak/ci-1', new SerializableClosure(static fn (): array => ThreadCiChecks::fetchRunsOrFail(99999, 'org/app', 'yak/ci-1', 'main')), RemoteAudience::forThread($thread)))->handle();

    expect($fetched['state'])->toBe('ready')
        ->and($fetched['data'])->toBeNull()
        ->and(ThreadCiChecks::for($thread, $this->user)['state'])->toBe('ready');
    $this->app->make(ExceptionHandler::class)->shouldNotHaveReceived('report', [Mockery::type(RequestException::class)]);

    $this->actingAs($this->user)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page->where('ciChecks', null));
});

it('shows nothing for a repository that does not use GitHub Actions', function () {
    Repository::query()->where('slug', 'org/app')->update(['ci_system' => 'none']);
    fakeChecks([checkRun('Tests', 'completed', 'failure')]);

    expect(readThreadChecks(ciThread($this->user, 'failed'), $this->user))->toBeNull();
    Http::assertNothingSent();
});

it('keeps the stop card of a run that stopped for a reason other than CI', function () {
    $stop = TaskStop::yakSideProblem('Sandbox resume failed (exit 1): Error: The container is already running');
    $thread = ciThread($this->user, 'failed', ['stop_summary' => $stop->summary, 'error_log' => $stop->detail]);
    fakeChecks([checkRun('Tests', 'completed', 'failure')], [checkRun('Tests')]);

    expect(readThreadChecks($thread, $this->user))->toBeNull();
    Http::assertNothingSent();
});

it('shows the checks of a retry that changed nothing and could not re-run CI', function () {
    $thread = ciThread($this->user, 'failed', ['stop_summary' => TaskStop::yakSideProblem('x')->summary, 'error_log' => 'Retry made no changes to the branch, so CI could not run again on it.']);
    fakeChecks([checkRun('Audit', 'completed', 'failure')], [checkRun('Audit', 'completed', 'failure')]);

    expect(readThreadChecks($thread, $this->user)['sharedWithDefaultBranch'])->toBeTrue();
});

it('replaces the stop card on the thread page with the checks card', function () {
    $thread = ciThread($this->user, 'failed');
    fakeChecks([checkRun('Tests', 'completed', 'failure')], [checkRun('Tests')]);
    ThreadCiChecks::sync($thread);
    Http::fake(fn () => throw new RuntimeException('The page read GitHub while it rendered'));

    $this->actingAs($this->user)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('card', 'ci_checks')
        ->where('ciChecks.state', 'ready')
        ->where('ciChecks.data.state', 'failed')
        ->where('ciChecks.data.checks.0.name', 'Tests'));

    Http::assertNothingSent();
});

it('queues the re-run of the failed checks without calling GitHub', function () {
    $thread = ciThread($this->user, 'failed');
    Http::preventStrayRequests();

    $this->actingAs($this->user)->post("/threads/{$thread->public_id}/ci/rerun")->assertRedirect();
    $this->actingAs($this->user)->post("/threads/{$thread->public_id}/ci/rerun");

    Queue::assertPushed(RerunThreadCiChecksJob::class, 1);
    expect(ActionRun::query()->where('kind', 'ci.rerun')->where('status', 'pending')->count())->toBe(1);
});

it('re-runs only the failed workflow runs in the job', function () {
    $thread = ciThread($this->user, 'failed');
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
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/actions/runs/7/rerun-failed-jobs'));
    Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/actions/runs/8/rerun-failed-jobs'));
});

it('fails the re-run with a fixed sentence, never GitHub\'s own words', function () {
    $thread = ciThread($this->user, 'failed');
    Http::fake([
        'api.github.com/repos/org/app/actions/runs/7/rerun-failed-jobs' => Http::response(['message' => 'ghs_secret_token is disabled'], 403),
        'api.github.com/repos/org/app/branches/*' => Http::response(['commit' => ['sha' => 'abc']]),
        'api.github.com/repos/org/app/commits/*/check-suites*' => Http::response(['check_suites' => []]),
        'api.github.com/repos/org/app/actions/runs*' => Http::response(['workflow_runs' => [
            ['id' => 7, 'head_sha' => 'abc', 'status' => 'completed', 'conclusion' => 'failure'],
        ]]),
    ]);
    $run = ActionRuns::start($thread, 'ci.rerun', $this->user);

    (new RerunThreadCiChecksJob($run->id, $thread->id))->handle();

    expect($run->refresh()->status)->toBe('failed')
        ->and($run->message)->not->toContain('ghs_secret_token')
        ->and($run->message)->toContain('did not accept the re-run');
});

it('reads GitHub again when Retry is pressed, in the background', function () {
    $thread = ciThread($this->user, 'failed');
    Http::preventStrayRequests();

    $this->actingAs($this->user)->post("/threads/{$thread->public_id}/ci/refresh")->assertRedirect();

    Queue::assertPushed(SyncThreadCiChecksJob::class);
});

it('shows a loading card and queues the read while nothing is cached', function () {
    $thread = ciThread($this->user, 'failed');
    Http::preventStrayRequests();

    $this->actingAs($this->user)->get("/threads/{$thread->public_id}")->assertInertia(fn (Assert $page) => $page
        ->where('card', 'ci_checks')
        ->where('ciChecks.state', 'loading')
        ->where('ciChecks.data', null));

    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('keeps the last checks and says GitHub is unreachable when a read fails', function () {
    $thread = ciThread($this->user, 'failed');
    Http::fakeSequence('api.github.com/repos/org/app/commits/yak*')
        ->push(['check_runs' => [checkRun('Tests', 'completed', 'failure')]])
        ->push(['message' => 'ghs_secret_token'], 502);
    Http::fake(['api.github.com/repos/org/app/commits/main/check-runs*' => Http::response(['check_runs' => [checkRun('Tests')]])]);
    ThreadCiChecks::sync($thread);
    $this->travel(2)->seconds();

    ThreadCiChecks::sync($thread);
    $fetched = ThreadCiChecks::for($thread, $this->user);

    expect($fetched['state'])->toBe('unreachable')
        ->and($fetched['data']['state'])->toBe('failed')
        ->and($fetched['error'])->not->toContain('ghs_secret_token');
});

it('tells the open pages about every failed read, so Retry always gets an answer', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = ciThread($this->user, 'failed');
    Http::fake(['api.github.com/*' => Http::response(['message' => 'ghs_secret_token'], 502)]);

    expect(ThreadCiChecks::sync($thread))->toBeTrue()
        ->and(ThreadCiChecks::sync($thread))->toBeTrue();

    (new SyncThreadCiChecksJob($thread->id))->handle();
    Event::assertDispatched(ThreadEventBroadcast::class);
});

it('shows the cached checks while it reads them again, so the page never waits on GitHub', function () {
    $thread = ciThread($this->user);
    fakeChecks([checkRun('Tests', 'in_progress', null)]);
    ThreadCiChecks::sync($thread);

    $this->travel(40)->seconds();
    Http::fake(fn () => throw new RuntimeException('The page read GitHub while it rendered'));

    $fetched = ThreadCiChecks::for($thread, $this->user);

    expect($fetched['state'])->toBe('refreshing')
        ->and($fetched['data']['state'])->toBe('running');
    Queue::assertPushed(RefreshRemoteReadJob::class);
});

it('changes the show key only when what the card shows changes', function () {
    Event::fake([ThreadEventBroadcast::class]);
    $thread = ciThread($this->user);
    Http::fakeSequence('api.github.com/repos/org/app/commits/yak*')
        ->push(['check_runs' => [checkRun('Tests', 'completed', 'failure')]])
        ->push(['check_runs' => [checkRun('Tests', 'completed', 'failure')]])
        ->push(['check_runs' => [checkRun('Tests', 'in_progress', null)]]);
    Http::fake(['api.github.com/repos/org/app/commits/main/check-runs*' => Http::response(['check_runs' => []])]);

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
