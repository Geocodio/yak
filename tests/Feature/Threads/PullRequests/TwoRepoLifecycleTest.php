<?php

use App\Actions\RecordPullRequestOutcome;
use App\Enums\RepositorySetupStatus;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Jobs\Threads\RetryRepositoryCiJob;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Teleport\EnsurePushedBranch;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\PullRequests\OpenPullRequest;
use App\Services\Threads\PullRequests\RepositoryCiRetry;
use App\Services\Threads\PullRequests\ThreadPullRequestSync;
use App\Services\Threads\PullRequests\ThreadRepositoryPullRequests;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSandbox;
use App\Services\Threads\UnpushedCommits;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

it('runs a thread with a primary, a changes and a context repo from push to close', function () {
    $keyPair = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($keyPair, $privateKey);
    config()->set('yak.channels.github.app_id', '12345');
    config()->set('yak.channels.github.private_key', $privateKey);
    config()->set('yak.channels.github.installation_id', 1);
    config()->set('yak.max_attempts', 3);
    Queue::fake([RetryRepositoryCiJob::class]);

    foreach (['acme/api', 'acme/web', 'acme/docs'] as $slug) {
        Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug, 'default_branch' => 'main', 'ci_system' => 'github_actions']);
    }
    $thread = Thread::factory()->create(['title' => 'Rename the widget', 'branch' => 'yak/rename', 'sandbox_state' => ThreadSandboxState::Running]);
    $api = ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/rename']);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/workspace/web']);
    $docs = ThreadRepository::factory()->for($thread)->context()->create(['repo' => 'acme/docs', 'sandbox_path' => '/workspace/docs']);
    YakTask::factory()->create(['thread_id' => $thread->id, 'result_summary' => 'Renamed the widget everywhere.']);

    $bodies = ['acme/api' => "Primary body\n\n<!-- yak:siblings -->\n\n<!-- /yak:siblings -->", 'acme/web' => ''];
    Http::fake([
        'api.github.com/app/installations/*/access_tokens' => Http::response(['token' => 't', 'expires_at' => now()->addHour()->toIso8601String()]),
        'api.github.com/repos/acme/web/pulls?*' => Http::response([]),
        'api.github.com/repos/acme/web/pulls' => Http::response(['number' => 9, 'html_url' => 'https://github.com/acme/web/pull/9', 'title' => 'Renamed the widget everywhere.']),
        'api.github.com/repos/acme/api/pulls/4' => fn ($request) => $request->method() === 'PATCH' ? Http::response([]) : Http::response(['body' => $bodies['acme/api']]),
        'api.github.com/repos/acme/web/pulls/9' => fn ($request) => $request->method() === 'PATCH' ? Http::response([]) : Http::response(['body' => $bodies['acme/web']]),
    ]);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('0123456789abcdef0123456789abcdef01234567'));
    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    $web->refresh();
    expect($web->branch)->toBe('yak/rename')->and($web->ci_status)->toBe('running');
    $touchedDocs = collect($sandboxes->calls)->contains(fn ($call) => str_contains(implode(' ', $call['arguments']['command'] ?? []), '/workspace/docs'));
    expect($touchedDocs)->toBeFalse();

    app(ThreadPullRequestSync::class)->recordOpened($api, 4, 'https://github.com/acme/api/pull/4', 'Rename widget');
    app(RepositoryCiRetry::class)->handleResult($web, true, null, 'abc');

    expect($web->refresh()->pull_request_number)->toBe(9)->and($web->pull_request_state)->toBe('open');
    $patches = Http::recorded(fn ($request) => $request->method() === 'PATCH');
    $apiPatch = $patches->last(fn ($pair) => str_contains($pair[0]->url(), 'acme/api'))[0]->data()['body'];
    expect($apiPatch)->toContain('acme/web#9')->toContain('acme/docs')->toContain('(this pull request)');

    app(RepositoryCiRetry::class)->handleResult($web, false, 'lint', 'def');
    Queue::assertPushed(RetryRepositoryCiJob::class, fn ($job) => $job->threadRepositoryId === $web->id);
    expect($web->refresh()->ci_retry_count)->toBe(1)->and($api->refresh()->ci_retry_count)->toBe(0);

    $this->mock(ThreadSandbox::class)->shouldReceive('destroy')->once();
    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/api/pull/4', merged: true);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Open);

    app(RecordPullRequestOutcome::class)->record('https://github.com/acme/web/pull/9', merged: true);
    expect($thread->refresh()->status)->toBe(ThreadStatus::Closed)->and($docs->refresh()->pull_request_url)->toBeNull();
});

it('keeps a manifest that links a sandbox path out of the stray work commit', function () {
    config()->set('yak.channels.github.installation_id', 0);
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main', 'ci_system' => 'none']);
    $thread = Thread::factory()->create(['title' => 'Rename the widget', 'sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/rename']);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/rename-web']);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result("composer.json\nsrc/Widget.php\n"));
    $sandboxes->queueExecResult(Process::result("+        \"url\": \"/home/yak/extras/lib\"\n"));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('1'));

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    $commands = collect($sandboxes->calls)->where('operation', 'exec')->map(fn (array $call): string => implode(' ', $call['arguments']['command']))->all();
    expect($commands)->toContain('git -C /home/yak/extras/web add -- src/Widget.php');
});

it('pushes a changes repo whose setup never finished, and flags the thread when GitHub refuses the push', function () {
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main', 'ci_system' => 'none']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->for($thread)->create(['repo' => 'acme/api', 'branch' => 'yak/rename']);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/rename', 'setup_status' => RepositorySetupStatus::Setup]);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('2'));
    $sandboxes->queueExecResult(Process::result(errorOutput: 'remote: Internal Server Error', exitCode: 128));

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($thread->fresh())
        ->unpushed_commits_error->toBe('Could not push acme/web: remote: Internal Server Error')
        ->unpushed_commits_attempts->toBe(0);
});

it('pushes a changes repo again after a turn when GitHub cannot be reached for a moment', function () {
    Sleep::fake();
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    $web = ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/rename']);
    $primary = Mockery::mock(EnsurePushedBranch::class);
    $primary->shouldReceive('pushPrimaryIfBehind')->twice()->andReturn(false);
    app()->instance(EnsurePushedBranch::class, $primary);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result(errorOutput: 'fatal: Could not resolve host: github.com', exitCode: 128));
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result());
    $sandboxes->queueExecResult(Process::result('abc1234'));

    app(UnpushedCommits::class)->pushAfterTurn($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBeNull()
        ->and($web->fresh()->last_pushed_sha)->toBe('abc1234');
    Sleep::assertSleptTimes(1);
});

it('flags the thread when publishing a changes repo fails before the push', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web']);
    app(SandboxManager::class)->queueExecResult(new RuntimeException('Instance is frozen'));

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBe('Could not push acme/web: Instance is frozen');
});

it('retries the changes repos on every push of the thread and keeps their failure when the primary push works', function () {
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'unpushed_commits_error' => 'Could not push acme/web: timeout', 'unpushed_commits_attempts' => 2, 'unpushed_commits_at' => now()]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/rename']);
    $primary = Mockery::mock(EnsurePushedBranch::class);
    $primary->shouldReceive('pushPrimaryIfBehind')->once()->andReturn(false);
    app()->instance(EnsurePushedBranch::class, $primary);

    $sandboxes = app(SandboxManager::class);
    $sandboxes->queueExecResult(Process::result('1'));
    $sandboxes->queueExecResult(Process::result(errorOutput: 'fatal: unable to access GitHub', exitCode: 128));

    app(UnpushedCommits::class)->push($thread->fresh());

    expect($thread->fresh())
        ->unpushed_commits_error->toBe('Could not push acme/web: fatal: unable to access GitHub')
        ->unpushed_commits_attempts->toBe(3);
});

it('records a failed changes repo on a thread whose owner released the held work', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE, 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web']);
    app(SandboxManager::class)->queueExecResult(new RuntimeException('Instance is frozen'));

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBe('Could not push acme/web: Instance is frozen');
});

it('counts one attempt for a turn whose changes repo push fails after the turn and again in the thread push', function () {
    Repository::factory()->create(['slug' => 'acme/web', 'github_full_name' => 'acme/web', 'default_branch' => 'main']);
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'branch' => 'yak/rename', 'last_pushed_sha' => null]);
    $primary = Mockery::mock(EnsurePushedBranch::class);
    $primary->shouldReceive('pushPrimaryIfBehind')->once()->andReturn(false);
    app()->instance(EnsurePushedBranch::class, $primary);
    $sandboxes = app(SandboxManager::class);
    foreach ([[], ['1'], ['', 'remote: Internal Server Error', 128], ['1'], ['', 'remote: Internal Server Error', 128]] as $answer) {
        $sandboxes->queueExecResult(Process::result($answer[0] ?? '', $answer[1] ?? '', $answer[2] ?? 0));
    }

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);
    app(UnpushedCommits::class)->push($thread);

    expect($thread->fresh())->unpushed_commits_error->toBe('Could not push acme/web: remote: Internal Server Error')->unpushed_commits_attempts->toBe(1);
});

it('leaves a changes repo that is still cloning alone', function () {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web', 'setup_status' => RepositorySetupStatus::Cloning]);

    app(ThreadRepositoryPullRequests::class)->publishChangedRepositories($thread);

    expect(app(SandboxManager::class)->calls)->toBeEmpty();
});

it('keeps work that waits for the owner marked held when a changes repo fails in the thread push', function () {
    $thread = Thread::factory()->private(User::factory()->create())->create(['sandbox_state' => ThreadSandboxState::Running, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);
    ThreadRepository::factory()->for($thread)->changes()->create(['repo' => 'acme/web', 'sandbox_path' => '/home/yak/extras/web']);
    $primary = Mockery::mock(EnsurePushedBranch::class);
    $primary->shouldReceive('pushPrimaryIfBehind')->once()->andReturn(false);
    app()->instance(EnsurePushedBranch::class, $primary);
    app(SandboxManager::class)->queueExecResult(new RuntimeException('Instance is frozen'));

    app(UnpushedCommits::class)->push($thread);

    expect($thread->fresh()->unpushed_commits_error)->toBe(ThreadPublishGuard::HELD_MESSAGE);
});

it('opens a pull request after a recovered push only when a failed push held it back', function () {
    $thread = Thread::factory()->create(['branch' => 'yak/rename', 'unpushed_commits_error' => 'Could not push acme/web: timeout']);
    $key = "open-pull-request:waits-for-push:{$thread->id}";
    $opener = app(OpenPullRequest::class);

    $opener->openAfterRecoveredPush($thread);
    expect(Cache::has($key))->toBeFalse();

    $opener->openAfterTurn($thread);
    expect(Cache::has($key))->toBeTrue();

    $thread->unpushed_commits_error = null;
    $opener->openAfterRecoveredPush($thread);
    expect(Cache::has($key))->toBeFalse();
});
