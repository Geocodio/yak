<?php

use App\DataTransferObjects\TaskStop;
use App\Enums\DeploymentStatus;
use App\Enums\RestoreStepName;
use App\Enums\RestoreStepStatus;
use App\Enums\StopKind;
use App\Enums\TeleportState;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadShareMode;
use App\Enums\ThreadVisibility;
use App\Enums\TurnState;
use App\Jobs\RefreshRemoteReadJob;
use App\Jobs\Threads\RebuildElsewhereJob;
use App\Models\Artifact;
use App\Models\BranchDeployment;
use App\Models\ClaudeAccount;
use App\Models\ClaudeAccountUsageSample;
use App\Models\Connection;
use App\Models\CoOwnerRequest;
use App\Models\Device;
use App\Models\GitHubInstallationToken;
use App\Models\HeldThreadEvent;
use App\Models\OnePasswordVault;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadConnectionRequest;
use App\Models\ThreadDiff;
use App\Models\ThreadGitHubLinkRequest;
use App\Models\ThreadRepository;
use App\Models\ThreadRestoreStep;
use App\Models\ThreadSecret;
use App\Models\ThreadSecretRequest;
use App\Models\ThreadSession;
use App\Models\User;
use App\Models\YakTask;
use App\Services\OnePassword\VaultReads;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteRead;
use App\Services\SessionStore\SessionStore;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\ThreadSharing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\SavedPage;

/*
 * The thread pages with a card or a notice, as page tests open them (tests/Pages/cards).
 * UPDATE_PAGE_FIXTURES=1 saves them again.
 */
beforeEach(function (): void {
    SavedPage::start();
    Queue::fake();
    $this->jane = User::factory()->withGitHub(4242, 'jane-cooper')->create(['name' => 'Jane Cooper', 'email' => 'jane@example.com']);
    $this->priya = User::factory()->create(['name' => 'Priya Shah', 'email' => 'priya@example.com']);
    $this->actingAs($this->jane);
});

/**
 * A thread of Jane's with its task. `$state` is a state of the task factory.
 *
 * @param  array<string, mixed>  $threadAttributes
 * @param  array<string, mixed>  $taskAttributes
 * @return array{0: Thread, 1: YakTask}
 */
function savedCardsThread(array $threadAttributes = [], string $state = 'success', array $taskAttributes = []): array
{
    $thread = Thread::factory()->create([
        'public_id' => 'thread01',
        'created_by_user_id' => test()->jane->id,
        'title' => 'Add rate limit headers',
        'repo' => 'acme/app',
        ...$threadAttributes,
    ]);
    $task = YakTask::factory()->{$state}()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'description' => 'Add rate limit headers', 'source' => 'dashboard', ...$taskAttributes]);

    return [$thread, $task];
}

function cardsRepository(string $slug = 'acme/app'): Repository
{
    return Repository::query()->where('slug', $slug)->first() ?? Repository::factory()->create(['slug' => $slug, 'github_full_name' => $slug, 'is_active' => true]);
}

/**
 * Opens the page once so it queues its background reads, then runs them: the saved page is the one a person sees
 * once the reads have landed.
 *
 * @param  list<string>  $alsoFetches
 */
function landBackgroundReads(Thread $thread, array $alsoFetches = []): void
{
    configureFakeGitHubApp();
    Http::fake(gitHubTokenFake() + [
        'api.github.com/user/*' => Http::response(['login' => test()->jane->github_login]),
        'api.github.com/repos/*/collaborators/*/permission' => Http::response(['role_name' => 'write']),
        // The background search for work that already exists finds nothing; no saved page shows it.
        'api.github.com/graphql' => Http::response([], 500),
    ]);
    test()->get(route('threads.show', $thread))->assertOk();

    foreach ($alsoFetches as $address) {
        test()->getJson($address)->assertOk();
    }

    runPushedJobs(RefreshRemoteReadJob::class);
}

/** A change held for a co-owner. Jane is asked, Priya asked her. */
function heldForCoOwner(): array
{
    $repository = cardsRepository();
    $repository->update(['default_responsible_user_id' => User::factory()->create(['name' => 'Sam Lee'])->id]);
    [$thread, $task] = savedCardsThread([], 'awaitingCoOwner', ['started_by_user_id' => test()->priya->id, 'branch_name' => 'yak/rate-limit-headers']);
    $request = CoOwnerRequest::factory()->create([
        'task_id' => $task->id,
        'repository_id' => $repository->id,
        'asked_user_ids' => [test()->jane->id],
        'additions' => 84,
        'deletions' => 2,
        'file_count' => 3,
    ]);
    Cache::put("co-owner-write-access:{$repository->id}:" . test()->jane->github_id, 'write', now()->addMinutes(10));

    return [$thread, $request];
}

/** A thread that Yak cannot go on with, in the state that the notices show. */
function savedBlockedThread(ThreadBlockReason $reason, array $attributes = []): Thread
{
    return savedCardsThread(['blocked_reason' => $reason, 'blocked_at' => now(), 'owner_user_id' => test()->jane->id, ...$attributes], 'running')[0];
}

/** A thread in the middle of a turn whose server gives no answer. */
function threadOnLostServer(): Thread
{
    $thread = savedBlockedThread(ThreadBlockReason::ServerUnreachable, [
        'sandbox_host' => 'runner-1',
        'sandbox_container' => 'yak-thread-1',
        'sandbox_state' => ThreadSandboxState::Running,
        'blocked_at' => now()->subMinutes(4),
        'work_saved_at' => now()->subMinutes(35),
    ]);
    TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinutes(20)]);

    return $thread;
}

/** A thread whose sandbox is rebuilt: two steps done, the third running or failed. */
function rebuildingThread(bool $hasFailed = false): Thread
{
    $thread = Thread::factory()->create([
        'public_id' => 'thread01',
        'created_by_user_id' => test()->jane->id,
        'title' => 'Add rate limit headers',
        'repo' => 'acme/site',
        'branch' => 'yak/fix-login',
        'sandbox_state' => ThreadSandboxState::Starting,
        'blocked_reason' => $hasFailed ? ThreadBlockReason::RestoreFailed : null,
    ]);
    $steps = [RestoreStepName::CreateSandbox, RestoreStepName::CheckoutBranch, RestoreStepName::RunSetupScript, RestoreStepName::RunRefreshTriggers, RestoreStepName::RestoreSessionFiles, RestoreStepName::PrepareEnvironment];

    foreach ($steps as $index => $step) {
        $factory = ThreadRestoreStep::factory();
        $factory = match (true) {
            $index < 2 => $factory->state(['status' => RestoreStepStatus::Succeeded, 'started_at' => now()->subSeconds(10), 'finished_at' => now()->subSeconds(8)]),
            $index === 2 && $hasFailed => $factory->failed('Setup script failed with exit code 127')->state(['output' => "npm ci\nsh: 1: composer: not found\nline three\nline four\nline five\nline six"]),
            $index === 2 => $factory->state(['status' => RestoreStepStatus::Running, 'started_at' => now(), 'output' => "npm ci\nadded 120 packages"]),
            default => $factory,
        };
        $factory->create(['thread_id' => $thread->id, 'position' => $index + 1, 'step' => $step]);
    }

    return $thread;
}

it('saves a change that is held for a co-owner', function (): void {
    [$thread] = heldForCoOwner();
    landBackgroundReads($thread);

    SavedPage::thread('thread/cards/co-owner', $thread);
});

it('saves the held change as the person who asked sees it', function (): void {
    [$thread] = heldForCoOwner();
    $this->actingAs($this->priya);
    landBackgroundReads($thread);

    SavedPage::thread('thread/cards/co-owner-requester', $thread);
});

it('saves an early warning that the requester answers', function (): void {
    $repository = cardsRepository();
    [$thread] = savedCardsThread([], 'running', ['early_warning' => ['areas' => [['name' => 'API response pipeline', 'risk' => 'high']], 'state' => 'shown'], 'started_by_user_id' => test()->jane->id]);
    $sam = User::factory()->withGitHub(11, 'sam-lee')->create(['name' => 'Sam Lee']);
    RemoteRead::put("co-owner-write-access:{$repository->id}:{$sam->github_id}", 'write');

    landBackgroundReads($thread, [route('threads.co-owner.candidates', $thread)]);

    SavedPage::thread('thread/cards/early-warning', $thread, [route('threads.co-owner.candidates', $thread)]);
});

it('saves a thread that Yak stopped', function (): void {
    cardsRepository();
    cardsRepository('acme/site');
    [$thread] = savedCardsThread([], 'failed', ['pr_url' => null, 'stop_kind' => StopKind::YakStopped, 'stop_summary' => 'CI failed twice on the same test.']);

    SavedPage::thread('thread/cards/stopped', $thread);
});

it('saves a thread whose last request failed after the work was done', function (): void {
    cardsRepository();
    [$thread, $task] = savedCardsThread(['owner_user_id' => test()->jane->id], 'success', ['pr_url' => null, 'started_by_user_id' => test()->jane->id]);
    TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => TurnState::Failed,
        'finished_at' => now(),
        'last_result_event' => ['type' => 'result', 'is_error' => true, 'result' => 'API Error: 403 unknown placeholder'],
        'runner_failure' => ['category' => 'proxy_rejected', 'summary' => 'Claude refused the credentials Yak gave this thread, also after Yak restarted it with fresh ones.', 'detail' => "Yak's auth proxy refused the sandbox's Claude credentials"],
    ]);

    SavedPage::thread('thread/cards/later-request-failed', $thread);
});

it('saves a thread that waits because the API of Claude does not answer', function (): void {
    cardsRepository();
    [$thread, $task] = savedCardsThread(['owner_user_id' => test()->jane->id], 'running', ['pr_url' => null, 'started_by_user_id' => test()->jane->id]);
    TaskRun::factory()->create([
        'yak_task_id' => $task->id,
        'thread_id' => $thread->id,
        'turn_state' => TurnState::Running,
        'started_at' => now()->subMinutes(4),
        'finished_at' => null,
        'claude_wait' => ['cause' => 'overloaded', 'since' => now()->subMinute()->toIso8601String(), 'waits' => 1, 'retryAt' => now()->addMinutes(4)->toIso8601String()],
    ]);

    $thread->forceFill(['runner_restart_at' => now()->addMinutes(4)])->save();

    SavedPage::thread('thread/cards/claude-wait', $thread);
});

it('saves connection requests that wait on a person', function (): void {
    [$thread] = savedCardsThread(['owner_user_id' => test()->jane->id], 'running');
    $analytics = Connection::factory()->sensitive()->create(['name' => 'Analytics', 'slug' => 'analytics']);
    $billing = Connection::factory()->create(['name' => 'Billing', 'slug' => 'billing']);
    ThreadConnectionRequest::query()->create(['thread_id' => $thread->id, 'connection_id' => $analytics->id, 'user_id' => test()->jane->id, 'kind' => 'sensitive', 'state' => 'open']);
    ThreadConnectionRequest::query()->create(['thread_id' => $thread->id, 'connection_id' => $billing->id, 'user_id' => test()->priya->id, 'kind' => 'sign_in', 'state' => 'open']);
    ThreadGitHubLinkRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->jane->id, 'reason' => 're-run the failed lint job on #412']);

    SavedPage::thread('thread/cards/connections', $thread);
});

it('saves the cards that ask for a key, and the keys a thread has', function (): void {
    cardsRepository();
    [$thread] = savedCardsThread();
    $vault = OnePasswordVault::factory()->create(['user_id' => test()->jane->id]);
    $key = VaultReads::itemsKey($vault->refresh());
    RemoteRead::put($key, ['data' => [['id' => 'item1', 'title' => 'Postmark, test server', 'category' => 'API_CREDENTIAL', 'hosts' => []], ['id' => 'item2', 'title' => 'Reports database', 'category' => 'DATABASE', 'hosts' => []]], 'error' => null]);
    RemoteRead::put("{$key}:item1", ['data' => [['id' => 'credential', 'label' => 'credential', 'isSecret' => true], ['id' => 'x2', 'label' => 'account id', 'isSecret' => false]], 'error' => null]);
    RemoteRead::put("{$key}:item2", ['data' => [['id' => 'password', 'label' => 'password', 'isSecret' => true], ['id' => 'x1', 'label' => 'read-only password', 'isSecret' => true], ['id' => 'hostname', 'label' => 'server', 'isSecret' => false], ['id' => 'username', 'label' => 'username', 'isSecret' => false]], 'error' => null]);
    ThreadSecretRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->jane->id]);
    ThreadSecretRequest::factory()->visible()->create(['thread_id' => $thread->id, 'user_id' => test()->jane->id, 'variable' => 'MYSQL_PWD', 'also' => ['MYSQL_HOST', 'MYSQL_USER'], 'label' => 'the reports database', 'reason' => 'check the new query on real tables']);
    ThreadSecretRequest::factory()->create(['thread_id' => $thread->id, 'user_id' => test()->priya->id, 'label' => 'Stripe', 'variable' => 'STRIPE_KEY', 'hosts' => ['api.stripe.com'], 'reason' => 'pay with a test card']);
    ThreadSecret::factory()->create(['root_thread_id' => $thread->id, 'user_id' => test()->jane->id, 'label' => 'Sendgrid test key', 'variable' => 'SENDGRID_KEY', 'hosts' => ['api.sendgrid.com']]);
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $thread->id, 'user_id' => test()->priya->id, 'label' => 'Deploy key of the demo server', 'variable' => 'DEMO_KEY']);

    SavedPage::thread('thread/cards/secrets', $thread);
});

/** The GitHub checks of the branch, as the CI card reads them. */
function fakeSavedChecks(array $branchRuns, array $defaultBranchRuns = [], int $behindBy = 0): void
{
    config()->set('yak.channels.github.installation_id', 99999);
    GitHubInstallationToken::factory()->create(['installation_id' => 99999, 'token' => 'ghs_test_token', 'expires_at' => now()->addHour()]);
    cardsRepository()->update(['ci_system' => 'github_actions', 'default_branch' => 'main']);
    Http::fake([
        'api.github.com/repos/acme/app/commits/yak*' => Http::response(['check_runs' => $branchRuns]),
        'api.github.com/repos/acme/app/commits/main/check-runs*' => Http::response(['check_runs' => $defaultBranchRuns]),
        'api.github.com/repos/acme/app/compare/main...*' => Http::response(['behind_by' => $behindBy]),
    ]);
}

function savedCheckRun(string $name, string $status = 'completed', ?string $conclusion = 'success', array $extra = []): array
{
    return [
        'name' => $name,
        'status' => $status,
        'conclusion' => $conclusion,
        'html_url' => 'https://github.com/acme/app/runs/' . str_replace(' ', '-', $name),
        'started_at' => now()->subSeconds(74)->toIso8601String(),
        'completed_at' => $status === 'completed' ? now()->subSeconds(59)->toIso8601String() : null,
        ...$extra,
    ];
}

it('saves a check that fails on the default branch too', function (): void {
    fakeSavedChecks([
        savedCheckRun('CI / Security Audit', 'completed', 'failure', ['output' => ['title' => 'composer audit found 2 advisories']]),
        savedCheckRun('tests / tests'),
        savedCheckRun('linter / linter'),
        savedCheckRun('Deploy staging', 'completed', 'skipped'),
    ], [savedCheckRun('CI / Security Audit', 'completed', 'failure')]);
    [$thread] = savedCardsThread([], 'failed', [
        'branch_name' => 'yak/ci-card',
        'pr_url' => 'https://github.com/acme/app/pull/1234',
        'stop_summary' => TaskStop::ciStillFailing(2, ['Security Audit'], 'detail')->summary,
        'ci_diagnosis' => ['why' => 'acme/http-client 4.9 has two advisories, and the fix is a major version.', 'next' => 'Upgrade it in its own pull request, or merge this one as is.'],
    ]);

    // The checks are read in the background; the saved page is the one a person sees once that read has landed.
    ThreadCiChecks::sync($thread);

    SavedPage::thread('thread/cards/ci-failed', $thread);
});

it('saves a check that fails on a branch behind its base', function (): void {
    fakeSavedChecks([
        savedCheckRun('CI / Security Audit', 'completed', 'failure'),
        savedCheckRun('tests / tests'),
        savedCheckRun('linter / linter'),
        savedCheckRun('Deploy staging', 'completed', 'skipped'),
    ], [savedCheckRun('CI / Security Audit')], 12);
    [$thread] = savedCardsThread([], 'failed', [
        'branch_name' => 'yak/ci-card',
        'pr_url' => 'https://github.com/acme/app/pull/1234',
        'stop_summary' => TaskStop::ciStillFailing(2, ['Security Audit'], 'detail')->summary,
    ]);

    ThreadCiChecks::sync($thread);

    SavedPage::thread('thread/cards/ci-behind', $thread);
});

it('saves checks that run', function (): void {
    fakeSavedChecks([savedCheckRun('browser / browser (1)', 'in_progress', null), savedCheckRun('tests / tests', 'in_progress', null), savedCheckRun('linter / linter')]);
    [$thread] = savedCardsThread([], 'awaitingCi', ['branch_name' => 'yak/ci-card', 'pr_url' => 'https://github.com/acme/app/pull/1234']);

    ThreadCiChecks::sync($thread);

    SavedPage::thread('thread/cards/ci-running', $thread);
});

$notices = [
    'rebuilding' => fn () => rebuildingThread(),
    'rebuild-failed' => fn () => rebuildingThread(true),
    'waiting-for-account' => function () {
        $account = ClaudeAccount::factory()->create(['name' => 'Work', 'max_concurrent_turns' => 2]);
        $thread = savedBlockedThread(ThreadBlockReason::WaitingForAccount, ['claude_account_id' => $account->id]);
        TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);

        return $thread;
    },
    'waiting-for-sandbox' => function () {
        config(['yak.threads.awake_cap' => 2, 'yak.threads.person_awake_cap' => 5, 'yak.threads.eviction_grace_minutes' => 10]);
        $running = Thread::factory()->create(['public_id' => 'thread02', 'title' => 'Speed up the search', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-1']);
        TaskRun::factory()->create(['thread_id' => $running->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subMinutes(8)]);
        Thread::factory()->paused()->create(['public_id' => 'thread03', 'title' => 'Update the billing docs', 'last_activity_at' => now()->subMinutes(3)]);
        Thread::factory()->create(['owner_user_id' => test()->jane->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinutes(5)]);

        return savedBlockedThread(ThreadBlockReason::WaitingForSandbox, ['claude_account_id' => ClaudeAccount::factory()->create(['name' => 'Work', 'max_concurrent_turns' => 2])->id]);
    },
    'server-unreachable' => fn () => threadOnLostServer(),
    'server-unreachable-rebuilding' => function () {
        $thread = threadOnLostServer();
        ActionRuns::start($thread, RebuildElsewhereJob::KIND, test()->jane)->heartbeat(RebuildElsewhereJob::STEP_LEAVE);

        return $thread;
    },
    'server-unreachable-only-copy' => fn () => tap(threadOnLostServer())->update(['visibility' => ThreadVisibility::Private, 'owner_user_id' => test()->jane->id, 'unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE, 'unpushed_commits_at' => now()->subMinutes(35)]),
    'waiting-for-share' => function () {
        config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 1]);
        Thread::factory()->paused()->create(['public_id' => 'thread02', 'title' => 'Update the billing docs', 'owner_user_id' => test()->jane->id, 'last_activity_at' => now()->subMinutes(2)]);

        Thread::factory()->create(['owner_user_id' => test()->priya->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

        return savedBlockedThread(ThreadBlockReason::WaitingForSandbox);
    },
    'waiting-for-repository' => fn () => savedBlockedThread(ThreadBlockReason::WaitingForRepository, ['repo' => 'acme/site']),
    'account-invalid' => function () {
        $account = ClaudeAccount::factory()->create(['owner_user_id' => test()->jane->id]);

        return savedBlockedThread(ThreadBlockReason::AccountInvalid, ['claude_account_id' => $account->id]);
    },
    'usage-limit' => function () {
        $thread = savedBlockedThread(ThreadBlockReason::UsageLimit);
        TaskRun::factory()->create(['yak_task_id' => $thread->tasks()->first()->id, 'thread_id' => $thread->id, 'tracker_state' => json_encode(['rate_limit_resets_at' => now()->addHour()->toIso8601String()])]);

        return $thread;
    },
    'usage-limit-switch' => function () {
        $account = fn (string $name, float $used): ClaudeAccount => tap(
            ClaudeAccount::factory()->create(['name' => $name, 'owner_user_id' => test()->jane->id, 'validated_at' => now()]),
            fn (ClaudeAccount $account) => ClaudeAccountUsageSample::factory()->create(['claude_account_id' => $account->id, 'window' => 'five_hour', 'utilisation' => $used, 'resets_at' => now()->addHours(2)]),
        );
        $personal = $account('Personal', 0.5);
        $personal->update(['usage_limit_resets_at' => now()->addHour()]);
        $account('Side projects', 0.08);
        ClaudeAccount::factory()->system()->create(['name' => 'Yak Acme', 'validated_at' => now(), 'usage_limit_resets_at' => now()->addHours(3)]);

        return savedBlockedThread(ThreadBlockReason::UsageLimit, ['claude_account_id' => $personal->id]);
    },
    'push-failed' => fn () => savedCardsThread(['unpushed_commits_error' => 'WIP push failed (exit 128): could not reach GitHub', 'unpushed_commits_attempts' => 1], 'running')[0],
    'sandbox-deleted' => fn () => savedCardsThread(['sandbox_deleted_unchecked_reason' => 'The sandbox was deleted and could not be checked for unsaved work first, because a data copy that Yak may not keep could not be removed: its mount path is no longer allowed.'], 'running')[0],
    'work-rescued' => fn () => savedCardsThread(['wip_rescue' => ['repo' => 'acme/app', 'branch' => 'yak/fix', 'rescue_branch' => 'yak/fix-yak-wip', 'remote_commit' => 'abc1234', 'at' => now()->toIso8601String()]], 'running')[0],
    'publish-held' => function () {
        $root = Thread::factory()->private(test()->jane)->create(['public_id' => 'thread01', 'repo' => 'acme/app', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers']);

        foreach (['Api', 'Docs'] as $title) {
            ThreadPublishGuard::hold(Thread::factory()->child($root)->create(['repo' => 'acme/app', 'title' => $title, 'opens_pull_request' => true]));
        }

        return $root;
    },
    'guard-stop' => function () {
        [$thread, $task] = savedCardsThread([], 'running');
        TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, 'turn_state' => TurnState::StoppedByGuard, 'started_at' => now()->subHour()]);

        return $thread;
    },
];

foreach ($notices as $name => $makeThread) {
    it("saves the notice {$name}", fn () => SavedPage::thread("thread/cards/{$name}", $makeThread()));
}

afterEach(function (): void {
    if (isset($this->storePath)) {
        File::deleteDirectory($this->storePath);
    }
});

/** Writes a main transcript in which Claude opened a secret-looking file, so that the share dialog warns about it. */
function openedSecretFile(Thread $thread, string $path): void
{
    test()->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    config()->set('yak.threads.session_store_path', test()->storePath);
    config()->set('yak.threads.session_store_key', base64_encode(sodium_crypto_secretbox_keygen()));

    $sessionId = (string) Str::uuid();
    ThreadSession::factory()->create(['thread_id' => $thread->id, 'session_id' => $sessionId]);
    $chunk = json_encode(['message' => ['content' => [['type' => 'tool_use', 'name' => 'Read', 'input' => ['file_path' => $path]]]]]) . "\n";
    app(SessionStore::class)->append($thread, $sessionId, $sessionId . '.jsonl', 0, $chunk, hash('sha256', $chunk), hash('sha256', ''));
}

/** A private thread of Jane's with changes ready for a pull request. */
function privateThreadWithChanges(): Thread
{
    $thread = Thread::factory()->private(test()->jane)->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app']);
    ThreadDiff::factory()->for($thread)->withFiles(1)->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch_name' => 'yak/work']);

    return $thread;
}

it('saves a private thread of its owner, with the people to share it with', function (): void {
    User::factory()->create(['name' => 'Sam Lee']);
    $thread = privateThreadWithChanges();
    openedSecretFile($thread, '/repo/.env');

    SavedPage::thread('thread/cards/private-owner', $thread, [route('threads.share.show', $thread)]);
});

it('saves a private thread that is shared with two people', function (): void {
    $thread = privateThreadWithChanges();
    app(ThreadSharing::class)->apply($thread, test()->jane, ThreadShareMode::People, [test()->priya->id, User::factory()->create(['name' => 'Sam Lee'])->id]);

    SavedPage::thread('thread/cards/shared-with-people', $thread->refresh(), [route('threads.share.show', $thread)]);
});

it('saves a thread with changes and a team to open them for', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app']);
    ThreadDiff::factory()->for($thread)->withFiles(1)->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch_name' => 'yak/work']);

    SavedPage::thread('thread/cards/ready-for-pull-request', $thread);
});

it('saves a thread with an open pull request', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app']);
    ThreadDiff::factory()->for($thread)->withFiles(1)->create();
    YakTask::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/app', 'branch_name' => 'yak/work']);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'pull_request_url' => 'https://github.com/acme/app/pull/12', 'pull_request_number' => 12]);

    SavedPage::thread('thread/cards/with-pull-request', $thread);
});

it('saves a closed thread whose pull request was merged', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app', 'status' => 'closed', 'closed_at' => now(), 'close_reason' => 'pr_merged']);
    ThreadRepository::factory()->for($thread)->withPullRequest(123)->create(['pull_request_state' => 'merged']);

    SavedPage::thread('thread/cards/pull-request-merged', $thread);
});

it('saves a thread with its pull request, deployment and a second person working in it', function (): void {
    $thread = Thread::factory()->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'branch' => 'yak/importer', 'repo' => 'acme/widgets', 'shared_work_started_at' => now(), 'claude_account_id' => ClaudeAccount::factory()->create(['owner_user_id' => test()->priya->id])->id]);
    YakTask::factory()->success()->create(['thread_id' => $thread->id, 'repo' => 'acme/widgets', 'pr_url' => 'https://github.com/acme/widgets/pull/12']);
    BranchDeployment::factory()->create(['repository_id' => cardsRepository('acme/widgets')->id, 'branch_name' => 'yak/importer', 'hostname' => 'importer.preview.example.com', 'status' => DeploymentStatus::Running]);

    SavedPage::thread('thread/cards/environment', $thread);
});

it('saves a thread that Yak owns, for a person with a computer', function (): void {
    Device::factory()->forUser(test()->jane)->create();

    SavedPage::thread('thread/cards/teleport-from-yak', savedCardsThread([], 'running')[0]);
});

it('saves a thread that is on the computer of the viewer, with an event that waits', function (): void {
    $device = Device::factory()->create(['user_id' => test()->jane->id, 'name' => 'Work Mac']);
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['public_id' => 'thread01', 'created_by_user_id' => test()->jane->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app', 'owner_changed_at' => now()]);
    HeldThreadEvent::factory()->create(['thread_id' => $thread->id, 'title' => 'CI failed on the pull request']);

    SavedPage::thread('thread/cards/teleport-on-computer', $thread);
});

it('saves a thread that is on the computer of a teammate', function (): void {
    $device = Device::factory()->create(['user_id' => test()->priya->id, 'name' => 'Work Mac']);
    $thread = Thread::factory()->ownedByDevice($device->id)->create(['public_id' => 'thread01', 'created_by_user_id' => test()->priya->id, 'title' => 'Add rate limit headers', 'repo' => 'acme/app', 'owner_changed_at' => now()]);
    HeldThreadEvent::factory()->create(['thread_id' => $thread->id]);

    SavedPage::thread('thread/cards/teleport-teammate', $thread);
});

it('saves a thread that waits for a computer', function (): void {
    SavedPage::thread('thread/cards/teleport-waiting-for-computer', savedCardsThread(['waiting_for_computer_at' => now()], 'running')[0]);
});

it('saves a teleport that waits for a running turn', function (): void {
    [$thread] = savedCardsThread([], 'running');
    Teleport::factory()->down()->create(['thread_id' => $thread->id, 'user_id' => test()->jane->id]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    SavedPage::thread('thread/cards/teleport-waits-for-turn', $thread);
});

it('saves a thread that went to the computer and came back', function (): void {
    [$thread] = savedCardsThread([], 'running');
    $device = Device::factory()->create(['user_id' => test()->jane->id]);
    Teleport::factory()->up()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id, 'device_id' => $device->id, 'completed_at' => now()->subHour(), 'payload' => ['refresh_ran' => ['composer install']]]);
    Teleport::factory()->down()->inState(TeleportState::Completed)->create(['thread_id' => $thread->id, 'device_id' => $device->id, 'completed_at' => now()]);

    SavedPage::thread('thread/cards/teleport-there-and-back', $thread);
});

it('saves the page of a private thread for a person it is not shared with', function (): void {
    $thread = Thread::factory()->private($this->priya)->create(['public_id' => 'thread01', 'title' => 'Add rate limit headers']);

    SavedPage::matches('thread/cards/unavailable-private', $this->get(route('threads.show', $thread)), [], 403);
});

it('saves the page of a file in a private thread for a person it is not shared with', function (): void {
    $thread = Thread::factory()->private($this->priya)->create(['public_id' => 'thread01', 'title' => 'Add rate limit headers']);
    $task = YakTask::factory()->success()->create(['public_id' => 'task0001', 'thread_id' => $thread->id, 'repo' => $thread->repo]);
    Artifact::factory()->create(['yak_task_id' => $task->id, 'filename' => 'research.html']);

    SavedPage::matches('thread/cards/unavailable-file', $this->get(route('artifacts.viewer', [$task, 'research.html'])), [], 403);
});

it('saves the page of a thread that does not exist', function (): void {
    SavedPage::matches('thread/cards/unavailable-missing', $this->get('/threads/zzzzzzzz'), [], 404);
});
