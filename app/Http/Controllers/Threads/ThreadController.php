<?php

namespace App\Http\Controllers\Threads;

use App\Enums\RepositoryRole;
use App\Enums\TaskStatus;
use App\Enums\ThreadStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ActionRunData;
use App\Http\Resources\IdeaData;
use App\Http\Resources\Projects\ThreadProjectData;
use App\Http\Resources\Redesign\PullRequestLinkData;
use App\Http\Resources\Redesign\ThreadAutomationData;
use App\Http\Resources\Redesign\ThreadBoardData;
use App\Http\Resources\Redesign\ThreadChecklistData;
use App\Http\Resources\Redesign\ThreadClosedData;
use App\Http\Resources\Redesign\ThreadConnectionRequestsData;
use App\Http\Resources\Redesign\ThreadListTab;
use App\Http\Resources\Redesign\ThreadOpenQuestionsData;
use App\Http\Resources\Redesign\ThreadWaitingData;
use App\Http\Resources\ReviewPagesData;
use App\Http\Resources\ThreadAccessRequestData;
use App\Http\Resources\ThreadActionRunsData;
use App\Http\Resources\ThreadAgentsData;
use App\Http\Resources\ThreadAppNotesData;
use App\Http\Resources\ThreadCardsData;
use App\Http\Resources\ThreadClaudeWaitData;
use App\Http\Resources\ThreadIdeaBuildsData;
use App\Http\Resources\ThreadLinearIssuesData;
use App\Http\Resources\ThreadPageData;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Http\Resources\ThreadRecapData;
use App\Http\Resources\ThreadRequestData;
use App\Http\Resources\ThreadReviewsData;
use App\Http\Resources\ThreadRunLogData;
use App\Http\Resources\ThreadSecretsData;
use App\Http\Resources\ThreadSendRunData;
use App\Http\Resources\ThreadShowData;
use App\Jobs\Threads\ResolveExistingWorkJob;
use App\Models\LinearOauthConnection;
use App\Models\Repository;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadView;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\DeployDrain;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\Holds\HoldAnswerers;
use App\Services\Threads\Holds\SettingsBaseline;
use App\Services\Threads\IdeaTicketTurn;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadFamilyWork;
use App\Services\Threads\ThreadRequestStatus;
use App\Services\Threads\ThreadTasks;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ThreadController extends Controller
{
    public function show(Request $request, Thread $thread): Response|RedirectResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        // A widget can be older than the close of its thread, and it never leads to a closed one. The address without
        // the mark follows for an open one, so a page that reloads after the close stays where it is.
        if ($request->boolean('if_open')) {
            return $thread->status === ThreadStatus::Closed ? redirect()->route('home') : redirect()->route('threads.show', $thread);
        }

        $entryId = $request->query('log');
        $thread->rememberHeadTask();

        $viewer = $request->user() ?? abort(401);
        // Read before the page marks the thread as seen, so the unread line sits where this visit began.
        $linearRows = app(ThreadLinearIssues::class)->forThread($thread);
        $linearConnection = LinearOauthConnection::active();
        $lastReadSequence = ThreadView::query()->where('user_id', $viewer->id)->where('thread_id', $thread->id)->value('last_read_sequence');

        $page = ThreadShowData::build($thread, $viewer);

        $isSettingsStopped = SettingsBaseline::changedOnce($thread);

        // Answering a held step or a settings stop needs the viewer's write access: ask for it now, in the background, and reload the page when it lands.
        if ($thread->hasRepository() && ($isSettingsStopped || $thread->holds()->whereNull('answer')->exists()) && ($holdRepository = Repository::query()->where('slug', $thread->repo)->first()) !== null) {
            app(GitHubWriteAccess::class)->forPage($holdRepository, $viewer, RemoteAudience::forThread($thread));
        }

        // Where everyone's access decides who may answer, it is read too. The job reloads this page, so it asks once a minute.
        if ($isSettingsStopped && HoldAnswerers::isCheckingAccess($thread) && Cache::add("settings-stop-access:{$thread->id}", true, 60)) {
            HoldAnswerers::refreshSoon($thread);
        }
        $page['thread']['hasRepository'] = $thread->hasRepository();

        return Inertia::render('Threads/Show', [
            ...$page,
            'claudeWait' => ThreadClaudeWaitData::for($thread),
            'actionRuns' => ThreadActionRunsData::for($thread, $viewer),
            'accessRequests' => ThreadAccessRequestData::openFor($thread, $request->user()),
            ...(($existingWorkRun = self::existingWorkRun($thread)) === null ? [] : ['existingWorkRun' => $existingWorkRun]),
            'pullRequest' => ThreadPageData::webPullRequest($thread),
            ...self::repositoryQuestionProps($thread, $request, $page['card']),
            ...self::ciChecksProps($thread, $request, $page['card'], $page['stopped']),
            ...(($waitingProgress = ThreadRequestData::waitingForRepositoryProgress($thread)) === null ? [] : ['progress' => $waitingProgress]),
            // shortcut: a tab of the previous release still reads this, remove it in the next release.
            'publicReview' => null,
            ...(($appNotes = ThreadAppNotesData::for($thread)) === null ? [] : ['appNotes' => $appNotes]),
            'turnAnchors' => $thread->is_legacy ? [] : ThreadShowData::turnAnchors($thread),
            'isExpiredCoOwnerStop' => ! $thread->is_legacy && ($head = ThreadTasks::head($thread)) !== null && ThreadCardsData::isExpiredCoOwnerStop($head),
            'queuedMessages' => $queuedMessages = ThreadQueuedMessagesData::for($thread, $request->user()),
            'queue' => ThreadQueueData::for($thread, $request->user(), $queuedMessages),
            'runs' => $runs = ThreadRunLogData::runs($thread),
            'recap' => ThreadRecapData::for($thread, $request->user(), $runs),
            'agents' => ThreadAgentsData::for($thread),
            'slashCommands' => app(SlashCommands::class)->forThread($thread),
            'board' => ThreadBoardData::for($thread, $viewer),
            'isPausedForUpdate' => DeployDrain::holdsEverything() && $page['composer']['state'] === 'working',
            'hasFailed' => $page['request']['status']['key'] === 'stopped' && ThreadRequestStatus::hasFailed($thread),
            'steps' => $thread->steps ?? [],
            'checklist' => ThreadChecklistData::for($thread, $viewer),
            'openQuestions' => ThreadOpenQuestionsData::for($thread, $viewer),
            'waitingForPlace' => ThreadWaitingData::for($thread, $viewer),
            'sendRun' => ThreadSendRunData::for($thread),
            'closedInfo' => ThreadClosedData::for($thread, $viewer),
            'openPullRequestCount' => Inertia::optional(fn (): int => app(ThreadFamilyWork::class)->openPullRequestCount($thread)),
            'connectionRequests' => ThreadConnectionRequestsData::for($thread, $viewer),
            'secretRequests' => ThreadSecretsData::requests($thread, $viewer),
            'secrets' => ThreadSecretsData::shared($thread, $viewer),
            'automationCard' => ThreadAutomationData::for($thread, $viewer),
            'project' => ThreadProjectData::for($thread, $viewer, $linearRows),
            'listTab' => ThreadListTab::for($thread, $viewer),
            'lastReadSequence' => $lastReadSequence === null ? null : (int) $lastReadSequence,
            'familyPullRequests' => $familyPullRequests = PullRequestLinkData::forFamily($thread, $viewer),
            'reviews' => ThreadReviewsData::for($thread, $viewer),
            'reviewPages' => (object) ReviewPagesData::for($thread, $familyPullRequests),
            'familyLinearIssues' => ThreadLinearIssuesData::forFamily($thread, $viewer, $linearRows, $linearConnection),
            'linearIssueCheck' => ThreadLinearIssuesData::check($linearRows),
            ...(($linearMentions = ThreadLinearIssuesData::mentions($thread, $linearConnection)) === null ? [] : ['linearMentions' => $linearMentions]),
            ...($thread->is_idea && ! $thread->isChild() ? ['idea' => ['rest' => IdeaData::rest($thread, $viewer), 'tickets' => (object) IdeaTicketTurn::states($thread), 'isLimited' => $thread->hasPublicRepoLimits(), 'builds' => ThreadIdeaBuildsData::for($thread, $viewer)]] : []),
            'isWithoutRepository' => $thread->isWorkspaceOnly() && ! $thread->repositories()->where('role', '!=', RepositoryRole::Primary)->exists(),
            'openLog' => (is_string($entryId) && ctype_digit($entryId) ? ThreadRunLogData::locate($thread, (int) $entryId) : null) ?? $this->openRun($request, $thread),
        ]);
    }

    /**
     * The run that checks with GitHub the pull request or branch the thread was asked to continue, while it works or
     * after it failed. Only a thread with no branch whose first task is still undispatched can be waiting on one.
     *
     * @return array<string, mixed>|null
     */
    private static function existingWorkRun(Thread $thread): ?array
    {
        $head = $thread->branch === null ? ThreadTasks::head($thread) : null;
        $run = $head?->status === TaskStatus::Pending && $head->dispatched_at === null ? ActionRuns::latest($thread, ResolveExistingWorkJob::KIND) : null;

        return $run === null || $run->status === 'done' ? null : ActionRunData::for($run);
    }

    /**
     * The web page's wider repository question and the card it makes; empty when the shared props already say it.
     *
     * @return array<string, mixed>
     */
    private static function repositoryQuestionProps(Thread $thread, Request $request, ?string $sharedCard): array
    {
        $question = ThreadCardsData::webRepositoryQuestion($thread, $request->user() ?? abort(401));

        if ($question === null) {
            return [];
        }

        return in_array($sharedCard, [null, 'repository_question'], true) ? ['repositoryQuestion' => $question, 'card' => 'repository_question'] : [];
    }

    /**
     * The GitHub checks of a thread that waits on or stopped at CI, and the card they make in place of the generic stop.
     *
     * @param  array{kind: string}|null  $stopped
     * @return array<string, mixed>
     */
    private static function ciChecksProps(Thread $thread, Request $request, ?string $sharedCard, ?array $stopped): array
    {
        if (! in_array($sharedCard, [null, 'stopped'], true) || ($stopped['kind'] ?? null) === 'cancelled') {
            return ['ciChecks' => null];
        }

        $ciChecks = ThreadCiChecks::for($thread, $request->user());

        // A read that found nothing to show (no runs, or everything passed) leaves the generic card.
        if ($ciChecks === null || ($ciChecks['state'] !== 'loading' && $ciChecks['data'] === null && $ciChecks['state'] !== 'unreachable')) {
            return ['ciChecks' => null];
        }

        return ['ciChecks' => $ciChecks, 'card' => 'ci_checks'];
    }

    /**
     * A `?run=` address opens the full log of that run of the thread, on its first step.
     *
     * @return array{runId: string, entryId: null}|null
     */
    private function openRun(Request $request, Thread $thread): ?array
    {
        $runId = $request->query('run');

        if ($thread->is_legacy || ! is_string($runId) || ! ctype_digit($runId) || ! TaskRun::query()->where('thread_id', $thread->id)->whereKey((int) $runId)->exists()) {
            return null;
        }

        return ['runId' => $runId, 'entryId' => null];
    }
}
