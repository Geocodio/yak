<?php

use App\Actions\RecordPullRequestOutcome;
use App\Channels\GitHub\AppService;
use App\Channels\Slack\NotificationDriver as SlackNotificationDriver;
use App\Enums\NotificationType;
use App\Enums\TaskStatus;
use App\Events\TaskStatusChanged;
use App\Jobs\SendNotificationJob;
use App\Models\CiFailureClaim;
use App\Models\CiJobFailure;
use App\Models\GitHubInstallationToken;
use App\Models\Repository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CiFailure\CiFailureNotificationGate;
use App\Services\DirectMessageRecipients;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
});

/**
 * @param  array<string, mixed>  $task
 * @param  array<string, mixed>  $claim
 * @return array{0: YakTask, 1: CiFailureClaim}
 */
function tasksG3ClaimedTask(array $task = [], array $claim = []): array
{
    $yakTask = YakTask::factory()->create($task + [
        'repo' => 'acme/widgets',
        'source' => 'ci-failure',
        'status' => TaskStatus::Running,
        'context' => json_encode(['failures' => [['job_url' => 'https://github.com/acme/widgets/actions/runs/1/job/10']]]),
    ]);

    return [$yakTask, CiFailureClaim::factory()->create($claim + ['yak_task_id' => $yakTask->id])];
}

function tasksG3Finish(YakTask $task, TaskStatus $status, ?string $outcome): void
{
    $task->updateQuietly(['status' => $status, 'result_summary' => $outcome === null ? null : "Done.\n\nCI-FAILURE-OUTCOME: {$outcome}", 'completed_at' => now()]);
    event(new TaskStatusChanged($task->fresh(), TaskStatus::Running, $status));
}

function tasksG3Blocked(CiFailureClaim $claim): ?int
{
    $until = $claim->fresh()->blocked_until;

    return $until === null ? null : (int) round(now()->diffInHours($until, true));
}

it('backs off longer on each repeated cannot_fix and notifies only about the first', function (): void {
    [$task, $claim] = tasksG3ClaimedTask();

    foreach ([24, 48, 168, 168] as $index => $hours) {
        $this->travel(1)->minutes();
        tasksG3Finish($task, TaskStatus::Success, 'cannot_fix');

        expect($claim->fresh())->attempt_count->toBe($index + 1)->last_outcome->toBe('cannot_fix')
            ->and(tasksG3Blocked($claim))->toBe($hours)
            ->and(CiFailureNotificationGate::shouldNotify($task))->toBe($index === 0);
    }

    // The same transition again changes nothing.
    event(new TaskStatusChanged($task->fresh(), TaskStatus::Running, TaskStatus::Success));
    expect($claim->fresh()->attempt_count)->toBe(4);

    // Another outcome is news again.
    $this->travel(1)->minutes();
    tasksG3Finish($task, TaskStatus::Failed, 'fixed');
    expect(CiFailureNotificationGate::shouldNotify($task))->toBeTrue()
        ->and($claim->fresh())->attempt_count->toBe(5)->last_outcome->toBe('fixed');
});

it('backs off without notifying after a failure with no outcome line, a cancel or an expiry', function (TaskStatus $status, string $outcome): void {
    [$task, $claim] = tasksG3ClaimedTask();

    tasksG3Finish($task, $status, null);

    expect($claim->fresh())->last_outcome->toBe($outcome)->attempt_count->toBe(1)
        ->and(tasksG3Blocked($claim))->toBe(24)
        ->and(CiFailureNotificationGate::shouldNotify($task))->toBeFalse();
})->with([
    'failed' => [TaskStatus::Failed, 'infrastructure'],
    'cancelled' => [TaskStatus::Cancelled, 'cancelled'],
    'expired' => [TaskStatus::Expired, 'cancelled'],
]);

it('leaves the claims of a task that did not end or is no ci-failure task alone', function (array $task, TaskStatus $status): void {
    [$yakTask, $claim] = tasksG3ClaimedTask($task);

    tasksG3Finish($yakTask, $status, 'cannot_fix');

    expect($claim->fresh())->last_outcome->toBeNull()->attempt_count->toBe(0);
})->with([
    'still running' => [[], TaskStatus::AwaitingCi],
    'another source' => [['source' => 'manual'], TaskStatus::Success],
]);

it('counts a fix that never opened a pull request as cannot_fix', function (string $outcome): void {
    [$task, $claim] = tasksG3ClaimedTask();

    tasksG3Finish($task, TaskStatus::Success, $outcome);

    expect($claim->fresh())->last_outcome->toBe('cannot_fix')->attempt_count->toBe(1);
})->with(['fixed', 'unverified_fix']);

it('keeps a fix with a pull request without backoff, and tells people about it', function (): void {
    [$task, $claim] = tasksG3ClaimedTask(['pr_url' => 'https://github.com/acme/widgets/pull/5']);
    CiFailureNotificationGate::remember($task, false);

    tasksG3Finish($task, TaskStatus::Success, 'fixed');

    expect($claim->fresh())->last_outcome->toBe('fixed')->attempt_count->toBe(0)->blocked_until->toBeNull()
        ->and(CiFailureNotificationGate::shouldNotify($task))->toBeTrue();
});

it('records the default head as the fix when the job is already fixed, lifting an earlier backoff', function (): void {
    $this->mock(AppService::class)->shouldReceive('getBranchHeadSha')->once()->andReturn('default-head');
    [$task, $claim] = tasksG3ClaimedTask();

    tasksG3Finish($task, TaskStatus::Failed, null);
    $this->travel(1)->minutes();
    tasksG3Finish($task, TaskStatus::Success, 'already_fixed');

    expect($claim->fresh())->fix_merge_sha->toBe('default-head')->last_outcome->toBe('already_fixed')->blocked_until->toBeNull()->attempt_count->toBe(1)
        ->and(CiFailureClaim::liveFor('acme/widgets')->sole()->isLiveOnlyByFixMergeSha())->toBeTrue();
});

it('still records already_fixed when the default head cannot be read', function (Closure $answer): void {
    $answer($this->mock(AppService::class)->shouldReceive('getBranchHeadSha'));
    [$task, $claim] = tasksG3ClaimedTask();

    tasksG3Finish($task, TaskStatus::Success, 'already_fixed');

    expect($claim->fresh())->last_outcome->toBe('already_fixed')->fix_merge_sha->toBeNull();
})->with([
    'lookup throws' => [fn ($expectation) => $expectation->andThrow(new RuntimeException('timeout'))],
    'no head' => [fn ($expectation) => $expectation->andReturn(null)],
]);

it('resolves the evidence of a task that found the failure is not shared', function (): void {
    [$task] = tasksG3ClaimedTask();
    $url = 'https://github.com/acme/widgets/actions/runs/1/job/10';
    $evidence = CiJobFailure::factory()->create(['job_url' => $url]);
    $others = [
        CiJobFailure::factory()->create(['job_url' => 'https://github.com/acme/widgets/actions/runs/2/job/20']),
        CiJobFailure::factory()->create(['job_url' => $url, 'repo' => 'other']),
        CiJobFailure::factory()->create(['job_url' => $url, 'resolved_at' => now(), 'resolution' => 'green']),
    ];

    tasksG3Finish($task, TaskStatus::Success, 'not_shared');

    expect($evidence->fresh())->resolution->toBe('not_shared')->resolved_at->not->toBeNull()
        ->and(array_map(fn (CiJobFailure $row) => $row->fresh()->resolution, $others))->toBe([null, null, 'green']);
});

it('records the pull request that covers the failure', function (): void {
    [$task, $claim] = tasksG3ClaimedTask();

    tasksG3Finish($task, TaskStatus::Success, 'covered_by_pr #77');

    expect($claim->fresh()->skipped_pr_url)->toBe('https://github.com/acme/widgets/pull/77');
});

it('records the merge commit of a merged fix without backoff', function (): void {
    [$task, $claim] = tasksG3ClaimedTask(['pr_url' => 'https://github.com/acme/widgets/pull/5']);

    app(RecordPullRequestOutcome::class)->record($task->pr_url, merged: true, mergeCommitSha: 'merge-sha');

    expect($claim->fresh())->fix_merge_sha->toBe('merge-sha')->attempt_count->toBe(0)->blocked_until->toBeNull();
});

it('counts a pull request closed unmerged as one failed attempt', function (): void {
    [$task, $claim] = tasksG3ClaimedTask(['pr_url' => 'https://github.com/acme/widgets/pull/5'], ['last_outcome' => 'fixed']);

    app(RecordPullRequestOutcome::class)->record($task->pr_url, merged: false);
    app(RecordPullRequestOutcome::class)->record($task->pr_url, merged: false);

    expect($claim->fresh())->last_outcome->toBe('pr_closed')->attempt_count->toBe(1)
        ->and(tasksG3Blocked($claim))->toBe(24);
});

it('records the merge commit when the reconciler finds a merged fix', function (): void {
    config()->set('yak.channels.github.installation_id', 99);
    GitHubInstallationToken::create(['installation_id' => 99, 'token' => 'ghs', 'expires_at' => now()->addHour()]);
    [, $claim] = tasksG3ClaimedTask(['pr_url' => 'https://github.com/acme/widgets/pull/1', 'pr_number' => 1, 'status' => TaskStatus::Success]);
    Http::fake([
        'api.github.com/repos/acme/widgets/pulls/1' => Http::response(['state' => 'closed', 'merged' => true, 'merged_at' => '2026-09-15T10:00:00Z', 'closed_at' => '2026-09-15T10:00:00Z', 'merge_commit_sha' => 'reconciled-sha']),
        'api.github.com/repos/*' => Http::response([]),
    ]);

    $this->artisan('yak:reconcile-pr-state')->assertSuccessful();

    expect($claim->fresh()->fix_merge_sha)->toBe('reconciled-sha');
});

it('sends the notification of a ci-failure task only when the gate allows it', function (NotificationType $type, TaskStatus $status, ?string $pullRequest, bool $allowed, bool $isSent): void {
    [$task] = tasksG3ClaimedTask(['status' => $status, 'result_summary' => 'CI-FAILURE-OUTCOME: ' . ($pullRequest === null ? 'cannot_fix' : 'fixed'), 'pr_url' => $pullRequest]);
    CiFailureNotificationGate::remember($task, $allowed);
    $this->mock(DirectMessageRecipients::class)->shouldReceive('for')->times($isSent ? 1 : 0)->andReturn([]);

    app()->call([new SendNotificationJob($task, $type, 'msg'), 'handle']);
})->with([
    'error held back' => [NotificationType::Error, TaskStatus::Failed, null, false, false],
    'error allowed' => [NotificationType::Error, TaskStatus::Failed, null, true, true],
    'result held back' => [NotificationType::Result, TaskStatus::Success, null, false, false],
    'result with a fix is never held back' => [NotificationType::Result, TaskStatus::Success, 'https://github.com/acme/widgets/pull/5', false, true],
]);

it('direct messages the responsible user about the first cannot_fix only, also after a failed run', function (TaskStatus $status, NotificationType $type): void {
    $responsible = User::factory()->create(['slack_user_id' => 'U123', 'direct_messages_enabled' => true]);
    [$task] = tasksG3ClaimedTask(['responsible_user_id' => $responsible->id]);
    $this->mock(SlackNotificationDriver::class)->shouldReceive('sendDirect')->once();

    foreach (range(1, 2) as $ignored) {
        $this->travel(1)->minutes();
        tasksG3Finish($task, $status, 'cannot_fix');
        app()->call([new SendNotificationJob($task->fresh(), $type, 'No fix', personalize: false), 'handle']);
    }

    expect(app(DirectMessageRecipients::class)->for($task->fresh(), NotificationType::Cancelled))->toBe([]);
})->with([
    'run succeeded' => [TaskStatus::Success, NotificationType::Result],
    'run failed' => [TaskStatus::Failed, NotificationType::Error],
]);

it('carries backoff and notify-once state to the claim of the next task, and starts over after a merged fix', function (): void {
    [$task] = tasksG3ClaimedTask(claim: ['job_name' => 'Lint']);
    $prior = fn (): array => CiFailureClaim::priorStateFor('acme/widgets', '.github/workflows/ci.yml', ['job_name' => 'Lint', 'test_class' => null]);

    expect($prior())->toBe([]);

    tasksG3Finish($task, TaskStatus::Success, 'cannot_fix');
    expect($prior())->toBe(['attempt_count' => 1, 'last_outcome' => 'cannot_fix']);

    $task->update(['pr_merged_at' => now()]);
    expect($prior())->toBe(['attempt_count' => 1, 'last_outcome' => 'cannot_fix']);

    CiFailureClaim::query()->update(['last_outcome' => 'fixed']);
    expect($prior())->toBe([]);
});
