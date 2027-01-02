<?php

use App\Http\Controllers\AnalyticsController;
use App\Http\Controllers\Api\App\ActionRunController as AppActionRunController;
use App\Http\Controllers\Api\App\BroadcastAuthController as AppBroadcastAuthController;
use App\Http\Controllers\Api\App\DeviceCodeController as AppDeviceCodeController;
use App\Http\Controllers\Api\App\DeviceController as AppDeviceController;
use App\Http\Controllers\Api\App\DevicePairController as AppDevicePairController;
use App\Http\Controllers\Api\App\DeviceTokenController as AppDeviceTokenController;
use App\Http\Controllers\Api\App\InstanceController as AppInstanceController;
use App\Http\Controllers\Api\App\MeController as AppMeController;
use App\Http\Controllers\Api\App\SignedMediaController;
use App\Http\Controllers\Api\App\Threads\ClarificationAnswerController as AppClarificationAnswerController;
use App\Http\Controllers\Api\App\Threads\NewThreadController as AppNewThreadController;
use App\Http\Controllers\Api\App\Threads\QueuedMessageController as AppQueuedMessageController;
use App\Http\Controllers\Api\App\Threads\ThreadActionController as AppThreadActionController;
use App\Http\Controllers\Api\App\Threads\ThreadController as AppThreadController;
use App\Http\Controllers\Api\App\Threads\ThreadEventController as AppThreadEventController;
use App\Http\Controllers\Api\App\Threads\ThreadListController as AppThreadListController;
use App\Http\Controllers\Api\App\Threads\ThreadMessageController as AppThreadMessageController;
use App\Http\Controllers\Api\App\Threads\ThreadSeenController as AppThreadSeenController;
use App\Http\Controllers\Api\App\Threads\ThreadShareController as AppThreadShareController;
use App\Http\Controllers\Api\Cli\SessionFileController;
use App\Http\Controllers\Api\Cli\SshLookupController;
use App\Http\Controllers\Api\Cli\StackMessageController;
use App\Http\Controllers\Api\Cli\TeleportController;
use App\Http\Controllers\Api\Cli\ThreadLookupController;
use App\Http\Controllers\Api\Mac\MacReportController;
use App\Http\Controllers\Api\Mac\MacRunController;
use App\Http\Controllers\AppEmbed\SessionController as AppEmbedSessionController;
use App\Http\Controllers\ArtifactController;
use App\Http\Controllers\AskController;
use App\Http\Controllers\AskPictureController;
use App\Http\Controllers\AskThreadController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Auth\LinearOAuthController;
use App\Http\Controllers\Automations\AutomationController;
use App\Http\Controllers\Automations\AutomationListController;
use App\Http\Controllers\Automations\BuiltInAutomationController;
use App\Http\Controllers\ChangelogController;
use App\Http\Controllers\ChannelController;
use App\Http\Controllers\Cli\DeviceCodeController;
use App\Http\Controllers\Cli\DeviceController;
use App\Http\Controllers\Cli\DeviceTokenController;
use App\Http\Controllers\Cli\MeController;
use App\Http\Controllers\Cli\RepositoryResolveController;
use App\Http\Controllers\CostDashboardController;
use App\Http\Controllers\Deployments\AuthBounceController;
use App\Http\Controllers\Deployments\DeploymentActionController;
use App\Http\Controllers\Deployments\DeploymentController;
use App\Http\Controllers\Deployments\ShareLinkController;
use App\Http\Controllers\Desktop\SessionController as DesktopSessionController;
use App\Http\Controllers\Devices\DeviceApprovalController;
use App\Http\Controllers\DrainServerController;
use App\Http\Controllers\ErrorFixController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\Home\HomeController;
use App\Http\Controllers\Ideas\IdeaController;
use App\Http\Controllers\InstallScriptController;
use App\Http\Controllers\Internal\DeploymentStatusController;
use App\Http\Controllers\Internal\DeploymentWakeController;
use App\Http\Controllers\Internal\PreviewAuthController;
use App\Http\Controllers\Internal\SessionStoreController;
use App\Http\Controllers\Internal\SshActivityController;
use App\Http\Controllers\Internal\SshAuthorizedKeysController;
use App\Http\Controllers\Internal\SshListenersController;
use App\Http\Controllers\Internal\SshTerminalCheckController;
use App\Http\Controllers\Internal\SshTerminalRedeemController;
use App\Http\Controllers\Internal\SshWakeController;
use App\Http\Controllers\Internal\ThreadPreviewHostStatusController;
use App\Http\Controllers\Internal\ThreadPreviewWakeController;
use App\Http\Controllers\MarketplaceController;
use App\Http\Controllers\ObservationController;
use App\Http\Controllers\PaletteSearchController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\Projects\ProjectDecisionController;
use App\Http\Controllers\Projects\ProjectFileController;
use App\Http\Controllers\Projects\ProjectLinearController;
use App\Http\Controllers\Projects\ProjectRoadmapController;
use App\Http\Controllers\Projects\ProjectStateController;
use App\Http\Controllers\Projects\ThreadProjectController;
use App\Http\Controllers\PromptController;
use App\Http\Controllers\PromptPreviewController;
use App\Http\Controllers\PromptVersionController;
use App\Http\Controllers\PrReviews\FindingRatingController;
use App\Http\Controllers\PrReviews\PrReviewFeedbackController;
use App\Http\Controllers\PrReviews\PrReviewForPrController;
use App\Http\Controllers\PrReviews\ReviewTuningSuggestionController;
use App\Http\Controllers\Repositories\ApprovalSettingsController;
use App\Http\Controllers\Repositories\BulkRepositoryController;
use App\Http\Controllers\Repositories\GitHubAccountsCheckController;
use App\Http\Controllers\Repositories\GitHubCiDetectController;
use App\Http\Controllers\Repositories\GitHubRepoSearchController;
use App\Http\Controllers\Repositories\ManifestController;
use App\Http\Controllers\Repositories\RepositoryAccessCheckController;
use App\Http\Controllers\Repositories\RepositoryActionController;
use App\Http\Controllers\Repositories\RepositoryClaudeAccountController;
use App\Http\Controllers\Repositories\RepositoryController;
use App\Http\Controllers\Repositories\RepositoryDatasetController;
use App\Http\Controllers\Repositories\RepositoryRunController;
use App\Http\Controllers\Repositories\RepositorySettingsController;
use App\Http\Controllers\Repositories\SentryAlertController;
use App\Http\Controllers\RetryTemplateCopyController;
use App\Http\Controllers\ReviewAppController;
use App\Http\Controllers\ReviewPillController;
use App\Http\Controllers\ReviewQuestionController;
use App\Http\Controllers\Reviews\ReviewActionController;
use App\Http\Controllers\Reviews\ReviewCodeController;
use App\Http\Controllers\Reviews\ReviewController;
use App\Http\Controllers\Reviews\ReviewDraftController;
use App\Http\Controllers\Reviews\ReviewImageController;
use App\Http\Controllers\Reviews\ReviewIssueSearchController;
use App\Http\Controllers\Reviews\ReviewListController;
use App\Http\Controllers\Reviews\ReviewTerminalController;
use App\Http\Controllers\Reviews\ReviewViewController;
use App\Http\Controllers\ServersController;
use App\Http\Controllers\ServerSettingsController;
use App\Http\Controllers\Settings\ConnectionController;
use App\Http\Controllers\Settings\ConnectionSignInController;
use App\Http\Controllers\Settings\McpServerController;
use App\Http\Controllers\Settings\PrReviewSettingsController;
use App\Http\Controllers\SharedFileController;
use App\Http\Controllers\SkillController;
use App\Http\Controllers\SystemController;
use App\Http\Controllers\TaskAttachmentController;
use App\Http\Controllers\Tasks\PullRequestImageController;
use App\Http\Controllers\Tasks\TaskRedirectController;
use App\Http\Controllers\Threads\ContinueTurnController;
use App\Http\Controllers\Threads\ExistingWorkController;
use App\Http\Controllers\Threads\LinearTicketController;
use App\Http\Controllers\Threads\LocalTurnsController;
use App\Http\Controllers\Threads\NewThreadController;
use App\Http\Controllers\Threads\NewThreadFormController;
use App\Http\Controllers\Threads\OpenQuestionsController;
use App\Http\Controllers\Threads\Preview\ThreadPreviewHeartbeatController;
use App\Http\Controllers\Threads\Preview\ThreadPreviewRestoreController;
use App\Http\Controllers\Threads\Preview\ThreadPreviewStatusController;
use App\Http\Controllers\Threads\Preview\ThreadPreviewWarmController;
use App\Http\Controllers\Threads\PullRequests\ArmedMergeController;
use App\Http\Controllers\Threads\PullRequests\AskToFixController;
use App\Http\Controllers\Threads\PullRequests\MergeOrderController;
use App\Http\Controllers\Threads\PullRequests\PullRequestActionsController;
use App\Http\Controllers\Threads\PullRequests\PullRequestsShowController;
use App\Http\Controllers\Threads\RebuildElsewhereController;
use App\Http\Controllers\Threads\RepositoryAccessController;
use App\Http\Controllers\Threads\RepositorySetupStatusController;
use App\Http\Controllers\Threads\RestoreRetryController;
use App\Http\Controllers\Threads\RetryExistingWorkController;
use App\Http\Controllers\Threads\SandboxWarmupController;
use App\Http\Controllers\Threads\SkipExistingWorkController;
use App\Http\Controllers\Threads\Stack\ChildDiffController;
use App\Http\Controllers\Threads\Stack\ChildOverrideController;
use App\Http\Controllers\Threads\Stack\StackChildStoreController;
use App\Http\Controllers\Threads\Stack\StackLimitController;
use App\Http\Controllers\Threads\Stack\StackShowController;
use App\Http\Controllers\Threads\Stack\StackStopController;
use App\Http\Controllers\Threads\StepHoldAnswerController;
use App\Http\Controllers\Threads\StoreThreadController;
use App\Http\Controllers\Threads\TerminalSessionController;
use App\Http\Controllers\Threads\ThreadAccessRequestController;
use App\Http\Controllers\Threads\ThreadAccountController;
use App\Http\Controllers\Threads\ThreadAgentController;
use App\Http\Controllers\Threads\ThreadAllowanceController;
use App\Http\Controllers\Threads\ThreadApiRequestController;
use App\Http\Controllers\Threads\ThreadApiResponseController;
use App\Http\Controllers\Threads\ThreadBranchSyncController;
use App\Http\Controllers\Threads\ThreadChecklistController;
use App\Http\Controllers\Threads\ThreadCiRefreshController;
use App\Http\Controllers\Threads\ThreadCiRerunController;
use App\Http\Controllers\Threads\ThreadClaimController;
use App\Http\Controllers\Threads\ThreadCloseController;
use App\Http\Controllers\Threads\ThreadCommentController;
use App\Http\Controllers\Threads\ThreadConnectionRequestController;
use App\Http\Controllers\Threads\ThreadConnectionSwitchController;
use App\Http\Controllers\Threads\ThreadController;
use App\Http\Controllers\Threads\ThreadCoOwnerController;
use App\Http\Controllers\Threads\ThreadDecisionController;
use App\Http\Controllers\Threads\ThreadDestroyController;
use App\Http\Controllers\Threads\ThreadDiffController;
use App\Http\Controllers\Threads\ThreadDraftController;
use App\Http\Controllers\Threads\ThreadEnvironmentController;
use App\Http\Controllers\Threads\ThreadEventController;
use App\Http\Controllers\Threads\ThreadFeedbackController;
use App\Http\Controllers\Threads\ThreadFileController;
use App\Http\Controllers\Threads\ThreadIdeaController;
use App\Http\Controllers\Threads\ThreadLinearIssueController;
use App\Http\Controllers\Threads\ThreadListController;
use App\Http\Controllers\Threads\ThreadListViewController;
use App\Http\Controllers\Threads\ThreadLogController;
use App\Http\Controllers\Threads\ThreadMessageController;
use App\Http\Controllers\Threads\ThreadNoteController;
use App\Http\Controllers\Threads\ThreadPeopleController;
use App\Http\Controllers\Threads\ThreadPlanController;
use App\Http\Controllers\Threads\ThreadPullRequestController;
use App\Http\Controllers\Threads\ThreadQueueController;
use App\Http\Controllers\Threads\ThreadQueuedMessageController;
use App\Http\Controllers\Threads\ThreadReopenController;
use App\Http\Controllers\Threads\ThreadRepositoryAccessController;
use App\Http\Controllers\Threads\ThreadRepositoryAnswerController;
use App\Http\Controllers\Threads\ThreadRepositoryController;
use App\Http\Controllers\Threads\ThreadReviewAddressController;
use App\Http\Controllers\Threads\ThreadReviewCodeController;
use App\Http\Controllers\Threads\ThreadRunLogController;
use App\Http\Controllers\Threads\ThreadRunNextController;
use App\Http\Controllers\Threads\ThreadSecretController;
use App\Http\Controllers\Threads\ThreadSeenController;
use App\Http\Controllers\Threads\ThreadSettingsAcceptController;
use App\Http\Controllers\Threads\ThreadSettingsResetController;
use App\Http\Controllers\Threads\ThreadShareController;
use App\Http\Controllers\Threads\ThreadSharedFileController;
use App\Http\Controllers\Threads\ThreadSnoozeController;
use App\Http\Controllers\Threads\ThreadStarController;
use App\Http\Controllers\Threads\ThreadStepImageController;
use App\Http\Controllers\Threads\ThreadStepLimitController;
use App\Http\Controllers\Threads\ThreadTaskActionController;
use App\Http\Controllers\Threads\ThreadTeleportRequestController;
use App\Http\Controllers\Threads\ThreadTitleController;
use App\Http\Controllers\Threads\ThreadUsageLimitCheckController;
use App\Http\Controllers\Threads\TryClaudeNowController;
use App\Http\Controllers\Threads\WipRescueDismissController;
use App\Http\Controllers\UsageCoverController;
use App\Http\Controllers\UsageLimitsController;
use App\Http\Controllers\VideoThemeAssetController;
use App\Http\Controllers\WalkthroughController;
use App\Http\Controllers\YakUpdateController;
use App\Http\Middleware\BindDeviceToolCaller;
use App\Http\Middleware\ClientProtocol;
use App\Http\Middleware\EnsureAskPerson;
use App\Http\Middleware\OpenFileInFull;
use App\Mcp\Servers\YakServer;
use App\Models\User;
use App\Services\E2e\E2eMode;
use App\Services\Threads\StepImages;
use Cbox\TelemetryUi\Mcp\Servers\TelemetryServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;

Route::get('/', HomeController::class)->name('home');

Route::get('install', InstallScriptController::class)->name('install');

// Loaded by shared Markdown files, whose frame runs in an opaque origin that sends no session.
Route::get('files/assets/mermaid.js', [SharedFileController::class, 'mermaid'])->name('shared-files.mermaid');

Route::get('letmein', function () {
    abort_unless(app()->environment('local') || E2eMode::isActive(), 404);

    $user = User::query()->first() ?? User::factory()->create();
    auth()->login($user);

    return redirect()->intended(route('home'));
})->name('letmein');

// The phone's embedded web view: the hand-off (no session yet) and the thread page on its restricted guard.
Route::post('app/embed/session', AppEmbedSessionController::class)->middleware('throttle:app-embed-redeem')->name('app.embed.session');
// The web view of a Mac or a phone: the hand-off (no session yet) that gives it a full web session.
Route::post('desktop/session', DesktopSessionController::class)->middleware('throttle:app-desktop-redeem')->name('desktop.session');

Route::get('app/embed/threads/{thread}', [ThreadController::class, 'show'])->middleware('auth:app-embed')->name('app.embed.threads.show');
// The same Deployments and PR reviews pages as the web, read-only: the pages hide their write controls in the embed.
Route::middleware('auth:app-embed')->prefix('app/embed')->group(function (): void {
    Route::get('deployments', [DeploymentController::class, 'index'])->name('app.embed.deployments.index');
    Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])->name('app.embed.deployments.show');
    Route::get('pr-reviews', PrReviewFeedbackController::class)->name('app.embed.pr-reviews.index');
    // The repository slug has the web route's shape: one segment, or two when it came from GitHub (owner/name).
    Route::get('pr-reviews/{repoSlug}/{prNumber}', [PrReviewForPrController::class, 'show'])
        ->name('app.embed.pr-reviews.show')
        ->where(['repoSlug' => '[A-Za-z0-9._-]{1,100}(?:/[A-Za-z0-9._-]{1,100})?', 'prNumber' => '[0-9]{1,10}']);
});

Route::middleware('guest')->group(function () {
    Route::view('login', 'auth.login')->name('login');
    Route::get('auth/google', [GoogleAuthController::class, 'redirect'])->name('auth.google');
    Route::get('auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback');
});

Route::middleware(['auth'])->group(function () {
    Route::get('walkthroughs/{task}', [WalkthroughController::class, 'show'])->name('walkthroughs.show');
    Route::get('walkthroughs/{task}/video', [WalkthroughController::class, 'video'])->name('walkthroughs.video');
    Route::get('tasks', [TaskRedirectController::class, 'index'])->name('tasks');
    Route::get('tasks/{task}', [TaskRedirectController::class, 'show'])->name('tasks.show');
    Route::get('tasks/{task}/pr-images/{asset}', PullRequestImageController::class)
        ->whereUuid('asset')
        ->name('tasks.pr-images.show');
    Route::get('task-attachments/{attachment}', TaskAttachmentController::class)
        ->middleware('signed')
        ->name('task-attachments.show');
    Route::get('costs', CostDashboardController::class)->name('costs');
    Route::get('usage', UsageLimitsController::class)->name('usage');
    Route::post('usage/accounts/{account}/cover', [UsageCoverController::class, 'store'])->name('usage.cover.store');
    Route::delete('usage/accounts/{account}/cover', [UsageCoverController::class, 'destroy'])->name('usage.cover.destroy');
    Route::get('analytics', AnalyticsController::class)->name('analytics');

    Route::post('repository-access/check', RepositoryAccessCheckController::class)->middleware('throttle:6,1')->name('repository-access.check');
    Route::get('repos', [RepositoryController::class, 'index'])->name('repos');
    Route::get('repos/create', [RepositoryController::class, 'create'])->name('repos.create');
    Route::post('repos', [RepositoryController::class, 'store'])->name('repos.store');
    Route::post('repos/bulk', [BulkRepositoryController::class, 'store'])->name('repos.bulk-store');
    Route::get('repos/adding', [BulkRepositoryController::class, 'adding'])->name('repos.adding');
    Route::get('repos/github-search', GitHubRepoSearchController::class)->name('repos.github-search');
    Route::post('repos/github-accounts/check', GitHubAccountsCheckController::class)->middleware('throttle:20,1')->name('repos.github-accounts.check');
    Route::get('repos/github-detect', GitHubCiDetectController::class)->name('repos.github-detect');
    Route::post('repos/{repository}/dataset/enable', [RepositoryDatasetController::class, 'enable'])
        ->name('repos.dataset.enable')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/dataset/disable', [RepositoryDatasetController::class, 'disable'])
        ->name('repos.dataset.disable')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/dataset/retry', [RepositoryDatasetController::class, 'retry'])
        ->name('repos.dataset.retry')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/sentry-alerts/retry', [SentryAlertController::class, 'retry'])
        ->name('repos.sentry-alerts.retry')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::get('repos/{repository}/edit', [RepositoryController::class, 'edit'])
        ->name('repos.edit')
        ->where('repository', '.+');
    Route::get('repos/{repository}/risk-profile', [RepositoryActionController::class, 'showConcerns'])
        ->name('repos.risk-profile.show')
        ->where('repository', '.+');
    Route::get('repos/{repository}/approvals', [ApprovalSettingsController::class, 'show'])
        ->name('repos.approvals.show')
        ->where('repository', '.+');
    Route::put('repos/{repository}/approvals', [ApprovalSettingsController::class, 'update'])
        ->name('repos.approvals.update')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/approvals/check', [ApprovalSettingsController::class, 'check'])
        ->name('repos.approvals.check')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/approvals/review/{number}', [ApprovalSettingsController::class, 'review'])
        ->name('repos.approvals.review')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+')
        ->whereNumber('number');
    Route::get('repos/{repository}/runs', [RepositoryRunController::class, 'show'])
        ->name('repos.runs.index')
        ->where('repository', '.+');
    Route::get('repos/{repository}/runs/{task}', [RepositoryRunController::class, 'show'])
        ->name('repos.runs.show')
        ->where('repository', '.+');
    Route::get('repos/{repository}/runs/{task}/log', [RepositoryRunController::class, 'log'])
        ->name('repos.runs.log')
        ->where('repository', '.+');
    Route::post('repos/{repository}/runs/{task}/retry', [RepositoryRunController::class, 'retry'])
        ->name('repos.runs.retry')
        ->middleware(['can:manageRepository,repository', 'task.drive'])
        ->where('repository', '.+');
    Route::get('repos/{repository}/settings/{section}', [RepositorySettingsController::class, 'show'])
        ->name('repos.settings.show')
        ->where('repository', '.+')
        ->whereIn('section', ['review', 'previews', 'sandbox', 'dataset', 'accounts', 'danger']);
    Route::put('repos/{repository}/review-deep-settings', [PrReviewSettingsController::class, 'updateRepository'])
        ->name('repos.review-deep.update')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::patch('repos/{repository}', [RepositoryController::class, 'update'])
        ->name('repos.update')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::delete('repos/{repository}', [RepositoryController::class, 'destroy'])
        ->name('repos.destroy')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/toggle-active', [RepositoryActionController::class, 'toggleActive'])
        ->name('repos.toggle-active')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/rerun-setup', [RepositoryActionController::class, 'rerunSetup'])
        ->name('repos.rerun-setup')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/config/refresh', [RepositoryActionController::class, 'refreshConfig'])
        ->name('repos.config.refresh')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/config/migrate', [RepositoryActionController::class, 'migrateConfig'])
        ->name('repos.config.migrate')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/review-open-prs', [RepositoryActionController::class, 'reviewOpenPrs'])
        ->name('repos.review-open-prs')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/concerns/draft', [RepositoryActionController::class, 'draftConcerns'])
        ->name('repos.concerns.draft')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::post('repos/{repository}/rebuild-deployments', [RepositoryActionController::class, 'rebuildDeployments'])
        ->name('repos.rebuild-deployments')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');
    Route::put('repos/{repository}/manifest', [ManifestController::class, 'update'])
        ->name('repos.manifest.update')
        ->middleware('can:manageRepository,repository')
        ->where('repository', '.+');

    Route::get('observations', ObservationController::class)->name('observations');
    Route::get('observations/open', [ErrorFixController::class, 'index'])->name('observations.open');
    Route::post('observations/open/close', [ErrorFixController::class, 'close'])->name('observations.close');
    Route::get('ideas', IdeaController::class)->name('ideas');

    Route::get('yak-update', YakUpdateController::class)->name('yak-update');
    Route::get('changelog', [ChangelogController::class, 'index'])->name('changelog');
    Route::get('changelog/latest', [ChangelogController::class, 'latest'])->name('changelog.latest');
    Route::post('changelog/dismiss', [ChangelogController::class, 'dismiss'])->name('changelog.dismiss');

    Route::get('health', [HealthController::class, 'index'])->name('health');
    Route::get('system/servers', [ServersController::class, 'index'])->name('servers.index');
    Route::get('system/servers/{server}', [ServersController::class, 'show'])->name('servers.show');
    Route::post('system/servers/{server}/copies/{copy}/retry', RetryTemplateCopyController::class)->middleware('can:manageYak')->name('servers.copies.retry');
    Route::middleware('can:manageYak')->group(function (): void {
        Route::put('system/servers/{server}/settings', ServerSettingsController::class)->name('servers.settings.update');
        Route::post('system/servers/{server}/drain', [DrainServerController::class, 'store'])->name('servers.drain.store');
        Route::delete('system/servers/{server}/drain', [DrainServerController::class, 'destroy'])->name('servers.drain.destroy');
    });
    Route::get('system/{path?}', SystemController::class)->where('path', '.*')->name('system');
    Route::post('health/refresh', [HealthController::class, 'refreshAll'])->name('health.refresh');
    Route::post('health/{check}/refresh', [HealthController::class, 'refreshOne'])->name('health.check.refresh');
    Route::get('channels', ChannelController::class)->name('channels');

    Route::get('automations', [AutomationListController::class, 'index'])->name('automations.index');
    Route::post('automations', [AutomationController::class, 'store'])->name('automations.store');
    Route::patch('automations/built-in/{builtIn}', [BuiltInAutomationController::class, 'update'])->name('automations.built-in.update');
    Route::put('automations/built-in/sentry/policy', [BuiltInAutomationController::class, 'updateSentryPolicy'])->name('automations.built-in.sentry-policy.update');
    Route::get('automations/built-in/{builtIn}/runs', [BuiltInAutomationController::class, 'runs'])->name('automations.built-in.runs');
    Route::patch('automations/{automation}', [AutomationController::class, 'update'])->name('automations.update');
    Route::delete('automations/{automation}', [AutomationController::class, 'destroy'])->name('automations.destroy');
    Route::post('automations/{automation}/toggle', [AutomationController::class, 'toggle'])->name('automations.toggle');
    Route::post('automations/{automation}/run-now', [AutomationController::class, 'runNow'])->name('automations.run-now');
    Route::get('automations/{automation}/runs', [AutomationController::class, 'runs'])->name('automations.runs');
    require __DIR__ . '/automations.php';

    Route::get('skills', [SkillController::class, 'index'])->name('skills');
    Route::middleware('can:manageYak')->group(function (): void {
        Route::post('skills', [SkillController::class, 'store'])->name('skills.install');
        Route::patch('skills/{name}', [SkillController::class, 'update'])
            ->name('skills.update')
            ->where('name', '.+');
        Route::post('skills/{name}/update', [SkillController::class, 'upgrade'])
            ->name('skills.upgrade')
            ->where('name', '.+');
        Route::delete('skills/{name}', [SkillController::class, 'destroy'])
            ->name('skills.destroy')
            ->where('name', '.+');

        Route::post('marketplaces', [MarketplaceController::class, 'store'])->name('marketplaces.store');
        Route::post('marketplaces/refresh', [MarketplaceController::class, 'refresh'])->name('marketplaces.refresh');
        Route::delete('marketplaces/{name}', [MarketplaceController::class, 'destroy'])
            ->name('marketplaces.destroy')
            ->where('name', '.+');
    });

    Route::get('mcp', [McpServerController::class, 'index'])->name('mcp');

    Route::get('settings/connections', [ConnectionController::class, 'index'])->name('connections.index');
    Route::post('settings/connections', [ConnectionController::class, 'store'])->name('connections.store');
    Route::get('settings/connections/callback', [ConnectionSignInController::class, 'callback'])->name('connections.callback');
    Route::patch('settings/connections/{connection}', [ConnectionController::class, 'update'])->name('connections.update');
    Route::delete('settings/connections/{connection}', [ConnectionController::class, 'destroy'])->name('connections.destroy');
    Route::post('settings/connections/{connection}/check', [ConnectionController::class, 'check'])->name('connections.check');
    Route::get('settings/connections/{connection}/sign-in', [ConnectionSignInController::class, 'start'])->name('connections.sign-in');
    Route::delete('settings/connections/{connection}/sign-in', [ConnectionSignInController::class, 'destroy'])->name('connections.sign-out');
    Route::delete('mcp/{name}', [McpServerController::class, 'destroy'])->middleware('can:manageYak')->where('name', '.+')->name('mcp.destroy');

    Route::get('prompts', [PromptController::class, 'index'])->name('prompts');
    Route::get('prompts/{slug}', [PromptController::class, 'show'])->name('prompts.show');
    Route::put('prompts/{slug}', [PromptController::class, 'update'])->name('prompts.update');
    Route::delete('prompts/{slug}', [PromptController::class, 'reset'])->name('prompts.reset');
    Route::post('prompts/{slug}/preview', PromptPreviewController::class)->name('prompts.preview');
    Route::get('prompts/{slug}/versions/{version}', [PromptVersionController::class, 'show'])
        ->name('prompts.versions.show')
        ->where('version', '[0-9]+');
    Route::get('palette/search', PaletteSearchController::class)->name('palette.search');

    Route::middleware(EnsureAskPerson::class)->prefix('ask')->name('ask.')->group(function (): void {
        Route::get('messages', [AskController::class, 'index'])->name('index');
        Route::post('messages', [AskController::class, 'store'])->middleware('throttle:30,1')->name('store');
        Route::get('pictures/{picture}', AskPictureController::class)->whereNumber('picture')->name('pictures.show');
        Route::post('seen', [AskController::class, 'seen'])->name('seen');
        Route::post('threads', AskThreadController::class)->middleware('throttle:30,1')->name('threads.store');
        Route::post('messages/{message}/stop', [AskController::class, 'stop'])->whereNumber('message')->name('stop');
    });
    Route::get('reviews', [ReviewListController::class, 'index'])->name('reviews');
    Route::post('reviews/sync', [ReviewListController::class, 'retry'])->middleware('throttle:6,1')->name('reviews.sync');
    Route::post('reviews/views', [ReviewViewController::class, 'store'])->name('reviews.views.store');
    Route::delete('reviews/views/{view}', [ReviewViewController::class, 'destroy'])->name('reviews.views.destroy');
    Route::middleware(EnsureAskPerson::class)->prefix('reviews/{repoSlug}/{number}')->name('reviews.')->where(['repoSlug' => '.+', 'number' => '[0-9]{1,10}'])->group(function (): void {
        Route::get('/', [ReviewController::class, 'show'])->name('show');
        Route::get('files', [ReviewCodeController::class, 'files'])->name('files');
        Route::get('tree', [ReviewCodeController::class, 'tree'])->name('tree');
        Route::get('content', [ReviewCodeController::class, 'content'])->name('content');
        Route::get('images/{asset}', ReviewImageController::class)->name('images.show')->whereUuid('asset');
        Route::get('linear-issues', ReviewIssueSearchController::class)->name('linear-issues');
        Route::put('viewed', [ReviewDraftController::class, 'markViewed'])->name('viewed');
        Route::put('comments/{comment}', [ReviewDraftController::class, 'saveComment'])->name('comments.save');
        Route::delete('comments/{comment}', [ReviewDraftController::class, 'deleteComment'])->name('comments.delete');
        Route::post('submit', [ReviewActionController::class, 'submit'])->name('submit');
        Route::post('reviewers', [ReviewActionController::class, 'askForReview'])->name('ask');
        Route::post('merge', [ReviewActionController::class, 'merge'])->name('merge');
        Route::post('issue', [ReviewActionController::class, 'linkIssue'])->name('link-issue');
        Route::delete('issue', [ReviewActionController::class, 'unlinkIssue'])->name('unlink-issue');
        Route::post('self-review', [ReviewActionController::class, 'approveOwn'])->name('self-review');
        Route::post('fixes', [ReviewActionController::class, 'askForFixes'])->name('fixes');
        Route::get('questions', [ReviewQuestionController::class, 'index'])->name('questions.index');
        Route::post('questions', [ReviewQuestionController::class, 'store'])->middleware('throttle:30,1')->name('questions.store');
        Route::get('app', [ReviewAppController::class, 'show'])->name('app.show');
        Route::post('app', [ReviewAppController::class, 'open'])->middleware('throttle:30,1')->name('app.open');
        Route::post('app/restart', [ReviewAppController::class, 'restart'])->middleware('throttle:10,1')->name('app.restart');
        Route::post('app/terminal-sessions', ReviewTerminalController::class)->name('app.terminal-sessions.store');
        Route::get('app/output', [ReviewAppController::class, 'output'])->name('app.output');
        Route::get('app/frame', [ReviewAppController::class, 'frame'])->name('app.frame');
        Route::post('app/case', [ReviewAppController::class, 'choose'])->middleware('throttle:60,1')->name('app.choose');
        Route::post('app/cases', [ReviewAppController::class, 'request'])->middleware('throttle:10,1')->name('app.cases.store');
        Route::delete('app/cases/{set}', [ReviewAppController::class, 'forget'])->whereNumber('set')->name('app.cases.destroy');
        Route::post('app/fix', [ReviewAppController::class, 'fix'])->middleware('throttle:10,1')->name('app.fix');
        Route::post('video', [ReviewAppController::class, 'record'])->middleware('throttle:10,1')->name('video.record');
    });

    Route::get('pr-reviews', PrReviewFeedbackController::class)->name('pr-reviews');
    Route::post('pr-reviews/suggestions/apply-prompts', [ReviewTuningSuggestionController::class, 'applyAllPrompts'])->middleware('can:manageYak')->name('pr-reviews.suggestions.apply-prompts');
    Route::post('pr-reviews/suggestions/{suggestion}/apply', [ReviewTuningSuggestionController::class, 'apply'])->middleware('can:manageYak')->name('pr-reviews.suggestions.apply');
    Route::post('pr-reviews/suggestions/{suggestion}/dismiss', [ReviewTuningSuggestionController::class, 'dismiss'])->middleware('can:manageYak')->name('pr-reviews.suggestions.dismiss');
    Route::post('pr-reviews/suggestions/{suggestion}/open-pull-request', [ReviewTuningSuggestionController::class, 'openPullRequest'])->middleware('can:manageYak')->name('pr-reviews.suggestions.open-pull-request');
    Route::post('review-findings/{finding}/rating', [FindingRatingController::class, 'store'])->name('review-findings.rating');
    Route::get('pr-reviews/for/{repoSlug}/{prNumber}', [PrReviewForPrController::class, 'show'])
        ->name('pr-reviews.for-pr')
        ->where('repoSlug', '.+')
        ->where('prNumber', '[0-9]+');
    Route::post('pr-reviews/for/{repoSlug}/{prNumber}/rerun', [PrReviewForPrController::class, 'rerun'])
        ->name('pr-reviews.for-pr.rerun')
        ->where('repoSlug', '.+')
        ->where('prNumber', '[0-9]+');
    Route::get('pr-reviews/for/{repoSlug}/{prNumber}/runs/{task}/log', [PrReviewForPrController::class, 'runLog'])
        ->name('pr-reviews.for-pr.runs.log')
        ->where('repoSlug', '.+')
        ->where('prNumber', '[0-9]+');
    Route::post('pr-reviews/for/{repoSlug}/{prNumber}/runs/{task}/rerun', [PrReviewForPrController::class, 'rerunRun'])
        ->middleware('task.drive')
        ->name('pr-reviews.for-pr.runs.rerun')
        ->where('repoSlug', '.+')
        ->where('prNumber', '[0-9]+');

    Route::get('deployments', [DeploymentController::class, 'index'])->name('deployments');
    Route::get('deployments/{deployment}', [DeploymentController::class, 'show'])
        ->name('deployments.show');
    Route::patch('deployments/{deployment}/hibernation', [DeploymentActionController::class, 'updateHibernation'])
        ->name('deployments.hibernation.update');
    Route::post('deployments/{deployment}/rebuild', [DeploymentActionController::class, 'rebuild'])
        ->name('deployments.rebuild');
    Route::delete('deployments/{deployment}', [DeploymentActionController::class, 'destroy'])
        ->name('deployments.destroy');
    Route::post('deployments/{deployment}/share', [ShareLinkController::class, 'store'])
        ->name('deployments.share.store');
    Route::delete('deployments/{deployment}/share', [ShareLinkController::class, 'destroy'])
        ->name('deployments.share.destroy');

    Route::get('auth/linear', [LinearOAuthController::class, 'redirect'])->name('auth.linear.redirect');
    Route::get('auth/linear/callback', [LinearOAuthController::class, 'callback'])->name('auth.linear.callback');

    // Threads and the thread page.
    Route::post('threads/{thread}/messages', [ThreadMessageController::class, 'store'])
        ->name('threads.messages.store');
    Route::get('threads/{thread}/agents/{agent:task_id}/log', [ThreadAgentController::class, 'log'])
        ->scopeBindings()
        ->name('threads.agents.log');
    Route::post('threads/{thread}/messages/retry', [ThreadMessageController::class, 'retry'])
        ->middleware('thread.drive')
        ->name('threads.messages.retry');
    Route::post('threads/{thread}/messages/discard', [ThreadMessageController::class, 'discard'])
        ->middleware('thread.drive')
        ->name('threads.messages.discard');
    Route::post('threads/{thread}/stop', [ThreadMessageController::class, 'stop'])
        ->middleware('thread.drive')
        ->name('threads.stop');
    Route::middleware('thread.drive')->group(function (): void {
        Route::post('threads/{thread}/claude/try-now', TryClaudeNowController::class)->name('threads.claude.try-now');
        Route::get('threads/{thread}/people', ThreadPeopleController::class)->name('threads.people.index');
        Route::post('threads/{thread}/comments', [ThreadCommentController::class, 'store'])->name('threads.comments.store');
        Route::get('threads/{thread}/notes', [ThreadNoteController::class, 'index'])->name('threads.notes.index');
        Route::post('threads/{thread}/notes', [ThreadNoteController::class, 'store'])->name('threads.notes.store');
        Route::post('threads/{thread}/open-questions', [OpenQuestionsController::class, 'answer'])->name('threads.open-questions.answer');
        Route::delete('threads/{thread}/open-questions', [OpenQuestionsController::class, 'dismiss'])->name('threads.open-questions.dismiss');
        Route::post('threads/{thread}/decisions', [ThreadDecisionController::class, 'store'])->name('threads.decisions.store');
        Route::post('threads/{thread}/notes/send', [ThreadNoteController::class, 'send'])->name('threads.notes.send');
        Route::post('threads/{thread}/notes/{noteId}/restore', [ThreadNoteController::class, 'restore'])->whereNumber('noteId')->name('threads.notes.restore');
        Route::post('threads/{thread}/step-limit', ThreadStepLimitController::class)->name('threads.step-limit.store');
        Route::post('threads/{thread}/connections', [ThreadConnectionSwitchController::class, 'store'])->name('threads.connections.store');
        Route::delete('threads/{thread}/connections', [ThreadConnectionSwitchController::class, 'destroy'])->name('threads.connections.destroy');
        Route::post('threads/{thread}/agents/stop', [ThreadAgentController::class, 'stopAll'])->name('threads.agents.stop-all');
        Route::scopeBindings()->group(function (): void {
            Route::post('threads/{thread}/secret-requests/{secretRequest}/approval', [ThreadSecretController::class, 'approve'])->name('threads.secret-requests.approve');
            Route::post('threads/{thread}/secret-requests/{secretRequest}/item', [ThreadSecretController::class, 'look'])->middleware('throttle:30,1')->name('threads.secret-requests.look');
            Route::delete('threads/{thread}/secret-requests/{secretRequest}', [ThreadSecretController::class, 'decline'])->name('threads.secret-requests.decline');
            Route::post('threads/{thread}/connection-requests/{connectionRequest}', [ThreadConnectionRequestController::class, 'decide'])->name('threads.connection-requests.decide');
            Route::post('threads/{thread}/decisions/{decision}/choice', [ThreadDecisionController::class, 'choose'])->name('threads.decisions.choose');
            Route::put('threads/{thread}/decisions/{decision}/preference', [ThreadDecisionController::class, 'prefer'])->name('threads.decisions.prefer');
            Route::post('threads/{thread}/decisions/{decision}/withdrawal', [ThreadDecisionController::class, 'withdraw'])->name('threads.decisions.withdraw');
            Route::post('threads/{thread}/decisions/{decision}/pick', [ThreadDecisionController::class, 'pick'])->name('threads.decisions.pick');
            Route::post('threads/{thread}/notes/{note}/send-now', [ThreadNoteController::class, 'sendNow'])->name('threads.notes.send-now');
            Route::patch('threads/{thread}/notes/{note}', [ThreadNoteController::class, 'update'])->name('threads.notes.update');
            Route::delete('threads/{thread}/notes/{note}', [ThreadNoteController::class, 'destroy'])->name('threads.notes.destroy');
            Route::post('threads/{thread}/agents/{agent:task_id}/stop', [ThreadAgentController::class, 'stop'])->name('threads.agents.stop');
            Route::post('threads/{thread}/agents/{agent:task_id}/messages', [ThreadAgentController::class, 'message'])->name('threads.agents.messages.store');
            Route::get('threads/{thread}/api-requests/{apiRequest}', [ThreadApiRequestController::class, 'show'])->name('threads.api-requests.show');
            Route::patch('threads/{thread}/api-requests/{apiRequest}', [ThreadApiRequestController::class, 'update'])->name('threads.api-requests.update');
            Route::delete('threads/{thread}/api-requests/{apiRequest}', [ThreadApiRequestController::class, 'destroy'])->name('threads.api-requests.destroy');
            Route::get('threads/{thread}/api-responses/{apiResponse}', [ThreadApiResponseController::class, 'show'])->name('threads.api-requests.responses.show');
            Route::post('threads/{thread}/api-responses/{apiResponse}/cancel', [ThreadApiResponseController::class, 'cancel'])->name('threads.api-requests.responses.cancel');
        });
        Route::get('threads/{thread}/api-requests', [ThreadApiRequestController::class, 'index'])->name('threads.api-requests.index');
        Route::get('threads/{thread}/api-requests-missing', [ThreadApiRequestController::class, 'missing'])->name('threads.api-requests.missing');
        Route::post('threads/{thread}/api-requests', [ThreadApiRequestController::class, 'store'])->name('threads.api-requests.store');
        Route::get('threads/{thread}/api-endpoints', [ThreadApiRequestController::class, 'endpoints'])->name('threads.api-requests.endpoints');
        Route::post('threads/{thread}/api-test-keys/reset', [ThreadApiRequestController::class, 'resetKeys'])->name('threads.api-requests.keys.reset');
        Route::post('threads/{thread}/plan/start', [ThreadPlanController::class, 'start'])->name('threads.plan.start');
        Route::patch('threads/{thread}/plan/parts/{key}', [ThreadPlanController::class, 'updatePart'])->name('threads.plan.parts.update');
        Route::delete('threads/{thread}/plan/parts/{key}', [ThreadPlanController::class, 'destroyPart'])->name('threads.plan.parts.destroy');
        Route::post('threads/{thread}/plan/parts/{key}/retry', [ThreadPlanController::class, 'retryPart'])->name('threads.plan.parts.retry');
        Route::patch('threads/{thread}/checklist/{position}', [ThreadChecklistController::class, 'update'])->whereNumber('position')->name('threads.checklist.update');
        Route::post('threads/{thread}/repository-answer', ThreadRepositoryAnswerController::class)->name('threads.repository-answer.store');
        Route::post('threads/{thread}/retry', [ThreadTaskActionController::class, 'retry'])->name('threads.retry');
        Route::delete('threads/{thread}/retry', [ThreadTaskActionController::class, 'cancelRetry'])->name('threads.cancel-retry');
        Route::post('threads/{thread}/continue-work/retry', RetryExistingWorkController::class)->name('threads.continue-work.retry');
        Route::post('threads/{thread}/continue-work/skip', SkipExistingWorkController::class)->name('threads.continue-work.skip');
        Route::post('threads/{thread}/ci/rerun', ThreadCiRerunController::class)->name('threads.ci.rerun');
        Route::post('threads/{thread}/ci/sync-branch', ThreadBranchSyncController::class)->name('threads.ci.sync-branch');
        Route::post('threads/{thread}/settings/reset', ThreadSettingsResetController::class)->name('threads.settings.reset');
        Route::post('threads/{thread}/settings/accept', ThreadSettingsAcceptController::class)->name('threads.settings.accept');
        Route::post('threads/{thread}/usage-limit/check', ThreadUsageLimitCheckController::class)->name('threads.usage-limit.check');
        Route::put('threads/{thread}/account', [ThreadAccountController::class, 'update'])->name('threads.account.update');
        Route::post('threads/{thread}/ci/refresh', ThreadCiRefreshController::class)->name('threads.ci.refresh');
        Route::post('threads/{thread}/run-next', ThreadRunNextController::class)->name('threads.run-next');
        Route::post('threads/{thread}/cancel', [ThreadTaskActionController::class, 'cancel'])->name('threads.cancel');
        Route::post('threads/{thread}/move', [ThreadTaskActionController::class, 'move'])->name('threads.move');
        Route::post('threads/{thread}/setup-and-continue', [ThreadTaskActionController::class, 'setUpRepositoryAndContinue'])->name('threads.setup-and-continue');
        Route::post('threads/{thread}/request-review', [ThreadTaskActionController::class, 'requestReview'])->name('threads.request-review');
        Route::post('threads/{thread}/walkthrough/skip-filming', [ThreadTaskActionController::class, 'skipFilming'])->name('threads.walkthrough.skip-filming');
        Route::post('threads/{thread}/retry-render', [ThreadTaskActionController::class, 'retryRender'])->name('threads.retry-render');
        Route::post('threads/{thread}/clarification-answers', [ThreadTaskActionController::class, 'answerClarification'])->name('threads.clarification-answers.store');
        Route::post('threads/{thread}/holds/{hold:public_id}/answer', StepHoldAnswerController::class)->name('threads.holds.answer');
        Route::delete('threads/{thread}/secrets/{secret}', [ThreadSecretController::class, 'destroy'])->withoutScopedBindings()->name('threads.secrets.destroy');
        Route::delete('threads/{thread}/allowances/{allowance}', [ThreadAllowanceController::class, 'destroy'])->name('threads.allowances.destroy');
        Route::post('threads/{thread}/co-owner/approve', [ThreadCoOwnerController::class, 'approve'])->name('threads.co-owner.approve');
        Route::post('threads/{thread}/co-owner/request-changes', [ThreadCoOwnerController::class, 'requestChanges'])->name('threads.co-owner.request-changes');
        Route::post('threads/{thread}/co-owner/reject', [ThreadCoOwnerController::class, 'reject'])->name('threads.co-owner.reject');
        Route::post('threads/{thread}/co-owner/withdraw', [ThreadCoOwnerController::class, 'withdraw'])->name('threads.co-owner.withdraw');
        Route::post('threads/{thread}/co-owner/check-access', [ThreadCoOwnerController::class, 'checkAccess'])->name('threads.co-owner.check-access');
        Route::post('threads/{thread}/co-owner/tag', [ThreadCoOwnerController::class, 'tag'])->name('threads.co-owner.tag');
        Route::post('threads/{thread}/co-owner/decline', [ThreadCoOwnerController::class, 'decline'])->name('threads.co-owner.decline');
        Route::get('threads/{thread}/co-owner/candidates', [ThreadCoOwnerController::class, 'candidates'])->name('threads.co-owner.candidates');
        Route::patch('threads/{thread}/queued-messages/{message}', [ThreadQueuedMessageController::class, 'update'])->name('threads.queued-messages.update');
        Route::delete('threads/{thread}/queued-messages/{message}', [ThreadQueuedMessageController::class, 'destroy'])->name('threads.queued-messages.destroy');
        Route::post('threads/{thread}/queue/resume', [ThreadQueueController::class, 'resume'])->name('threads.queue.resume');
        Route::put('threads/{thread}/queue/order', [ThreadQueueController::class, 'order'])->name('threads.queue.order');
    });
    Route::put('threads/{thread}/idea', ThreadIdeaController::class)->name('threads.idea.update');
    Route::post('threads/{thread}/continue', ContinueTurnController::class)
        ->name('threads.continue');
    Route::post('threads/{thread}/wip-rescue/dismiss', WipRescueDismissController::class)
        ->name('threads.wip-rescue.dismiss');
    Route::post('threads/{thread}/restore/retry', RestoreRetryController::class)
        ->name('threads.restore.retry');
    Route::post('threads/{thread}/rebuild-elsewhere', RebuildElsewhereController::class)
        ->name('threads.rebuild-elsewhere');
    Route::get('threads/log', ThreadLogController::class)->name('threads.log');
    Route::get('threads/new', NewThreadController::class)->name('threads.new');
    Route::get('threads/new/form', NewThreadFormController::class)->name('threads.new.form');
    Route::post('threads', StoreThreadController::class)->name('threads.store');
    Route::post('sandbox-warmups', [SandboxWarmupController::class, 'store'])->middleware('throttle:60,1')->name('sandbox-warmups.store');
    Route::post('sandbox-warmups/release', [SandboxWarmupController::class, 'release'])->middleware('throttle:60,1')->name('sandbox-warmups.release');
    Route::get('threads/{thread}', [ThreadController::class, 'show'])
        ->name('threads.show');

    // Projects: threads that belong together.
    Route::get('projects', [ProjectController::class, 'index'])->name('projects.index');
    Route::get('projects/list', [ProjectController::class, 'list'])->name('projects.list');
    Route::post('projects', [ProjectController::class, 'store'])->name('projects.store');
    Route::post('projects/linear', [ProjectLinearController::class, 'use'])->name('projects.linear.use');
    Route::post('projects/linear/retry', [ProjectLinearController::class, 'retry'])->middleware('throttle:10,1')->name('projects.linear.retry');
    Route::post('projects/moves/{move}/undo', [ThreadProjectController::class, 'undo'])->name('projects.moves.undo');
    Route::post('projects/moves/{move}/answer', [ThreadProjectController::class, 'answer'])->name('projects.moves.answer');
    Route::post('projects/move-batches/{batch}/undo', [ThreadProjectController::class, 'undoBatch'])->whereUuid('batch')->name('projects.moves.undo-batch');
    Route::get('projects/{project}', [ProjectController::class, 'show'])->name('projects.show');
    Route::patch('projects/{project}', [ProjectController::class, 'update'])->name('projects.update');
    Route::post('projects/{project}/close', [ProjectStateController::class, 'close'])->name('projects.close');
    Route::post('projects/{project}/open', [ProjectStateController::class, 'open'])->name('projects.open');
    Route::post('projects/{project}/open/undo', [ProjectStateController::class, 'undoOpen'])->name('projects.open.undo');
    Route::put('projects/{project}/pin', [ProjectStateController::class, 'pin'])->name('projects.pin');
    Route::delete('projects/{project}/pin', [ProjectStateController::class, 'unpin'])->name('projects.unpin');
    Route::put('projects/{project}/linear', [ProjectLinearController::class, 'link'])->name('projects.linear.link');
    Route::delete('projects/{project}/linear', [ProjectLinearController::class, 'unlink'])->name('projects.linear.unlink');
    Route::post('projects/{project}/roadmap', ProjectRoadmapController::class)->name('projects.roadmap');
    Route::post('projects/{project}/files', [ProjectFileController::class, 'store'])->name('projects.files.store');
    Route::post('projects/{project}/decisions', [ProjectDecisionController::class, 'store'])->name('projects.decisions.store');
    Route::get('projects/{project}/files/{file}', [ProjectFileController::class, 'show'])->name('projects.files.show');
    Route::delete('projects/{project}/files/{file}', [ProjectFileController::class, 'destroy'])->name('projects.files.destroy');
    Route::post('projects/{project}/files/{file}/restore', [ProjectFileController::class, 'restore'])->name('projects.files.restore');
    Route::delete('projects/{project}/decisions/{decision}', [ProjectDecisionController::class, 'destroy'])->name('projects.decisions.destroy');
    Route::post('projects/{project}/decisions/{decision}/undo', [ProjectDecisionController::class, 'undo'])->name('projects.decisions.undo');
    Route::post('projects/{project}/decisions/{decision}/restore', [ProjectDecisionController::class, 'restore'])->name('projects.decisions.restore');
    Route::middleware('thread.drive')->group(function (): void {
        Route::put('threads/{thread}/project', [ThreadProjectController::class, 'update'])->name('threads.project.update');
        Route::post('threads/{thread}/project', [ThreadProjectController::class, 'make'])->name('threads.project.make');
        Route::post('threads/{thread}/project/linear', [ThreadProjectController::class, 'useLinear'])->name('threads.project.linear');
        Route::post('threads/{thread}/project/files/retry', [ThreadProjectController::class, 'deliverFiles'])->name('threads.project.files.retry');
    });

    // Claude accounts.
    Route::put('repos/{repository}/claude-account', [RepositoryClaudeAccountController::class, 'updateMine'])->name('repos.claude-account.update');

    // Shell and thread list.
    Route::get('threads/list', ThreadListController::class)->name('threads.list');
    Route::post('threads/views', [ThreadListViewController::class, 'store'])->name('threads.views.store');
    Route::patch('threads/views/{view}', [ThreadListViewController::class, 'update'])->name('threads.views.update');
    Route::delete('threads/views/{view}', [ThreadListViewController::class, 'destroy'])->name('threads.views.destroy');
    Route::post('threads/views/{view}/hidden', [ThreadListViewController::class, 'toggleHidden'])->name('threads.views.hidden');
    Route::post('threads/{thread}/seen', ThreadSeenController::class)
        ->name('threads.seen');
    Route::post('threads/{thread}/star', ThreadStarController::class)
        ->name('threads.star');
    Route::post('threads/{thread}/snooze', [ThreadSnoozeController::class, 'store'])
        ->name('threads.snooze.store');
    Route::delete('threads/{thread}/snooze', [ThreadSnoozeController::class, 'destroy'])
        ->name('threads.snooze.destroy');
    Route::post('threads/{thread}/claim', ThreadClaimController::class)
        ->name('threads.claim');
    Route::put('threads/{thread}/draft', ThreadDraftController::class)
        ->middleware('throttle:120,1')
        ->name('threads.draft.update');
    Route::patch('threads/{thread}/title', ThreadTitleController::class)
        ->name('threads.title.update');
    Route::post('threads/{thread}/close', ThreadCloseController::class)
        ->name('threads.close');
    Route::post('threads/{thread}/reopen', ThreadReopenController::class)
        ->name('threads.reopen');
    Route::delete('threads/{thread}', ThreadDestroyController::class)
        ->name('threads.destroy');

    // Changes.
    Route::put('threads/{thread}/files/{sharedFile}/team-share', ThreadSharedFileController::class)
        ->where('sharedFile', '[0-9A-Za-z]{26}')
        ->name('threads.shared-files.team-share');

    Route::get('files/{publicId}', [SharedFileController::class, 'show'])
        ->where('publicId', '[0-9A-Za-z]{26}')
        ->middleware(OpenFileInFull::class)
        ->name('shared-files.show');
    Route::get('files/{publicId}/raw', [SharedFileController::class, 'raw'])
        ->where('publicId', '[0-9A-Za-z]{26}')
        ->name('shared-files.raw');

    Route::get('threads/{thread}/diff', [ThreadDiffController::class, 'show'])
        ->name('threads.diff.show');
    Route::get('threads/{thread}/diff/files/{file}', [ThreadDiffController::class, 'showFile'])
        ->name('threads.diff.files.show')
        ->where(['file' => '[0-9]+']);
    Route::get('threads/{thread}/reviews/{number}/findings', [ThreadReviewCodeController::class, 'findings'])
        ->name('threads.reviews.findings')
        ->where(['number' => '[0-9]+']);
    Route::get('threads/{thread}/reviews/{number}/range', [ThreadReviewCodeController::class, 'range'])
        ->name('threads.reviews.range')
        ->where(['number' => '[0-9]+']);
    Route::post('threads/{thread}/reviews/address', [ThreadReviewAddressController::class, 'address'])
        ->name('threads.reviews.address');
    Route::post('threads/{thread}/reviews/{number}/once', [ThreadReviewAddressController::class, 'once'])
        ->name('threads.reviews.once')
        ->where(['number' => '[0-9]+']);
    Route::post('threads/{thread}/reviews/{number}/resume-deep', [ThreadReviewAddressController::class, 'resumeDeep'])
        ->name('threads.reviews.resume-deep')
        ->where(['number' => '[0-9]+']);
    Route::post('threads/{thread}/review-questions/{card}/send', [ThreadReviewAddressController::class, 'send'])
        ->name('threads.review-questions.send')
        ->where(['card' => '[0-9]+']);
    Route::put('threads/{thread}/review-questions/{card}/draft', [ThreadReviewAddressController::class, 'draft'])
        ->name('threads.review-questions.draft')
        ->where(['card' => '[0-9]+']);
    Route::post('threads/{thread}/review-items', [ThreadReviewAddressController::class, 'item'])
        ->name('threads.review-items');
    Route::post('threads/{thread}/feedback/reply', [ThreadFeedbackController::class, 'reply'])
        ->name('threads.feedback.reply');
    Route::post('threads/{thread}/feedback/choose', [ThreadFeedbackController::class, 'choose'])
        ->name('threads.feedback.choose');
    Route::post('threads/{thread}/feedback/ask-again', [ThreadFeedbackController::class, 'askAgain'])
        ->name('threads.feedback.ask-again');
    Route::post('threads/{thread}/feedback/sync', [ThreadFeedbackController::class, 'sync'])
        ->name('threads.feedback.sync');
    Route::post('threads/{thread}/review-loop', [ThreadReviewAddressController::class, 'loop'])
        ->name('threads.review-loop');
    Route::post('threads/{thread}/review-items/{item}/take-off', [ThreadReviewAddressController::class, 'takeOff'])
        ->name('threads.review-items.take-off')
        ->where(['item' => '[0-9]+']);
    Route::put('threads/{thread}/review-items/{item}/reply', [ThreadReviewAddressController::class, 'updateReply'])
        ->name('threads.review-items.reply.update')
        ->where(['item' => '[0-9]+']);
    Route::post('threads/{thread}/review-items/{item}/reply', [ThreadReviewAddressController::class, 'postReply'])
        ->name('threads.review-items.reply.post')
        ->where(['item' => '[0-9]+']);
    Route::get('threads/{thread}/runs/{run}/log', [ThreadRunLogController::class, 'show'])
        ->name('threads.runs.log')
        ->where(['run' => '[0-9]+']);
    Route::get('threads/{thread}/tasks/{task}/log', [ThreadRunLogController::class, 'showTask'])
        ->name('threads.tasks.log');
    Route::get('threads/{thread}/local-turns', LocalTurnsController::class)
        ->name('threads.local-turns');
    Route::get('threads/{thread}/environment', [ThreadEnvironmentController::class, 'show'])
        ->name('threads.environment.show');
    Route::post('threads/{thread}/pull-request', [ThreadPullRequestController::class, 'store'])
        ->name('threads.pull-request.store');
    Route::get('threads/{thread}/linear-issues/search', [ThreadLinearIssueController::class, 'search'])
        ->name('threads.linear-issues.search');
    Route::get('threads/{thread}/linear-issues/{identifier}/preview', [ThreadLinearIssueController::class, 'preview'])
        ->where('identifier', '[A-Z][A-Z0-9]*-[0-9]+')
        ->name('threads.linear-issues.preview');
    Route::post('threads/{thread}/linear-issues', [ThreadLinearIssueController::class, 'store'])
        ->name('threads.linear-issues.store');
    Route::post('threads/{thread}/linear-issues/create', [ThreadLinearIssueController::class, 'create'])
        ->name('threads.linear-issues.create');
    Route::delete('threads/{thread}/linear-issues/{row}', [ThreadLinearIssueController::class, 'destroy'])
        ->name('threads.linear-issues.destroy');
    Route::post('threads/{thread}/linear-issues/{row}/answer', [ThreadLinearIssueController::class, 'answer'])
        ->name('threads.linear-issues.answer');

    // Realtime.
    Route::get('threads/{thread}/events', [ThreadEventController::class, 'index'])
        ->name('threads.events.index');
    Route::get('threads/{thread}/events/{sequence}', [ThreadEventController::class, 'show'])
        ->name('threads.events.show')
        ->where(['sequence' => '[0-9]+']);

    // Visibility and sharing.
    Route::get('threads/{thread}/share', [ThreadShareController::class, 'show'])
        ->name('threads.share.show');
    Route::put('threads/{thread}/share', [ThreadShareController::class, 'update'])
        ->name('threads.share.update');
    // The person who asks cannot see the thread, so its id is not bound to the model.
    Route::post('threads/{threadId}/access-request', [ThreadAccessRequestController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('threads.access-requests.store');
    Route::post('threads/{thread}/access-requests/{accessRequest}/approve', [ThreadAccessRequestController::class, 'approve'])
        ->name('threads.access-requests.approve');
    Route::post('threads/{thread}/access-requests/{accessRequest}/decline', [ThreadAccessRequestController::class, 'decline'])
        ->name('threads.access-requests.decline');

    // Device approval and teleport requests.
    Route::get('device', [DeviceApprovalController::class, 'show'])->name('device.show');
    Route::post('device/approve', [DeviceApprovalController::class, 'approve'])->middleware('not.desktop')->name('device.approve');
    Route::post('device/deny', [DeviceApprovalController::class, 'deny'])->name('device.deny');

    Route::post('threads/{thread}/teleport-request', [ThreadTeleportRequestController::class, 'store'])
        ->name('threads.teleport-request.store');
    Route::delete('threads/{thread}/teleport-request', [ThreadTeleportRequestController::class, 'destroy'])
        ->name('threads.teleport-request.destroy');

    // Stacks.
    Route::post('threads/{thread}/stack/take-over', [ChildOverrideController::class, 'takeOver'])
        ->name('threads.stack.take-over');
    Route::post('threads/{thread}/stack/split', [ChildOverrideController::class, 'split'])
        ->name('threads.stack.split');
    Route::post('threads/{thread}/stack/drop', [ChildOverrideController::class, 'drop'])
        ->name('threads.stack.drop');

    Route::post('threads/{thread}/rerun', [ChildOverrideController::class, 'rerun'])
        ->name('threads.rerun');

    Route::patch('threads/{thread}/stack/limit', StackLimitController::class)
        ->name('threads.stack.limit');

    Route::post('threads/{thread}/stack/stop', StackStopController::class)
        ->name('threads.stack.stop');

    Route::get('threads/{thread}/stack', StackShowController::class)
        ->name('threads.stack.show');
    Route::post('threads/{thread}/stack/children', StackChildStoreController::class)
        ->name('threads.stack.children.store');
    Route::get('threads/{thread}/stack/children/{child}/diff', ChildDiffController::class)
        ->name('threads.stack.children.diff');

    // Previews.
    Route::get('threads/{thread}/preview/status', ThreadPreviewStatusController::class)
        ->name('threads.preview.status');
    Route::post('threads/{thread}/preview/heartbeat', ThreadPreviewHeartbeatController::class)
        ->name('threads.preview.heartbeat');
    Route::post('threads/{thread}/preview/warm', ThreadPreviewWarmController::class)
        ->name('threads.preview.warm');
    Route::post('threads/{thread}/preview/restore', ThreadPreviewRestoreController::class)
        ->name('threads.preview.restore');

    // Files.
    Route::get('threads/{thread}/files', [ThreadFileController::class, 'tree'])
        ->name('threads.files.tree');
    Route::get('threads/{thread}/files/content', [ThreadFileController::class, 'show'])
        ->name('threads.files.show');
    Route::get('threads/{thread}/files/image', [ThreadFileController::class, 'image'])
        ->name('threads.files.image');
    Route::get('threads/{thread}/step-images/{image}', ThreadStepImageController::class)
        ->where('image', StepImages::NAME_PATTERN)
        ->name('threads.step-images.show');
    Route::put('threads/{thread}/files/content', [ThreadFileController::class, 'update'])
        ->name('threads.files.update');

    // Terminal sessions (ssh).
    Route::post('threads/{thread}/terminal-sessions', [TerminalSessionController::class, 'store'])
        ->name('threads.terminal-sessions.store');

    // Multi-repo and pull requests.
    Route::get('threads/new/repository-access', RepositoryAccessController::class)
        ->middleware('throttle:30,1')
        ->name('threads.repository-access');

    Route::get('threads/new/existing-work', [ExistingWorkController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('threads.existing-work');

    Route::get('threads/new/my-pull-requests', [ExistingWorkController::class, 'mine'])
        ->middleware('throttle:60,1')
        ->name('threads.my-pull-requests');

    Route::get('threads/new/linear-tickets', [LinearTicketController::class, 'index'])
        ->middleware('throttle:60,1')
        ->name('threads.linear-tickets');

    Route::get('threads/new/linear-tickets/{identifier}', [LinearTicketController::class, 'show'])
        ->where('identifier', '[A-Z][A-Z0-9]*-\d+')
        ->middleware('throttle:120,1')
        ->name('threads.linear-tickets.show');

    Route::get('threads/new/linear-tickets/{identifier}/images/{name}', [LinearTicketController::class, 'image'])
        ->where(['identifier' => '[A-Z][A-Z0-9]*-\d+', 'name' => '[0-9a-f]{20}'])
        ->middleware('throttle:240,1,linear-ticket-image')
        ->name('threads.linear-tickets.image');

    Route::get('threads/new/linear-people', [LinearTicketController::class, 'people'])
        ->middleware('throttle:60,1')
        ->name('threads.linear-people');

    Route::put('threads/new/linear-people', [LinearTicketController::class, 'pickPerson'])
        ->middleware('throttle:10,1')
        ->name('threads.linear-people.pick');

    Route::get('threads/new/repository-setup', RepositorySetupStatusController::class)
        ->middleware('throttle:60,1')
        ->name('threads.repository-setup');

    Route::post('threads/{thread}/repository-access/ask', [ThreadRepositoryAccessController::class, 'ask'])
        ->middleware('throttle:10,1')
        ->name('threads.repository-access.ask');

    Route::post('threads/{thread}/repository-access/check', [ThreadRepositoryAccessController::class, 'check'])
        ->middleware('throttle:10,1')
        ->name('threads.repository-access.check');

    Route::patch('threads/{thread}/repositories/{repository}', [ThreadRepositoryController::class, 'update'])
        ->name('threads.repositories.update')
        ->where(['repository' => '[0-9]+'])
        ->scopeBindings();

    Route::post('threads/{thread}/repositories/{repository}/retry', [ThreadRepositoryController::class, 'retry'])
        ->name('threads.repositories.retry')
        ->where(['repository' => '[0-9]+'])
        ->scopeBindings();

    Route::get('threads/{thread}/pull-requests', PullRequestsShowController::class)
        ->name('threads.pull-requests.show');
    Route::put('threads/{thread}/pull-requests/order', MergeOrderController::class)
        ->name('threads.pull-requests.order');
    Route::post('threads/{thread}/pull-requests/{repository}/fix', AskToFixController::class)
        ->name('threads.pull-requests.fix')
        ->where(['repository' => '[0-9]+']);
    Route::post('threads/{thread}/pull-requests/merge-all', [PullRequestActionsController::class, 'mergeAll'])
        ->name('threads.pull-requests.merge-all');
    Route::post('threads/{thread}/pull-requests/{row}/merge', [PullRequestActionsController::class, 'merge'])
        ->name('threads.pull-requests.merge')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/draft', [PullRequestActionsController::class, 'draft'])
        ->name('threads.pull-requests.draft')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/ready', [PullRequestActionsController::class, 'ready'])
        ->name('threads.pull-requests.ready')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/update-branch', [PullRequestActionsController::class, 'updateBranch'])
        ->name('threads.pull-requests.update-branch')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/request-review', [PullRequestActionsController::class, 'requestReview'])
        ->name('threads.pull-requests.request-review')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/armed-merge', [ArmedMergeController::class, 'store'])
        ->name('threads.pull-requests.armed-merge.store')
        ->whereNumber('row');
    Route::delete('threads/{thread}/pull-requests/{row}/armed-merge', [ArmedMergeController::class, 'destroy'])
        ->name('threads.pull-requests.armed-merge.destroy')
        ->whereNumber('row');
    Route::post('threads/{thread}/pull-requests/{row}/armed-merge/address', [ArmedMergeController::class, 'address'])
        ->name('threads.pull-requests.armed-merge.address')
        ->whereNumber('row');
    Route::delete('threads/{thread}/armed-merges/{armedMerge}', [ArmedMergeController::class, 'destroyOutside'])
        ->name('threads.armed-merges.destroy')
        ->whereNumber('armedMerge');
    Route::post('threads/{thread}/armed-merges/{armedMerge}/again', [ArmedMergeController::class, 'rearmOutside'])
        ->name('threads.armed-merges.again')
        ->whereNumber('armedMerge');

    // A thread link that lost part of its id. Stays last, so every real address under threads/ wins.
    Route::get('threads/{unknownThread}', fn () => abort(404))->name('threads.unknown');
});

// Device flow and CLI API: no session, authenticated by signed codes or device tokens.
Route::prefix('api/cli/v1')->middleware('client.protocol:cli')->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group(function (): void {
    Route::post('device/code', DeviceCodeController::class)->middleware('throttle:cli-device-code')->name('cli.device.code');
    Route::post('device/token', DeviceTokenController::class)->name('cli.device.token');

    Route::middleware('auth.device')->group(function (): void {
        Route::get('me', MeController::class)->name('cli.me');
        Route::delete('device', [DeviceController::class, 'destroy'])->name('cli.device.destroy');
        Route::post('repos/resolve', RepositoryResolveController::class)->name('cli.repos.resolve');
    });
});

// Yak tools for Claude Code on a person's computer, over MCP.
Mcp::web('api/cli/v1/mcp', YakServer::class)
    ->middleware(['client.protocol:cli', 'auth.device', BindDeviceToolCaller::class])
    ->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE);

// What a build Mac calls: no session, authenticated by the token of the Mac. It sends no protocol version.
Route::prefix('api/mac/v1')->middleware('auth.mac')->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group(function (): void {
    Route::post('report', MacReportController::class)->name('mac.report');
    Route::get('runs/{run}/files', [MacRunController::class, 'files'])->whereNumber('run')->name('mac.runs.files');
    Route::post('runs/{run}/log', [MacRunController::class, 'log'])->whereNumber('run')->name('mac.runs.log');
    Route::post('runs/{run}/results', [MacRunController::class, 'results'])->whereNumber('run')->name('mac.runs.results');
    Route::post('runs/{run}/finish', [MacRunController::class, 'finish'])->whereNumber('run')->name('mac.runs.finish');
});

// The telemetry of this Yak, for a connection in Settings. The caller is a connection and not the yak command, so it
// sends no protocol version.
Mcp::web('api/telemetry/mcp', TelemetryServer::class)
    ->middleware('auth.device')
    ->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE);

// App discovery: public and outside the protocol check, so an app that is too old can still read the supported range.
Route::get('api/app/v1/instance', AppInstanceController::class)->middleware('throttle:app-instance')->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->name('app.instance');

// App API: phones and Macs, authenticated by device tokens of kind phone or mac.
Route::prefix('api/app/v1')->middleware('client.protocol:app')->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)->group(function (): void {
    Route::post('device/code', AppDeviceCodeController::class)->middleware('throttle:app-device-code')->name('app.device.code');
    Route::post('device/token', AppDeviceTokenController::class)->name('app.device.token');
    Route::post('device/pair', AppDevicePairController::class)->middleware('throttle:app-device-code')->name('app.device.pair');

    Route::middleware('auth.device:phone,mac')->group(function (): void {
        Route::get('me', AppMeController::class)->name('app.me');
        Route::delete('device', [AppDeviceController::class, 'destroy'])->name('app.device.destroy');
        Route::get('action-runs/{actionRun}', [AppActionRunController::class, 'show'])->whereNumber('actionRun')->name('app.action-runs.show');
        Route::get('threads', AppThreadListController::class)->name('app.threads.index');
        Route::get('threads/new', [AppNewThreadController::class, 'create'])->name('app.threads.new');
        Route::get('threads/new/repository-access', RepositoryAccessController::class)->middleware('throttle:30,1')->name('app.threads.repository-access');
        Route::get('threads/new/existing-work', [ExistingWorkController::class, 'index'])->middleware('throttle:app-existing-work')->name('app.threads.existing-work');
        Route::post('threads', [AppNewThreadController::class, 'store'])->name('app.threads.store');
        Route::get('threads/{thread}', [AppThreadController::class, 'show'])->name('app.threads.show');
        Route::post('threads/{thread}/messages', [AppThreadMessageController::class, 'store'])->name('app.threads.messages.store');
        Route::post('threads/{thread}/clarification-answers', AppClarificationAnswerController::class)->name('app.threads.clarification-answers.store');
        Route::get('threads/{thread}/share', [AppThreadShareController::class, 'show'])->name('app.threads.share.show');
        Route::put('threads/{thread}/share', [AppThreadShareController::class, 'update'])->name('app.threads.share.update');
        Route::post('threads/{thread}/seen', AppThreadSeenController::class)->name('app.threads.seen');
        Route::put('threads/{thread}/draft', ThreadDraftController::class)->middleware('throttle:120,1')->name('app.threads.draft.update');
        Route::post('threads/{thread}/stop', [AppThreadActionController::class, 'stop'])->middleware('thread.drive')->name('app.threads.stop');
        Route::post('threads/{thread}/continue', [AppThreadActionController::class, 'continueTurn'])->middleware('thread.drive')->name('app.threads.continue');
        Route::post('threads/{thread}/restore/retry', [AppThreadActionController::class, 'retryRestore'])->middleware('thread.drive')->name('app.threads.restore.retry');
        Route::patch('threads/{thread}/queued-messages/{message}', [AppQueuedMessageController::class, 'update'])->middleware('thread.drive')->whereUuid('message')->name('app.threads.queued-messages.update');
        Route::delete('threads/{thread}/queued-messages/{message}', [AppQueuedMessageController::class, 'destroy'])->middleware('thread.drive')->whereUuid('message')->name('app.threads.queued-messages.destroy');
        Route::post('broadcasting/auth', AppBroadcastAuthController::class)->name('app.broadcasting.auth');
        Route::get('threads/{thread}/events', [AppThreadEventController::class, 'index'])->middleware('throttle:app-events')->name('app.threads.events.index');
        Route::get('threads/{thread}/events/{sequence}', [AppThreadEventController::class, 'show'])->middleware('throttle:app-events')->where('sequence', '[0-9]{1,10}')->name('app.threads.events.show');

        /** Each feature's app routes live in routes/app/<feature>.php and inherit the protocol check and the device token above. */
        foreach (glob(__DIR__ . '/app/*.php') ?: [] as $featureRoutes) {
            require $featureRoutes;
        }
    });
});

Route::prefix('api/cli/v1')
    ->middleware(['client.protocol:cli', 'auth.device'])
    ->withoutMiddleware(ClientProtocol::WITHOUT_WEB_STATE)
    ->group(function (): void {
        Route::get('threads/by-session/{sessionId}', [ThreadLookupController::class, 'bySession']);
        Route::get('threads/{thread}', [ThreadLookupController::class, 'show']);

        Route::post('teleports', [TeleportController::class, 'begin']);
        Route::get('teleports/{teleport}', [TeleportController::class, 'show']);
        Route::post('teleports/{teleport}/complete', [TeleportController::class, 'complete']);
        Route::post('teleports/{teleport}/cancel', [TeleportController::class, 'cancel']);

        Route::get('threads/{thread}/stack-messages', [StackMessageController::class, 'index']);
        Route::post('threads/{thread}/stack-messages/ack', [StackMessageController::class, 'ack']);
        Route::get('threads/{thread}/ssh', [SshLookupController::class, 'show']);

        Route::prefix('threads/{thread}/session')
            ->middleware('throttle:cli-session')
            ->group(function (): void {
                Route::get('length', [SessionFileController::class, 'length']);
                Route::post('append', [SessionFileController::class, 'append']);
                Route::post('checkpoint', [SessionFileController::class, 'checkpoint']);
                Route::put('file', [SessionFileController::class, 'file']);
                Route::get('files', [SessionFileController::class, 'files']);
                Route::get('read', [SessionFileController::class, 'read']);
                Route::get('tree', [SessionFileController::class, 'tree']);
            });
    });

// Host-only endpoints, served to the ingress and the broker only.
Route::middleware(['restrict-to-ingress'])->group(function (): void {
    Route::middleware('session-store-token')
        ->prefix('/internal/session-store/{thread}')
        ->where(['thread' => '[0-9]+'])
        ->name('session-store.')
        ->group(function (): void {
            Route::post('append', [SessionStoreController::class, 'append'])->name('append');
            Route::get('length', [SessionStoreController::class, 'length'])->name('length');
            Route::post('checkpoint', [SessionStoreController::class, 'checkpoint'])->name('checkpoint');
            Route::put('file', [SessionStoreController::class, 'file'])->name('file');
            Route::get('read', [SessionStoreController::class, 'read'])->name('read');
            Route::get('files', [SessionStoreController::class, 'files'])->name('files');
            Route::get('tree', [SessionStoreController::class, 'tree'])->name('tree');
        });

    Route::get('/internal/threads/preview/wake', ThreadPreviewWakeController::class)->name('threads.preview.wake');
    Route::get('/internal/threads/preview/status', ThreadPreviewHostStatusController::class)->name('threads.preview.host-status');

    Route::middleware('ssh-internal-token')
        ->prefix('/internal/ssh')
        ->name('internal.ssh.')
        ->group(function (): void {
            Route::post('authorized-keys', SshAuthorizedKeysController::class)->name('authorized-keys');
            Route::get('listeners', SshListenersController::class)->name('listeners');
            Route::post('wake', SshWakeController::class)->name('wake');
            Route::post('terminal/redeem', SshTerminalRedeemController::class)->name('terminal-redeem');
            Route::post('terminal/check', SshTerminalCheckController::class)->name('terminal-check');
            Route::post('activity', SshActivityController::class)->name('activity');
        });
});

Route::get('artifacts/public/{token}', [ArtifactController::class, 'publicImage'])
    ->name('artifacts.public')
    ->where('token', '[0-9A-Za-z]{26}');

Route::get('review-pills/{kind}/{label}.png', [ReviewPillController::class, 'show'])
    ->name('review-pills.show')
    ->where('kind', '[a-z_]+')
    ->where('label', 'L[0-9]{1,6}');

Route::get('video-theme/logo', [VideoThemeAssetController::class, 'logo'])
    ->name('video-theme.logo');

Route::get('video-theme/sample', [VideoThemeAssetController::class, 'sample'])
    ->middleware('auth')
    ->name('video-theme.sample');

Route::get('artifacts/{task}/viewer/{filename}', [ArtifactController::class, 'viewer'])
    ->name('artifacts.viewer')
    ->middleware(['auth', OpenFileInFull::class])
    ->where('filename', '.*');

Route::get('artifacts/{task}/{filename}', [ArtifactController::class, 'show'])
    ->name('artifacts.show')
    ->middleware(OpenFileInFull::class)
    ->where('filename', '.*');

// Wake allows anonymous access with a valid share token OR cookie;
// otherwise falls through to requiring an authenticated session.
Route::middleware(['restrict-to-ingress'])
    ->get('/internal/deployments/wake', DeploymentWakeController::class)
    ->name('deployments.wake');

// Ticket exchange for a preview host. Caddy rewrites
// https://<preview>/_yak/auth here; it sets the host-only preview cookie.
// It runs without the web group, whose session and XSRF cookies would replace
// the ones of the app under review.
Route::middleware(['restrict-to-ingress'])
    ->withoutMiddleware('web')
    ->get('/internal/deployments/preview-auth', PreviewAuthController::class)
    ->name('deployments.preview-auth');

// Public bounce endpoint on the dashboard. The wake endpoint redirects
// unauthenticated preview visits here; this controller either forwards
// already-authed users back to the preview or kicks off the OAuth flow
// with the preview URL stored as url.intended. Signature prevents an
// attacker from crafting standalone phishing links to the endpoint —
// only the wake endpoint (which validates the `to` hostname against
// an existing deployment) can mint a valid URL.
Route::get('/deployments/auth-bounce', AuthBounceController::class)
    ->middleware('signed')
    ->name('deployments.auth-bounce');

// Status is used by the shim JS on an already-trusted page; keep `auth`.
Route::middleware(['restrict-to-ingress', 'auth'])
    ->get('/internal/deployments/status', DeploymentStatusController::class)
    ->name('deployments.status');

require __DIR__ . '/settings.php';

// Images and files in the app's task detail: signed links with no session and no phone token.
Route::middleware('signed')->group(function (): void {
    Route::get('app-media/task-attachments/{attachment}', [SignedMediaController::class, 'attachment'])
        ->whereNumber('attachment')
        ->name('app.media.task-attachments');
    Route::get('app-media/tasks/{task}/pr-images/{asset}', [SignedMediaController::class, 'pullRequestImage'])
        ->whereUuid('asset')
        ->name('app.media.pr-images');
});

// An address that no route knows gets the session, so a signed-in person sees Yak's own not-found page. The client APIs,
// webhooks and internal endpoints keep the plain answer. It takes writes too, or a write to an unknown address would answer 405.
Route::match(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], '{unknownAddress}', fn () => abort(404))
    ->where('unknownAddress', '(?!(?:api|app/embed|build|internal|webhooks)(?:/|$)).*')
    ->fallback();
