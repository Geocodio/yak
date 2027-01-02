<?php

use App\Channels\GitHub\PollPullRequestReactionsJob;
use App\Jobs\AnswerThreadWaitsJob;
use App\Jobs\CheckUsageLimitJob;
use App\Jobs\Deployments\BackfillOpenPrDeploymentsJob;
use App\Jobs\Deployments\GarbageCollectTemplateSnapshotsJob;
use App\Jobs\Deployments\HibernateIdleDeploymentsJob;
use App\Jobs\Deployments\SweepExpiredDeploymentsJob;
use App\Jobs\Deployments\WatchdogStuckDeploymentsJob;
use App\Jobs\Projects\CatchUpLinearProjectsJob;
use App\Jobs\RenewRunningSandboxTokensJob;
use App\Jobs\Repositories\SyncRepositoryPeopleJob;
use App\Jobs\SweepSentryBacklogJob;
use App\Jobs\SweepShellGitHubTokensJob;
use App\Jobs\SyncSentryAlertsJob;
use App\Jobs\Threads\CloseOldThreadsWithoutChangesJob;
use App\Jobs\Threads\RefreshHoldAnswerersJob;
use App\Models\ActionRun;
use App\Models\CiJobFailure;
use App\Models\ClaudeAccountUsageSample;
use App\Models\DeviceAuthorization;
use App\Models\DevicePairingCode;
use App\Models\MacRun;
use App\Models\TaskAttachment;
use App\Models\ThreadPlacement;
use App\Services\ClaudeAccounts\FallbackAccounts;
use App\Services\Devices\DeviceFlow;
use App\Services\Devices\PairingCodes;
use App\Services\Reviews\App\ReviewBuilds;
use App\Services\Reviews\App\ReviewCopies;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Each overlap lock expires a few runs after its start, so a run killed mid-way (a deploy, an out-of-memory exit)
// holds the command back for minutes instead of the 24-hour default.
Schedule::command('yak:cleanup')->hourly();
Schedule::command('yak:video:prune')->daily();
Schedule::command('yak:video:sweep-lost-renders')->everyTenMinutes()->withoutOverlapping(30);
Schedule::command('yak:refresh-claude-models')->daily();
Schedule::call(fn () => app(FallbackAccounts::class)->apply())->everyFifteenMinutes()->name('claude-accounts:apply-fallback')->withoutOverlapping(10);
// Claude can reset a limit before the time it reported.
Schedule::call(fn () => CheckUsageLimitJob::dispatchForLimitedAccounts())->everyFifteenMinutes()->name('claude-accounts:check-usage-limits')->withoutOverlapping(10);
Schedule::command('yak:update-plugins')->hourly()->withoutOverlapping(120);
Schedule::command('yak:cleanup-sandboxes')->hourly();
Schedule::job(new CatchUpLinearProjectsJob)->everyTenMinutes()->name('linear:catch-up-projects');
Schedule::command('yak:sandbox-servers')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:rebuild-stale-templates')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('threads:record-dust')->hourly()->withoutOverlapping(30);
Schedule::command('threads:close-quiet-replies')->everyFifteenMinutes()->withoutOverlapping(15);
Schedule::job(new CloseOldThreadsWithoutChangesJob)->everyTenMinutes()->name('threads:close-old-without-changes');
Schedule::command('yak:record-capacity')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('yak:reap-orphaned-tasks')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('yak:reap-lost-pending')->everyFiveMinutes()->withoutOverlapping(30);
// Waits for other threads are answered by a job that queues its own next pass 5 seconds later while waits are open.
// This entry only restarts that chain when it stopped; the job is unique, so it never starts a second chain.
Schedule::job(new AnswerThreadWaitsJob)->everyMinute();
// Keeps the write access of the people of a thread with a held step fresh, so they can answer it.
Schedule::call(fn () => RefreshHoldAnswerersJob::dispatchForOpenHolds())->everyFiveMinutes()->name('threads:refresh-hold-answerers')->withoutOverlapping(10);
Schedule::command('yak:review-loops:sweep')->everyMinute()->withoutOverlapping(5);
Schedule::command('yak:timeout-ci')->everyFifteenMinutes();
// Inside the 45-minute life of a sandbox's credentials marker, so a shell on an idle sandbox never waits on GitHub.
Schedule::call(fn () => RenewRunningSandboxTokensJob::dispatchForRunningSandboxes())->everyThirtyMinutes()->name('sandboxes:renew-github-tokens')->withoutOverlapping(25);
Schedule::command('yak:recover-stopped-tasks')->everyFifteenMinutes()->withoutOverlapping(45);
// Failing checks reach Slack through the command itself; a non-zero exit would make the
// scheduler report every failing run, even a single blip, as an exception.
Schedule::command('yak:healthcheck --exit-zero')->everyFifteenMinutes();
Schedule::command('yak:scan-ci')->everyTwoHours()->withoutOverlapping(180);
Schedule::command('yak:sync-pull-requests')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('yak:tune-pr-reviews')->weeklyOn(1, '08:00')->withoutOverlapping(120);
Schedule::command('yak:observations:prune')->daily();
Schedule::command('yak:telemetry:prune')->daily();
Schedule::command('telemetry:flush')->everyMinute()->withoutOverlapping(5);
Schedule::command('yak:reconcile-pr-state')->hourly()->withoutOverlapping(120);
Schedule::command('yak:resend-failed-github-webhooks')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:poll-drone-ci')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:armed-merges:check')->everyMinute()->withoutOverlapping(15);
Schedule::job(PollPullRequestReactionsJob::class)->hourly()->name('poll-pr-reactions');
Schedule::job(HibernateIdleDeploymentsJob::class)->everyMinute()->name('deployments:hibernate-idle')->withoutOverlapping(15);
Schedule::job(SweepExpiredDeploymentsJob::class)->hourly()->name('deployments:sweep-expired')->withoutOverlapping(120);
Schedule::job(WatchdogStuckDeploymentsJob::class)->everyTenMinutes()->name('deployments:watchdog-stuck')->withoutOverlapping(30);
Schedule::job(GarbageCollectTemplateSnapshotsJob::class)->hourly()->name('deployments:gc-template-snapshots')->withoutOverlapping(120);
Schedule::job(BackfillOpenPrDeploymentsJob::class)->hourly()->name('deployments:backfill-open-prs')->withoutOverlapping(120);
Schedule::command('yak:co-owner:sweep')->hourly()->withoutOverlapping(120);
Schedule::command('yak:preview-repair:sweep')->hourly()->withoutOverlapping(120);
Schedule::command('yak:prune-session-store')->daily();
Schedule::command('yak:prune-thread-events')->daily();
Schedule::command('yak:prune-step-images')->daily();
Schedule::command('yak:prune-expired-cache')->hourly()->withoutOverlapping(120);
Schedule::command('yak:claude-accounts-expiry')->daily();
Schedule::command('yak:deliver-stack-results')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:check-stack-usage')->everyFiveMinutes()->withoutOverlapping(30);
Schedule::command('yak:run-automations')->everyMinute()->withoutOverlapping(15);
Schedule::command('automations:sweep-questions')->hourly()->withoutOverlapping(120);
Schedule::command('automations:expire-drafts')->hourly()->withoutOverlapping(120);
Schedule::command('automations:start-follow-ups')->hourly()->withoutOverlapping(120);
Schedule::command('automations:pause-unattended')->daily();
Schedule::command('automations:send-digests')->everyFifteenMinutes()->withoutOverlapping(30);
Schedule::command('automations:drain-events')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:sweep-api-requests')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:thread-sandboxes')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:ask-sweep')->everyMinute()->withoutOverlapping(15);
Schedule::call(fn () => app(ReviewCopies::class)->sweep())->everyMinute()->name('review-copies:sweep')->withoutOverlapping(15);
Schedule::call(fn () => app(ReviewBuilds::class)->sweep())->everyMinute()->name('review-builds:sweep')->withoutOverlapping(15);
Schedule::call(fn () => app(ReviewBuilds::class)->requestNightly())->dailyAt('03:00')->name('review-builds:nightly')->withoutOverlapping(60);
Schedule::command('yak:warm-sandboxes')->everyFifteenSeconds()->withoutOverlapping(1);
Schedule::command('yak:mac-runs')->everyThirtySeconds()->withoutOverlapping(1);
Schedule::command('yak:report-stuck-turns')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:reap-account-slots')->everyMinute()->withoutOverlapping(15);
Schedule::command('model:prune', ['--model' => [ActionRun::class, DeviceAuthorization::class, DevicePairingCode::class, CiJobFailure::class, ClaudeAccountUsageSample::class, TaskAttachment::class, MacRun::class, ThreadPlacement::class]])->daily();
Schedule::call(function (): void {
    app(DeviceFlow::class)->clearRepeatableTokens();
    app(PairingCodes::class)->clearRepeatableTokens();
})->everyMinute()->name('devices:clear-repeatable-tokens');
Schedule::command('yak:revoke-idle-phones')->daily();
Schedule::command('yak:live-activities:prune-channels')->daily()->withoutOverlapping(720);
Schedule::command('yak:expire-teleports')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:dataset-updates')->everyMinute()->withoutOverlapping(15);
Schedule::command('yak:dataset-sweep')->hourly()->withoutOverlapping(120);
Schedule::command('yak:ssh-sweep')->hourly()->withoutOverlapping(120);
Schedule::job(new SweepShellGitHubTokensJob)->everyMinute()->name('ssh:sweep-shell-github-tokens')->withoutOverlapping(15);
// A person who loses access on GitHub loses it in Yak within one run.
Schedule::call(fn () => SyncRepositoryPeopleJob::dispatchForAll())->everyTenMinutes()->name('repositories:sync-people')->withoutOverlapping(10);
Schedule::command('yak:sync-repository-visibility')->hourly()->withoutOverlapping(120);
Schedule::command('yak:sync-repository-visibility --unknown')->everyMinute()->withoutOverlapping(15);
Schedule::call(fn () => SyncSentryAlertsJob::dispatchForAll())->hourly()->name('sentry:sync-alerts')->withoutOverlapping(120);
Schedule::job(new SweepSentryBacklogJob)->dailyAt('06:00')->name('sentry:sweep-backlog')->withoutOverlapping(900);
