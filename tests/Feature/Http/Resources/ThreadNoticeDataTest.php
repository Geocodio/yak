<?php

use App\Enums\RestoreStepName;
use App\Enums\ThreadBlockReason;
use App\Enums\ThreadSandboxState;
use App\Enums\ThreadStatus;
use App\Enums\TurnState;
use App\Http\Resources\ThreadNoticeData;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\TaskLog;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadRestoreStep;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\RunawayGuard;
use App\Services\Threads\ThreadPublishGuard;
use App\Services\Threads\UnpushedCommits;
use Carbon\CarbonImmutable;

/**
 * The whole notice, with the values that most notices share.
 *
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function expectedThreadNotice(string $kind, string $title, string $body, array $values = []): array
{
    return array_merge([
        'kind' => $kind, 'title' => $title, 'body' => $body, 'resetsAt' => null, 'isOwnerOfAccount' => false, 'canContinue' => false,
        'accountSettingsUrl' => null, 'startOnOwnAccountUrl' => null, 'restoreSteps' => [], 'waiting' => null,
    ], $values);
}

/** A thread with one turn that waits for the account. */
function threadWaitingForAccount(ClaudeAccount $account, array $attributes = []): Thread
{
    $thread = Thread::factory()->create(['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::WaitingForAccount, ...$attributes]);
    TaskRun::factory()->create(['thread_id' => $thread->id, 'claude_account_id' => $account->id, 'turn_state' => TurnState::WaitingForAccount]);

    return $thread;
}

/** @param  array<string, mixed>  $run */
function threadWithLatestRun(array $run, array $attributes = []): Thread
{
    $thread = Thread::factory()->create($attributes);
    $task = YakTask::factory()->create(['thread_id' => $thread->id]);
    TaskRun::factory()->create(['yak_task_id' => $task->id, 'thread_id' => $thread->id, ...$run]);

    return $thread;
}

it('is null when nothing blocks', function (): void {
    expect(ThreadNoticeData::for(Thread::factory()->create()))->toBeNull()
        ->and(ThreadNoticeData::for(threadWithLatestRun(['turn_state' => TurnState::Completed])))->toBeNull();
});

it('words each block', function (ThreadBlockReason $reason, ?string $title, string $body, bool $offersNewThread, bool $isRepositoryBlock): void {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.eviction_grace_minutes' => 10]);
    $thread = Thread::factory()->create(['blocked_reason' => $reason]);

    $notice = ThreadNoticeData::for($thread);
    $waiting = $notice['waiting'];
    $notice['waiting'] = null;
    // The title of an account problem has a test of its own, with a person's account.
    $title ??= $notice['title'];

    expect($notice)->toEqual(expectedThreadNotice($reason->value, $title, $body, [
        'startOnOwnAccountUrl' => $offersNewThread ? route('threads.new') : null,
        'repositoryUrl' => $isRepositoryBlock ? route('repos.edit', 'acme/widgets') : null,
        ...($isRepositoryBlock ? ['canContinueAfterSetup' => false, 'failedSetupRunUrl' => null] : []),
    ]))->and($waiting)->toBe(in_array($reason, [ThreadBlockReason::WaitingForAccount, ThreadBlockReason::WaitingForSandbox], true) ? [
        'position' => null, 'turnsRunning' => 0, 'turnsLimit' => 0, 'accountName' => 'the account', 'slots' => [],
        'ownSlotsUsed' => null, 'ownSlotsCap' => null, 'stoppableThreadId' => null, 'awakeCap' => 8, 'idleGraceMinutes' => 10, 'reason' => null,
    ] : null);
})->with([
    'invalid account' => [ThreadBlockReason::AccountInvalid, null, 'The account, the account this thread runs on, was rejected by Claude. Only the account owner can replace it, and Yak already told them. This thread continues once they do. To keep going now, start a new thread on your own account.', true, false],
    'expired account' => [ThreadBlockReason::AccountExpired, null, 'The account, the account this thread runs on, has expired. Only the account owner can replace it, and Yak already told them. This thread continues once they do. To keep going now, start a new thread on your own account.', true, false],
    'usage limit' => [ThreadBlockReason::UsageLimit, 'Usage limit reached', 'The account has used its Claude limit for now. Messages you send now start when the limit resets.', true, false],
    'waiting for an account' => [ThreadBlockReason::WaitingForAccount, 'Waiting for the account', 'The account is running its maximum number of turns. Yak starts this one as soon as a slot frees up. Your message is saved and nothing needs doing.', false, false],
    'waiting for a sandbox, with no time estimate' => [ThreadBlockReason::WaitingForSandbox, 'Waiting for a free sandbox', 'All 8 thread sandboxes are in use. Yak stops a paused one after 10 idle minutes and starts this one soon. Your message is saved and nothing needs doing.', false, false],
    'waiting for the repository' => [ThreadBlockReason::WaitingForRepository, 'Waiting for repository setup', 'Yak is still setting up acme/widgets. This thread starts by itself as soon as setup finishes, and your description is saved.', false, true],
    'repository setup failed' => [ThreadBlockReason::RepositorySetupFailed, 'Waiting for repository setup', 'Yak is still setting up acme/widgets. This thread starts by itself as soon as setup finishes, and your description is saved.', false, true],
    'repository became public' => [ThreadBlockReason::RepositoryBecamePublic, 'Stopped: the repository is public now', 'acme/widgets is public on GitHub now. This thread had private access, so Yak stopped it. Start a new thread to go on.', false, false],
    'exposed credential' => [ThreadBlockReason::CredentialExposure, 'A credential was exposed', 'A secret showed up where it should not, so Yak stopped this thread. Replace the secret and ask an admin to check the thread before it continues.', true, false],
    'failed restore without steps' => [ThreadBlockReason::RestoreFailed, 'Rebuilding the sandbox stopped', 'Your message is saved. Yak reads it once the sandbox is back.', false, false],
]);

it('words a token problem for the owner of the account and for a teammate, and links the settings for the owner only', function (ThreadBlockReason $reason, string $ownerTitle, string $verb, string $teammateTitle): void {
    $owner = User::factory()->create(['name' => 'Anna Larsen']);
    $account = ClaudeAccount::factory()->create(['owner_user_id' => $owner->id, 'name' => 'Work']);
    $thread = Thread::factory()->create(['blocked_reason' => $reason, 'claude_account_id' => $account->id]);

    expect(ThreadNoticeData::for($thread, $owner))->toMatchArray([
        'isOwnerOfAccount' => true, 'title' => $ownerTitle,
        'body' => "Work {$verb}, so Yak stopped this thread. Replace the secret and the thread picks up where it left off. Yak never switches to another account on its own.",
        'accountSettingsUrl' => route('settings.claude-accounts'), 'startOnOwnAccountUrl' => route('threads.new'),
    ])->and(ThreadNoticeData::for($thread, User::factory()->create()))->toMatchArray([
        'isOwnerOfAccount' => false, 'title' => $teammateTitle,
        'body' => "Anna's account, the account this thread runs on, {$verb}. Only Anna can replace it, and Yak already told them. This thread continues once they do. To keep going now, start a new thread on your own account.",
        'accountSettingsUrl' => null, 'startOnOwnAccountUrl' => route('threads.new'),
    ]);
})->with([
    'invalid' => [ThreadBlockReason::AccountInvalid, 'Your token stopped working', 'was rejected by Claude', "Anna's token stopped working"],
    'expired' => [ThreadBlockReason::AccountExpired, 'Your token has expired', 'has expired', "Anna's token has expired"],
]);

it('takes the usage limit reset time from the account first and else from the last turn', function (?string $accountResetsAt, array $tracker, ?string $expected): void {
    $account = ClaudeAccount::factory()->system()->create(['usage_limit_resets_at' => $accountResetsAt === null ? null : CarbonImmutable::parse($accountResetsAt)]);
    $thread = threadWithLatestRun(['tracker_state' => json_encode($tracker)], ['claude_account_id' => $account->id, 'blocked_reason' => ThreadBlockReason::UsageLimit]);

    expect(ThreadNoticeData::for($thread)['resetsAt'])->toBe($expected);
})->with([
    'account' => ['2026-11-11T18:00:00+00:00', ['failure' => ['resetsAt' => '2026-11-11T16:30:00+00:00']], '2026-11-11T18:00:00+00:00'],
    'failure of the turn' => [null, ['failure' => ['resetsAt' => '2026-11-11T16:30:00+00:00']], '2026-11-11T16:30:00+00:00'],
    'rate limit of the turn' => [null, ['rate_limit_resets_at' => '2026-11-11T17:00:00+00:00'], '2026-11-11T17:00:00+00:00'],
    'unknown' => [null, [], null],
]);

it('offers Continue after a guard stop and names the limit that the log of this turn gives', function (?string $reason, int $minutesAgo, int $wallClock, string $kind, string $title): void {
    config(['yak.max_turns' => 150, 'yak.threads.turn_wall_clock_minutes' => $wallClock]);
    $thread = threadWithLatestRun(['turn_state' => TurnState::StoppedByGuard, 'assistant_turns' => 137]);
    if ($reason !== null) {
        TaskLog::factory()->create(['yak_task_id' => $thread->tasks()->value('id'), 'message' => 'turn_stopped_by_guard', 'metadata' => ['reason' => $reason], 'created_at' => now()->subMinutes($minutesAgo)]);
    }

    expect(ThreadNoticeData::for($thread))->toBe(expectedThreadNotice($kind, $title, 'Yak keeps everything it has done so far. Keep going picks up exactly where it stopped, in this thread.', ['canContinue' => true]));
})->with([
    'steps' => [RunawayGuard::ASSISTANT_TURNS, 0, 240, 'guard_turns', 'Paused at 137 steps'],
    'hours' => [RunawayGuard::WALL_CLOCK, 0, 240, 'guard_time', 'Paused after 4 hours'],
    'one hour' => [RunawayGuard::WALL_CLOCK, 0, 60, 'guard_time', 'Paused after 1 hour'],
    'minutes' => [RunawayGuard::WALL_CLOCK, 0, 90, 'guard_time', 'Paused after 90 minutes'],
    'no log row' => [null, 0, 240, 'guard_turns', 'Paused at 137 steps'],
    'log row of an earlier turn' => [RunawayGuard::WALL_CLOCK, 1440, 240, 'guard_turns', 'Paused at 137 steps'],
]);

it('shows the restore progress while the sandbox starts', function (): void {
    $thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Starting]);
    $steps = [
        [RestoreStepName::CreateSandbox, ['status' => 'succeeded', 'started_at' => now()->subSeconds(12), 'finished_at' => now()]],
        [RestoreStepName::CheckoutBranch, ['status' => 'skipped']],
        [RestoreStepName::RunSetupScript, ['status' => 'running', 'started_at' => now()]],
        [RestoreStepName::RunRefreshTriggers, []],
        [RestoreStepName::SetUpExtraRepositories, ['status' => 'skipped']],
        [RestoreStepName::RestoreSessionFiles, []],
        [RestoreStepName::PrepareEnvironment, []],
    ];
    foreach ($steps as $index => [$name, $attributes]) {
        ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'position' => $index + 1, 'step' => $name, ...$attributes]);
    }
    $step = fn (string $key, string $label, string $detail, string $status, ?float $seconds = null): array => [
        'key' => $key, 'label' => $label, 'detail' => $detail, 'status' => $status, 'error' => null, 'durationSeconds' => $seconds, 'outputTail' => [], 'exitCode' => null,
    ];

    expect(ThreadNoticeData::for($thread))->toBe(expectedThreadNotice('restoring', 'Rebuilding the sandbox', 'The old sandbox was removed to free disk. Your branch, changes and conversation are safe, and your message is saved.', ['restoreSteps' => [
        $step('create_sandbox', 'Clone the repo template', 'Starts a fresh sandbox from the repository template.', 'done', 12.0),
        $step('checkout_branch', 'Check out the thread branch', 'Puts your branch and saved changes back.', 'done'),
        $step('run_setup_script', 'Run .yak/setup.sh', 'Installs what the repository needs to run.', 'running'),
        $step('run_refresh_triggers', 'Run the refresh triggers', 'Refreshes dependencies when their lock files changed.', 'pending'),
        $step('restore_session_files', 'Restore the conversation', 'Gives Yak its saved session and shared files back.', 'pending'),
        $step('prepare_environment', 'Start Yak', 'Starts the runner so your message can be read.', 'pending'),
    ]]));
});

it('titles a failed restore with the step number and shows the error, the exit code and the last five lines', function (): void {
    $thread = Thread::factory()->create(['blocked_reason' => ThreadBlockReason::RestoreFailed]);
    ThreadRestoreStep::factory()->create(['thread_id' => $thread->id, 'position' => 1, 'step' => RestoreStepName::CreateSandbox, 'status' => 'succeeded']);
    ThreadRestoreStep::factory()->failed('setup.sh failed with exit code 127')->create([
        'thread_id' => $thread->id, 'position' => 2, 'step' => RestoreStepName::RunSetupScript, 'output' => "one\ntwo\n\nthree\nfour\nfive\nsix\nseven\n",
    ]);

    $notice = ThreadNoticeData::for($thread);

    expect($notice['title'])->toBe('Rebuilding the sandbox stopped at step 2')
        ->and($notice['restoreSteps'][1])->toMatchArray(['status' => 'failed', 'error' => 'setup.sh failed with exit code 127', 'outputTail' => ['three', 'four', 'five', 'six', 'seven'], 'exitCode' => 127]);
});

it('scrubs build credentials of every repository and token patterns from restore steps, before the output is split', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'build_credentials' => ['NPM_TOKEN' => 'npm_abcdef123456', 'KEY' => "multi\nline-secret"]]);
    Repository::factory()->create(['slug' => 'acme/other', 'build_credentials' => ['TOKEN' => 'extra-secret-value']]);
    $thread = Thread::factory()->create(['repo' => 'acme/app', 'sandbox_state' => ThreadSandboxState::Starting]);
    ThreadRepository::factory()->create(['thread_id' => $thread->id, 'repo' => 'acme/other']);
    ThreadRestoreStep::factory()->failed('failed with npm_abcdef123456, exit code 1')->create([
        'thread_id' => $thread->id, 'step' => RestoreStepName::RunSetupScript,
        'output' => "multi\nline-secret\nnpm_abcdef123456\nsk-ant-abcdefgh12345\nextra-secret-value\nplain line",
    ]);

    expect(ThreadNoticeData::for($thread)['restoreSteps'][0])->toMatchArray([
        'error' => 'failed with [redacted], exit code 1', 'exitCode' => 1,
        'outputTail' => ['[redacted]', '[redacted]', '[redacted]', '[redacted]', 'plain line'],
    ]);
});

it('counts only healthy waiters ahead in the queue for an account', function (): void {
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Team']);
    $body = fn (int $position): string => "Team is running its maximum number of turns. You are number {$position} in line. Yak starts this one as soon as a slot frees up. Your message is saved and nothing needs doing.";
    $closed = threadWaitingForAccount($account, ['status' => ThreadStatus::Closed]);
    $first = threadWaitingForAccount($account);

    expect(ThreadNoticeData::for($first)['body'])->toBe($body(1));

    $second = threadWaitingForAccount($account);
    $third = threadWaitingForAccount($account);

    expect(ThreadNoticeData::for($third)['body'])->toBe($body(3));

    TaskRun::query()->where('thread_id', $first->id)->update(['turn_state' => TurnState::Pending]);
    $second->forceFill(['blocked_reason' => ThreadBlockReason::UsageLimit])->save();

    expect(ThreadNoticeData::for($third->fresh())['body'])->toBe($body(1))
        // A waiter that is not healthy itself gets no place in line.
        ->and(ThreadNoticeData::for($closed)['body'])->toStartWith('Team is running its maximum number of turns.')->not->toContain('in line');
});

it('shows the queue and the running turns of an account, and names a private thread to nobody else', function (): void {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.eviction_grace_minutes' => 10]);
    $account = ClaudeAccount::factory()->system()->create(['name' => 'Work', 'max_concurrent_turns' => 2]);
    $viewer = User::factory()->create();
    $team = Thread::factory()->paused()->create(['title' => 'Speed up the search']);
    $private = Thread::factory()->private()->create();
    foreach ([$team, $private] as $running) {
        TaskRun::factory()->create(['thread_id' => $running->id, 'claude_account_id' => $account->id, 'account_slot_held_at' => now(), 'started_at' => now()->subSeconds(60)]);
    }
    threadWaitingForAccount($account);
    $thread = threadWaitingForAccount($account);
    $this->actingAs($viewer);
    $slot = fn (?string $threadId, ?string $title): array => [
        'state' => 'running', 'idleMinutes' => null, 'isMine' => false, 'isThis' => false, 'isOfOwner' => false, 'threadId' => $threadId, 'title' => $title, 'runningSeconds' => 60,
    ];

    expect(ThreadNoticeData::for($thread, $viewer)['waiting'])->toBe([
        'position' => 2, 'turnsRunning' => 2, 'turnsLimit' => 2, 'accountName' => 'Work',
        'slots' => [$slot($team->public_id, 'Speed up the search'), $slot(null, null)],
        'ownSlotsUsed' => null, 'ownSlotsCap' => null, 'stoppableThreadId' => null, 'awakeCap' => 8, 'idleGraceMinutes' => 10, 'reason' => null,
    ]);
});

it('lists the awake sandboxes and the place in line, and names a private thread only to its owner', function (): void {
    config(['yak.threads.awake_cap' => 3, 'yak.threads.person_awake_cap' => 5, 'yak.threads.eviction_grace_minutes' => 10]);
    [$owner, $viewer] = User::factory()->count(2)->create();
    $team = Thread::factory()->create(['owner_user_id' => $owner->id, 'title' => 'Speed up the search', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-1']);
    $private = Thread::factory()->private($owner)->create(['title' => 'Secret plan', 'sandbox_state' => ThreadSandboxState::Running, 'sandbox_container' => 'c-2']);
    $paused = Thread::factory()->paused()->create(['owner_user_id' => $viewer->id, 'title' => 'Fix the footer', 'last_activity_at' => now()->subMinutes(40)]);
    TaskRun::factory()->create(['thread_id' => $private->id, 'turn_state' => TurnState::Running, 'started_at' => now()->subSeconds(90)]);
    Thread::factory()->create(['blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()->subMinute()]);
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);
    $this->actingAs($viewer);

    $waiting = ThreadNoticeData::for($thread, $viewer)['waiting'];

    expect($waiting)->toMatchArray(['position' => 2, 'awakeCap' => 3, 'idleGraceMinutes' => 10, 'reason' => 'global_cap', 'ownSlotsUsed' => null, 'ownSlotsCap' => null, 'stoppableThreadId' => null])
        ->and($waiting['slots'])->toBe([
            ['state' => 'running', 'idleMinutes' => null, 'isMine' => false, 'isThis' => false, 'isOfOwner' => true, 'threadId' => $team->public_id, 'title' => 'Speed up the search', 'runningSeconds' => null],
            ['state' => 'running', 'idleMinutes' => null, 'isMine' => false, 'isThis' => false, 'isOfOwner' => true, 'threadId' => null, 'title' => null, 'runningSeconds' => 90],
            ['state' => 'paused', 'idleMinutes' => 40, 'isMine' => true, 'isThis' => false, 'isOfOwner' => false, 'threadId' => $paused->public_id, 'title' => 'Fix the footer', 'runningSeconds' => null],
        ])
        ->and(ThreadNoticeData::for($thread, $owner)['waiting']['slots'][1]['title'])->toBe('Secret plan');
});

it('offers only the owner a paused sandbox to stop when their own share is full', function (): void {
    config(['yak.threads.awake_cap' => 8, 'yak.threads.person_awake_cap' => 1]);
    $owner = User::factory()->create();
    $paused = Thread::factory()->paused()->create(['owner_user_id' => $owner->id, 'last_activity_at' => now()->subHour()]);
    $thread = Thread::factory()->create(['owner_user_id' => $owner->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    // Alone in line, a person may use every free place.
    expect(ThreadNoticeData::for($thread, $owner)['waiting'])->toMatchArray(['ownSlotsUsed' => null, 'ownSlotsCap' => null, 'stoppableThreadId' => null, 'reason' => null]);

    Thread::factory()->create(['owner_user_id' => User::factory()->create()->id, 'blocked_reason' => ThreadBlockReason::WaitingForSandbox, 'blocked_at' => now()]);

    expect(ThreadNoticeData::for($thread, $owner)['waiting'])->toMatchArray(['ownSlotsUsed' => 1, 'ownSlotsCap' => 1, 'stoppableThreadId' => $paused->public_id, 'reason' => 'person_share'])
        ->and(ThreadNoticeData::for($thread, User::factory()->create())['waiting'])->toMatchArray(['ownSlotsUsed' => 1, 'ownSlotsCap' => 1, 'stoppableThreadId' => null]);
});

it('says that commits are not on GitHub until they are pushed', function (): void {
    $thread = Thread::factory()->create(['unpushed_commits_error' => 'WIP push failed (exit 128): Instance is frozen', 'unpushed_commits_attempts' => 1, 'sandbox_state' => ThreadSandboxState::Paused]);

    expect(ThreadNoticeData::for($thread))->toBe(expectedThreadNotice('push_failed', 'Commits not pushed to GitHub', 'Yak could not push the latest commits to GitHub. It will try again. WIP push failed (exit 128): Instance is frozen'));

    $thread->update(['unpushed_commits_error' => ThreadPublishGuard::HELD_MESSAGE]);

    expect(ThreadNoticeData::for($thread->fresh()))->toBeNull();

    $thread->update(['unpushed_commits_error' => null]);

    expect(ThreadNoticeData::for($thread->fresh()))->toBeNull();
});

it('promises a retry only below the attempt cap and with an awake sandbox', function (int $attempts, ThreadSandboxState $state, string $retry): void {
    $thread = Thread::factory()->create(['unpushed_commits_error' => 'WIP push failed', 'unpushed_commits_attempts' => $attempts, 'sandbox_state' => $state]);

    expect(ThreadNoticeData::for($thread)['body'])->toBe("Yak could not push the latest commits to GitHub. {$retry} WIP push failed");
})->with([
    'running, one attempt left' => [UnpushedCommits::SWEEP_ATTEMPTS - 1, ThreadSandboxState::Running, 'It will try again.'],
    'attempt cap' => [UnpushedCommits::SWEEP_ATTEMPTS, ThreadSandboxState::Running, 'Yak tries again at the end of the next turn.'],
    'stopped sandbox' => [1, ThreadSandboxState::Stopped, 'Yak tries again at the end of the next turn.'],
]);

it('hides a network error while a turn works or its push runs, and keeps an error that a person has to act on', function (string $error, ?string $expected): void {
    $thread = Thread::factory()->create(['unpushed_commits_error' => $error, 'unpushed_commits_attempts' => UnpushedCommits::SWEEP_ATTEMPTS, 'sandbox_state' => ThreadSandboxState::Running]);
    $run = TaskRun::factory()->create(['thread_id' => $thread->id, 'turn_state' => TurnState::Running]);

    expect(ThreadNoticeData::for($thread)['body'] ?? null)->toBe($expected);

    // The turn is over, and its own push has not finished yet.
    $run->update(['turn_state' => TurnState::Completed, 'saving_since' => now()]);

    expect(ThreadNoticeData::for($thread)['body'] ?? null)->toBe($expected);

    $run->update(['saving_since' => null]);

    expect(ThreadNoticeData::for($thread)['body'])->toBe("Yak could not push the latest commits to GitHub. Yak tries again at the end of the next turn. {$error}");
})->with([
    'network' => ['Could not reach GitHub (exit 128): fatal: Could not resolve host: github.com', null],
    'refused' => ['WIP push failed (exit 1): rejected', 'Yak could not push the latest commits to GitHub. Yak tries again at the end of this turn. WIP push failed (exit 1): rejected'],
]);

it('says which GitHub App permission a rejected workflow change needs', function (): void {
    $error = 'WIP push failed (exit 1): refusing to allow a GitHub App to create or update workflow `.github/workflows/ci.yml` without `workflows` permission';
    $thread = Thread::factory()->create(['unpushed_commits_error' => $error, 'unpushed_commits_attempts' => 1, 'sandbox_state' => ThreadSandboxState::Running]);

    expect(ThreadNoticeData::for($thread)['body'])->toBe("Yak could not push the latest commits to GitHub. It will try again. The commits change a GitHub Actions workflow, which needs the Workflows permission (Read and write) on the Yak GitHub App. Grant it in the app settings and accept it on the installation. {$error}");
});

it('shows a sandbox that was deleted without a check with its reason', function (): void {
    $thread = Thread::factory()->create(['sandbox_deleted_unchecked_reason' => 'The sandbox could not be checked for unsaved work.', 'sandbox_state' => ThreadSandboxState::Destroyed]);

    expect(ThreadNoticeData::for($thread))->toBe(expectedThreadNotice('sandbox_deleted', 'Sandbox deleted without a check', 'The sandbox could not be checked for unsaved work.'));
});

it('says where conflicting work was saved, links the compare page and drops the notice once dismissed', function (): void {
    Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $user = User::factory()->create();
    $thread = Thread::factory()->create(['created_by_user_id' => $user->id, 'repo' => 'acme/app', 'wip_rescue' => ['repo' => 'acme/app', 'branch' => 'yak/fix', 'rescue_branch' => 'yak/fix-yak-wip', 'remote_commit' => 'abc1234', 'at' => now()->toIso8601String()]]);

    expect(ThreadNoticeData::for($thread))->toBe(expectedThreadNotice('work_rescued', 'Saved on a separate branch', "Yak's last commits conflicted with new commits on yak/fix. They are saved on yak/fix-yak-wip.", [
        'rescueCompareUrl' => 'https://github.com/acme/app/compare/yak%2Ffix...yak%2Ffix-yak-wip',
    ]));

    $this->actingAs($user)->post(route('threads.wip-rescue.dismiss', $thread))->assertRedirect();

    expect(ThreadNoticeData::for($thread->fresh()))->toBeNull();
});
