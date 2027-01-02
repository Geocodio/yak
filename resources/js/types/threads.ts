import type { SecretRequest, SharedSecret } from './threadSecrets';
import type { ThreadProject } from '@/types/projects';
import type { StepView } from '@/components/activity/types';
import type { Appearance, ModelFamily, PickerAccount } from '@/types/claudeAccounts';
import type { AttachmentData, QuestionData } from '@/types/tasks';
import type { ActionRun, Fetched } from '@/types/async';
import type { CoOwnerData, EarlyWarningData } from '@/types/coOwner';
import type { IdeaRest } from '@/types/ideas';
import type { PersonRef } from '@/types/people';
import type { KnownCiFix } from '@/threads/reviewStatus';
import type { ThreadAccessRequests } from '@/types/thread-share';
import type { ThreadAgentsData } from '@/types/thread-agents';
import type {
    AutomationCard,
    ChecklistItem,
    ClosedInfo,
    ConnectionRequest,
    OpenQuestion,
    PullRequestLink,
    Step,
    ThreadBoard,
    WaitingForPlace,
} from '@/types/redesign';
import type { ThreadReviews } from '@/types/reviews';
import type { PickedWork } from '@/types/existing-work';
import type { ThreadNoteSet } from '@/types/thread-notes';
import type { SlashCommandsData } from '@/components/threads/composer/slashCommands';
export type ThreadRepositoryData = {
    repo: string;
    role: 'primary' | 'changes' | 'context';
    setupStatus: 'pending' | 'cloning' | 'setup' | 'ready' | 'failed';
};

export type ThreadData = {
    id: string;
    name: string;
    title: string;
    repo: string;
    /** False until a repository is picked; the thread has no branch, sandbox or links before. */
    hasRepository: boolean;
    kind: 'root' | 'implement' | 'mockup' | 'research' | 'general';
    status: 'open' | 'closed';
    visibility: 'team' | 'private';
    branch: string | null;
    sandboxState: 'none' | 'starting' | 'running' | 'paused' | 'stopped' | 'destroying' | 'destroyed';
    runnerState: 'none' | 'starting' | 'idle' | 'busy' | 'stopping';
    ownerSide: 'yak' | 'device';
    blockedReason: string | null;
    parentThreadId: string | null;
    rootThreadId: string | null;
    lastActivityAt: string | null;
    repositories: ThreadRepositoryData[];
    pullRequestCount: number;
    isOwner: boolean;
    canShare: boolean;
    /** Yak started the thread and nobody owns it yet; absent on any other thread. */
    canClaim?: true;
    /** Who took on a thread that Yak started; absent while nobody did, and on a thread that a person started. */
    ownerName?: string;
    isStarred: boolean;
    /** Until when the person snoozed the thread; absent while it is not snoozed. */
    snoozedUntil?: string;
    sharedWithCount: number;
    startedOnDevice: boolean;
    /** When a second person first worked in the thread; null while one person has. */
    sharedWorkStartedAt: string | null;
    preview: ThreadPreviewData;
    /** The last diff has nothing for a pull request; absent when it has, or when there is no diff yet. */
    hasNothingToPublish?: true;
    /** A pull request asked for from this page: opening, held for a co-owner, or failed; null otherwise. */
    pullRequestOpening: { state: 'opening' | 'held' | 'failed'; error: string | null; at: string | null } | null;
};

export type ThreadPreviewState =
    | 'ready'
    | 'sandbox_asleep'
    | 'not_created'
    | 'not_started'
    | 'create_failed'
    | 'waking_sandbox'
    | 'starting_dev_server'
    | 'failing'
    | 'no_manifest'
    | 'invalid_manifest'
    | 'destroyed'
    | 'closed'
    | 'local_machine'
    | 'waiting_for_slot';

export type ThreadPreviewTarget = {
    threadId: string;
    title: string;
    kind: string;
    url: string | null;
    state: string;
    canRestore: boolean;
    /** The apps of this target's own sandbox, default first. */
    apps: ThreadPreviewApp[];
};

export type ThreadPreviewData = {
    state: ThreadPreviewState;
    url: string | null;
    host: string | null;
    repoLabel: string;
    canRestore: boolean;
    safariFallback: boolean;
    targets: ThreadPreviewTarget[];
    awakeCap: number;
    personAwakeCap: number;
    teleportCommand: string | null;
    port: number | null;
    coldStartCommand: string | null;
    apps: ThreadPreviewApp[];
    setup: ThreadPreviewSetup;
};

/** One app of the preview, default first; `url` is null when its hostname would not fit a DNS label. */
export type ThreadPreviewApp = {
    name: string;
    url: string | null;
    path: string;
    isDefault: boolean;
    /** The app's manifest has an `api` block: only then the panel offers the API view. */
    hasApi: boolean;
};

/** The latest request the Preview card made of Claude. */
export type ThreadPreviewSetup = {
    intent: 'add_preview_manifest' | 'fix_preview' | null;
    isRunning: boolean;
    endedWithoutManifest: boolean;
};

export type HeldEventData = {
    id: number;
    kind: string;
    title: string;
    summary: string;
    pullRequestUrl: string | null;
    createdAt: string;
    isTinted: boolean;
};

export type TeleportData = {
    state: 'none' | 'waiting' | 'teleporting' | 'on_device';
    ownerDevice: { id: number; name: string } | null;
    ownerName: string | null;
    since: string | null;
    viewerIsOwner: boolean;
    command: string;
    link: string;
    hasDevices: boolean;
    runningTurn: boolean;
    requestedRunningTurn: 'wait' | 'stop' | null;
    openTeleportState: string | null;
    failure: { code: string; message: string } | null;
    heldEvents: HeldEventData[];
    environmentNote: string | null;
    environmentSwitches: { from: string; to: string; at: string }[];
    environmentSwitch: { from: string; to: string; at: string } | null;
    accountName: string | null;
    continuedFromThreadId: string | null;
    continuedFromTitle: string | null;
    canTeleport: boolean;
};

/** An archived walkthrough version; mirrors `App\Http\Resources\ThreadWalkthroughData::earlier()`. */
export type EarlierWalkthrough = {
    number: number;
    /** The thread event the recording ended at; the card sits after the reply up to it. */
    anchorSequence: number | null;
    recordedAt: string | null;
    video: { url: string; thumbnailUrl: string | null; durationSeconds: number; width: number | null; height: number | null; chapters: { title: string; startSeconds: number }[] } | null;
    screenshots: { url: string; caption: string | null }[];
};

/** The latest walkthrough recording; mirrors `App\Http\Resources\ThreadWalkthroughData`. */
export type ThreadWalkthrough = {
    number: number;
    /** The number the recording in progress gets. */
    nextNumber: number;
    /** The thread event the recording ended at; the card sits after the reply up to it. */
    anchorSequence: number | null;
    recordedAt: string | null;
    /** Code changed after this recording was made. */
    isOutdated: boolean;
    isRecording: boolean;
    /** When the recording turn started; the row counts up from it. */
    recordingStartedAt: string | null;
    /** The checks of the recording in progress, then the filming; empty while none runs. */
    recordingSteps: Step[];
    /** A person chose screenshots without a video for the recording in progress. */
    isFilmingSkipped: boolean;
    /** The recording still checks the change, so the filming can be skipped. */
    canSkipFilming: boolean;
    isRendering: boolean;
    video: { url: string; thumbnailUrl: string | null; durationSeconds: number; width: number | null; height: number | null; chapters: { title: string; startSeconds: number }[] } | null;
    screenshots: { url: string; caption: string | null }[];
    isInPullRequest: boolean;
    canOpenPullRequest: boolean;
    isRenderFailed: boolean;
    renderError: string | null;
    canRetryRender: boolean;
};

/** A file Claude made for the person; mirrors `App\Http\Resources\ThreadSharedFilesData`. */
export type SharedFile = {
    id: string;
    name: string;
    kind: 'report' | 'image' | 'video' | 'csv' | 'pdf' | 'text' | 'file';
    sizeBytes: number;
    url: string;
    sharedWithTeam: boolean;
    /** The thread event the file's turn ended at; the card sits after the reply up to it. */
    anchorSequence: number | null;
    createdAt: string;
    /** When the latest later version was saved; null while the file is unchanged. */
    updatedAt: string | null;
    /** The first version whose bytes Yak keeps; null for a file not saved since Yak started keeping them. */
    keptFromVersion: number | null;
    /** Each later version of the file (the first is the card itself), oldest first. */
    versions: { version: number; anchorSequence: number | null; createdAt: string; sizeBytes: number; askedBy: PersonRef[] }[];
    /** Who asked for the latest version: its requester, then its steerers, then the authors of the notes it answered. Empty when nobody is marked. */
    askedBy: PersonRef[];
    /** Who asked for the first version, the one the card in the conversation shows. */
    firstAskedBy: PersonRef[];
    /** Only on a file of an idea; mirrors `App\Services\Threads\IdeaPages`. */
    page?: SharedFilePage;
};

/** What an idea's screen reads from a page: the title it gives itself, the four parts of "Where we are", and whether its file is gone. */
export type SharedFilePage = { title: string | null; parts: IdeaParts | null; isGone: boolean };

export type IdeaPoint = { text: string; url: string | null };

export type IdeaParts = Record<'decided' | 'open' | 'looked' | 'tested', IdeaPoint[]>;

/** One answer of Yak in a thread made from an old task; mirrors `App\Services\Threads\LegacyConversation`. */
export type LegacyAnswer = { runTaskId: string; html: string; at: string };

/** Status of a whole request; mirrors `App\Services\Threads\ThreadRequestStatus::for()`. */
export type ThreadRequestStatus = { key: 'working' | 'needs_you' | 'waiting_for_co_owner' | 'stopped' | 'done' | 'closed'; label: string; tone: 'info' | 'warn' | 'bad' | 'ok' | 'neutral' };

/** Request, progress and run details; mirrors `App\Http\Resources\ThreadRequestData`. */
export type ThreadRequest = {
    source: { key: string; label: string; reference: string | null; url: string | null };
    starter: { key: string; name: string; avatarUrl: string | null };
    responsibleName: string | null;
    status: ThreadRequestStatus;
};

export type ThreadProgress = { steps: { key: string; label: string; tooltip: string; state: 'done' | 'current' | 'failed' | 'upcoming' }[] };

export type ThreadRunDetails = {
    runCount: number;
    stepCount: number;
    attempts: string | null;
    durationSeconds: number;
    costUsd: number;
    apiSpendUsd: number;
    sessionId: string | null;
    startedAt: string | null;
    completedAt: string | null;
    errorLog: string | null;
    errorLogTruncated: boolean;
};

export type ThreadRecapItem = {
    kind: 'request' | 'comment' | (string & {});
    at: string;
    person: PersonRef | null;
    text: string;
    sequence: number;
};

export type ThreadRecap = {
    since: string | null;
    afterSequence: number | null;
    items: ThreadRecapItem[];
    hasEarlier: boolean;
};

export type ThreadRunSummary = { runId: string; afterSequence: number; durationSeconds: number; stepCount: number; isRetry: boolean; model: string | null; /** The run's turn has not ended. */ isActive: boolean; startedAt: string | null;
    /** Who asked for this run: the author of its first message. */
    requester: PersonRef | null;
    /** Others who steered the run, in order, without the requester. */
    steeredBy: PersonRef[];
    stoppedBy: PersonRef | null;
    /** True only for work that started once the thread was shared; the marks show only then. */
    showsAttribution: boolean;
    /** The thread's newest run, which may have no events yet and so not be listed. */
    isLatestRun: boolean;
};

/** `skipped`: a blocked step, closed when it was held; `ended`: closed by Stop, `/clear` or a new session. */
export type StepHoldAnswer = 'allow_once' | 'allow_similar' | 'dont_allow' | 'replied' | 'skipped' | 'ended';

/** A step Claude was stopped from taking until a person answers. Mirrors `App\Http\Resources\StepHoldData`. */
export type StepHold = {
    id: string;
    /** The tool call of the step; the hold sits under the reply that made it. */
    toolUseId: string;
    kind: 'held' | 'safety_check' | 'blocked';
    title: string;
    /** Exactly what is approved when the step is a shell command; null for any other tool, which has `inputs`. */
    command: string | null;
    /** Every input of a tool that is not a shell command, by name; empty when it takes none. */
    inputs: { label: string; value: string; isCode: boolean }[];
    reason: string | null;
    resultSaid: string | null;
    source: string | null;
    similarScope: string | null;
    answer: StepHoldAnswer | null;
    answeredBy: PersonRef | null;
    answeredAt: string | null;
    createdAt: string | null;
    canAnswer: boolean;
    /** Nobody may answer yet: the access of someone who can see the thread is still being read. */
    isCheckingAccess: boolean;
    answerers: PersonRef[];
    /** Who started a turn nobody typed, and the owner told about the hold; null when a person asked. */
    notified: { originLabel: string; ownerName: string | null } | null;
};

/** A kind of step a person allowed for the rest of the thread, in their words. Mirrors `App\Http\Resources\ThreadAllowanceData`. */
export type ThreadAllowance = {
    id: string;
    scope: string;
    by: PersonRef | null;
    at: string | null;
    /** The viewer may take it back: they may answer held steps. */
    canRemove: boolean;
};

/** An allowance that a new Claude session ended. */
export type EndedAllowance = Pick<ThreadAllowance, 'id' | 'scope' | 'by'>;

export type ThreadMilestone = {
    key: 'pushed' | 'ci_passed' | 'ci_failed' | 'pull_request_opened' | 'pull_request_held' | 'walkthrough_ready' | 'research_report' | 'conflicts_resolved' | 'pushing' | 'checks_running' | 'conflicts';
    label: string;
    tone: 'ok' | 'warn' | 'bad' | 'neutral' | 'running';
    url: string | null;
    /** The run that reached it; the task id for a thread made from an old task. */
    runId: string;
    /** The last thread event of that run; the row sits after it. */
    afterSequence: number;
};

/** The wait of a running turn while Claude's API does not answer; mirrors `App\Http\Resources\ThreadClaudeWaitData`. */
export type ThreadClaudeWait = { summary: string; retryAt: string };

/** Why a thread stopped; mirrors `App\Services\Tasks\TaskStopSummary`. `cancelled` is a cancelled head task. */
export type ThreadStopped = { kind: 'needs_you' | 'yak_retrying' | 'yak_stopped' | 'cancelled'; summary: string; detail: string | null; nextStep: string; isWaitingForSetup: boolean; isSandboxOutOfMemory: boolean; isRestartedForUpdate: boolean; stoppedAt: string | null };

/** One GitHub check of the head commit; mirrors `App\Services\Threads\ThreadCiChecks`. */
export type ThreadCiCheck = { name: string; status: 'failed' | 'running' | 'passed' | 'skipped'; url: string | null; startedAt: string | null; durationSeconds: number | null; title: string | null; alsoFailsOnDefaultBranch: boolean | null };

/** The checks a thread waits on or stopped at; mirrors `App\Services\Threads\ThreadCiChecks`. Web only. */
export type ThreadCiChecks = {
    state: 'running' | 'failed';
    pullRequestUrl: string | null;
    defaultBranch: string;
    counts: { failing: number; passed: number; skipped: number; running: number };
    checks: ThreadCiCheck[];
    sharedWithDefaultBranch: boolean;
    /** Set while Yak waits for the default branch to pass the shared failures before it updates the branch. */
    defaultBranchWait: { since: string; limitHours: number } | null;
    /** The fix in another thread that covers every failing check. */
    fix: KnownCiFix | null;
    diagnosis: { why: string; next: string } | null;
    canRerun: boolean;
    /** What a sync merges in: the base of the pull request, else the default branch. */
    baseBranch: string;
    /** How many commits of the base branch the branch misses; null when GitHub did not say or nothing failed. */
    behindBy: number | null;
    /** The base branch was just merged in, and CI did not start on the merge commit yet. */
    isSynced: boolean;
    /** The open pull request whose conflicts Yak can resolve. */
    conflictFix: { rowId: number; isUnderWay: boolean } | null;
};

/** What the viewer may do with the thread; mirrors `ThreadCardsData`. Every flag is false for a viewer who cannot drive the thread. */
export type ThreadActions = { canStop: boolean; canRetry: boolean; canCancel: boolean; canMove: boolean; moveTargets: string[]; canRequestReview: boolean; canRetryRender: boolean };

/** The question that gates a thread without a repository; mirrors `ThreadCardsData`. */
/** `otherOptions` are the active repositories Yak did not offer; the "Another repository" picker lists them. */
export type RepositoryQuestion = { prompt: string; options: string[]; otherOptions: string[]; selected: string | null; canAnswer: boolean };

/** One research report of a thread. */
export type ResearchReport = {
    title: string;
    summary: string | null;
    readingTime: string | null;
    figures: { label: string; value: string }[];
    /** The report's viewer page. */
    url: string;
    writtenAt: string;
    /** The run that wrote it; its card sits before that run's footer. */
    runId: string;
    /** The last thread event of that run. */
    afterSequence: number;
};

/** The newest research report of a thread and the ones before it, oldest first; mirrors `App\Http\Resources\ThreadResearchReportData`. */
export type ThreadResearchReport = ResearchReport & { earlier: ResearchReport[] };

/** Props of the `Threads/Show` page; mirrors `App\Http\Resources\ThreadPageData`. */
export type ThreadPageData = {
    /** The project of the thread; a page of an older release leaves it out. */
    project?: ThreadProject;
    accessRequests: ThreadAccessRequests | null;
    thread: ThreadData;
    canDrive: boolean;
    diffTotals: { additions: number; deletions: number; filesCount: number } | null;
    pullRequest: { number: number; url: string; state: 'open' | 'merged' | 'closed' } | null;
    brief: { text: string; kind: string; model: string | null; startedAt: string; branch: string | null } | null;
    teleport: TeleportData;
    publishWarning: boolean;
    /** Present only when the thread works in a public repo; mirrors `App\Http\Resources\PublicRepoLimitsData`. */
    publicRepoLimits?: { repo: string; activeConnections: string[]; hasHiddenConnections: boolean; connectionsOff?: { text: string; isSentryOn: boolean } | null; connectionsSwitch?: { turnedOnBy: string | null; isFromNextTurn: boolean; canPress: boolean } | null };
    walkthrough: ThreadWalkthrough | null;
    earlierWalkthroughs: EarlierWalkthrough[];
    researchReport: ThreadResearchReport | null;
    sharedFiles: SharedFile[];
    /** Present only when the thread works on an idea. */
    idea?: ThreadIdea;
    isLegacy: boolean;
    /** Yak's answers of a thread made from an old task, in time order; empty for other threads. */
    legacyAnswers: LegacyAnswer[];
    messages: ThreadMessage[];
    localTurnStints: LocalTurnsData[];
    composer: ThreadComposer;
    notice: ThreadNotice | null;
    capacity: ThreadCapacity | null;
    stackParent: { id: string; name: string; title: string } | null;
    /** The thread's held steps, oldest first. */
    holds: StepHold[];
    /** Set when the settings check stopped the thread; `canReset` for the people who may answer its held steps. A thread in its parent's sandbox names the parent, where the reset is. */
    settingsStop: SettingsStop | null;
    /** The allowances that count now, oldest first. */
    allowances: ThreadAllowance[];
    endedAllowances: EndedAllowance[];
    /** The open clarification of the head task, or null when nothing waits for answers. */
    question: { taskId: string; expiresAt: string | null; questions: QuestionData[] } | null;
    /** Catalog label of each model id and family alias. */
    modelLabels: Record<string, string>;
    request: ThreadRequest;
    /** The staged row, or null when the head task is finished or the thread is closed. */
    progress: ThreadProgress | null;
    runDetails: ThreadRunDetails;
    milestones: ThreadMilestone[];
    repositoryQuestion: RepositoryQuestion | null;
    earlyWarning: EarlyWarningData | null;
    coOwner: CoOwnerData | null;
    stopped: ThreadStopped | null;
    actions: ThreadActions;
    /** The one card to show above the composer; `question` is the question form inside the conversation. */
    card: 'question' | 'repository_question' | 'early_warning' | 'co_owner' | 'stopped' | 'ci_checks' | null;
    /** Web only: the GitHub checks behind the `ci_checks` card; null when the thread has none to show. */
    ciChecks: Fetched<ThreadCiChecks> | null;
    /** Web only: set while the turn waits because Claude's API does not answer. */
    claudeWait?: ThreadClaudeWait | null;
    /** Web only: the latest run of each action started on this thread, by kind. */
    actionRuns: Record<string, ActionRun>;
    /** Web only: the job that checks with GitHub the pull request or branch the thread continues, while it works or after it failed. */
    existingWorkRun?: ActionRun | null;
    /** Web only: the element id of each follow-up task's first message, by the task's public id, for old `#turn-<id>` links. */
    turnAnchors: Record<string, string>;
    /** Present only while the install setting for notes on the running app is on. */
    appNotes?: ThreadAppNotes;
    /** The stop card is the head task's own expired co-owner request; web only. */
    isExpiredCoOwnerStop: boolean;
    /** Web only: every message waiting for the next turn, from any channel, with what this viewer may do to each. */
    queuedMessages: ThreadQueuedMessage[];
    /** Web only: the queue above the composer, or null while no request waits. */
    queue: ThreadQueue | null;
    /** Web only: the runs of the thread, so each answer can offer its full log. */
    runs: ThreadRunSummary[];
    /** Web only: what happened since the viewer last left, or null. */
    recap: ThreadRecap | null;
    /** Web only: Claude's agents and workflows and the sub-threads, for the Agents panel. */
    agents: ThreadAgentsData;
    /** Web only: the slash commands the composer offers, Yak's own first. */
    slashCommands: SlashCommandsData;
    /** Web only: the plan board of a main thread, or null while it has no plan. */
    board: ThreadBoard | null;
    /** Web only: the steps the agent reports for its current work. */
    steps: Step[];
    /** Web only: what a person still has to look at before the work is done. */
    checklist: ChecklistItem[];
    /** Web only: questions at the end of a reply that nobody answered yet. */
    openQuestions: OpenQuestion[];
    /** Web only: the place in line while the thread waits for a sandbox, or null. */
    waitingForPlace: WaitingForPlace | null;
    /** Where the preparation of the latest message has got to, while it waits for its turn to start; null otherwise. */
    sendRun: ActionRun | null;
    /** Web only: why and when the thread closed, or null while it is open. */
    closedInfo: ClosedInfo | null;
    /** Web only: pull requests of this thread and its sub-threads that are not merged or closed; loaded when the close dialog opens. */
    openPullRequestCount?: number;
    /** Web only: sign-in and sensitive-connection cards. */
    connectionRequests: ConnectionRequest[];
    /** Web only: cards that ask a person for a key. */
    secretRequests: SecretRequest[];
    /** Web only: the keys the thread has now. */
    secrets: SharedSecret[];
    /** Web only: the automation this thread proposed, or null. */
    automationCard: AutomationCard | null;
    /** Web only: the sidebar tab that holds this thread, or null while the list stays as it is. */
    listTab: string | null;
    /** Web only: the event sequence the viewer had read before this visit; null for a first visit. */
    lastReadSequence: number | null;
    /** Web only: the pull requests of the main thread and all its sub-threads, in merge order. */
    familyPullRequests: PullRequestLink[];
    /** Web only: the review page of each pull request, by its GitHub URL. One that the person cannot open has none. */
    reviewPages: Record<string, string>;
    /** Web only: the review state of each pull request of the thread and its sub-threads, and the review events of the conversation. */
    reviews: ThreadReviews;
    /** Web only: the Linear tickets linked to the main thread and all its sub-threads. */
    familyLinearIssues: LinearIssueLinks;
    /** Web only: the linked ticket Yak holds for an answer, or null. */
    linearIssueCheck: LinearIssueCheck | null;
    /** Web only: what turns a ticket name in the text into a link; absent while Linear is not connected or its team keys are not known yet. */
    linearMentions?: LinearMentions;
    /** The last request failed, as the thread list says it; cancelled or held work only stopped. */
    hasFailed: boolean;
    isPausedForUpdate: boolean;
    /** Web only: true while the thread works in the workspace without a repository. */
    isWithoutRepository: boolean;
    /** Web only: the run and entry a `?log=` link names, or null. */
    openLog: { runId: string; entryId: number | null } | null;
};

/** One turn from the person's computer; mirrors the `Turn` shape of `App\Services\Teleport\LocalTurns`. */
export type LocalTurn = {
    id: number;
    at: string;
    text: string;
    html: string;
    items: ({ kind: 'text'; key: string; html: string; model: string | null } | { kind: 'tools'; key: string; steps: StepView[] })[];
};

/** The `localTurns` prop of `Threads/Show`: the fold summary and the newest turns. */
export type LocalTurnsData = {
    /** The teleport up that ended this stretch on the computer. */
    stintId: string;
    /** When the thread moved to the computer for this stretch; null for the stretch the thread began with. */
    movedAt: string | null;
    count: number;
    firstPromptText: string;
    startedAt: string;
    endedAt: string;
    hasMore: boolean;
    authorName: string;
    authorInitials: string;
    turns: LocalTurn[];
};

export type ThreadMessageVia = { key: string; label: string; reference: string | null; url: string | null };

export type ThreadQueuedMessage = {
    id: number;
    text: string;
    mode: 'steer' | 'queue';
    source: string;
    sourceLabel: string | null;
    authorName: string | null;
    sentAt: string;
    canSteer: boolean;
    canSwitch: boolean;
    canRemove: boolean;
    canEditText: boolean;
    /** Whether a person can hold it for a decision. */
    canRaise: boolean;
    attachments: AttachmentData[];
    /** Who wrote it; only once the thread has shared work. */
    author: PersonRef | null;
    /** 1-based place among the waiting requests; null for a steer. */
    position: number | null;
};

/** Mirrors ThreadQueueData. */
export type ThreadQueue = {
    state: 'working' | 'paused' | 'waiting';
    workingFor: { person: PersonRef | null; text: string } | null;
    hasAgentsRunning: boolean;
    pause: { reason: 'stopped' | 'failed' | 'blocked' | 'decision'; label: string; by: PersonRef | null; at: string | null; canResume: boolean } | null;
    /** A request waits, no turn runs and nothing pauses the queue: Resume starts it. */
    canResume: boolean;
    accountNote: string | null;
};

/** Claude's questions with every option and the ones the person picked; mirrors ThreadBuilder::answeredQuestions(). */
export type ThreadAnsweredQuestions = {
    questions: { header: string; question: string; options: { label: string; description: string | null; chosen: boolean }[]; other: string | null; skipped: boolean }[];
    note: string | null;
    /** The person handed the choice back to Claude. */
    leftToClaude: boolean;
    /** The person closed the questions without answering them. */
    cancelled: boolean;
};

/** A GitHub review shown the way GitHub shows it. */
export type ThreadReview = {
    reviewer: string | null;
    avatarUrl: string | null;
    /** `approved`, `changes_requested`, `commented`, or empty for loose PR comments. */
    state: string;
    summaryHtml: string;
    url: string | null;
    comments: { id: number | null; author: string | null; bodyHtml: string; file: string | null; line: number | null; diff: string[]; url: string | null }[];
};

/** Where a message from Slack, Linear, email or a GitHub issue came from, shown as a card around it. */
export type ThreadChannelCard = {
    channel: 'slack' | 'linear' | 'email' | 'github';
    url: string | null;
    /** `#channel` for Slack, the issue identifier for Linear, `#12` for a GitHub issue, the sender's address for email. */
    reference: string | null;
    /** The title of the Linear or GitHub issue, or the email's subject. */
    title: string | null;
    avatarUrl: string | null;
    /** Names the message mentions, highlighted in `bodyHtml`. */
    mentions: string[];
};

/** A sandbox memory notice in the conversation; mirrors `App\Http\Resources\ThreadMessagesData`. */
export type ThreadSandboxMemory = {
    kind: 'restarted' | 'raised' | 'warned';
    title: string;
    body: string;
    processes: { command: string; count: number; memory: string }[];
    footer: string;
};

export type ThreadMessage = {
    id: string;
    /** Set when the message came from Slack, Linear or email; shown as a card around its text. */
    channelCard?: ThreadChannelCard | null;
    /** Set when the message is a GitHub review; shown in place of its text. */
    review?: ThreadReview | null;
    /** Set when the message answers Claude's questions; shown as a card in place of its text. */
    answeredQuestions?: ThreadAnsweredQuestions | null;
    /** Set when the message is a set of notes pinned to the work; shown as a card of numbered notes. */
    noteSet?: ThreadNoteSet | null;
    /** Set when the row is a notice about the sandbox's memory rather than a message. */
    sandboxMemory?: ThreadSandboxMemory | null;
    /** Set when the message is a request that waited on a decision, or the pick or mix that settles one. */
    decision?: { id: number; role: 'request' | 'both' | 'pick' | 'mix' | 'withdrawn' } | null;
    uuid: string | null;
    text: string;
    authorName: string;
    authorInitials: string;
    /** Who wrote it, with a picture and a colour; null when nobody is known. */
    author?: PersonRef | null;
    /** Set on the first message of a separate thread: Yak wrote it for `author` in this other thread. The id and title are null when the viewer may not open that thread. */
    startedFrom?: { threadId: string | null; title: string | null };
    /** The channel the message came from; null for a dashboard message. */
    via: ThreadMessageVia | null;
    /** A follow-up that came from a channel. */
    isReply: boolean;
    isRetry: boolean;
    retryNumber: number | null;
    model: string | null;
    effort: string | null;
    state: 'pending' | 'read' | 'cancelled';
    canEditText: boolean;
    intent: 'add_preview_manifest' | 'fix_preview' | 'record_walkthrough' | 'record_walkthrough_and_open_pr' | 'address_review' | 'apply_review_fixes' | 'held_step' | 'allowed_list' | 'create_idea_ticket' | null;
    sendKey: string | null;
    mode: 'steer' | 'queue' | null;
    sentAt: string;
    readAfterSequence: number | null;
    attachmentIds: number[];
    bodyHtml: string;
    /** The request of an email thread read as an email; only on the first message, null for other channels. */
    email?: EmailRequest | null;
    attachments: AttachmentData[];
};

/** The note first, then the forwarded mail with its own header. Both bodies are escaped HTML with line breaks and lists. */
export type EmailRequest = {
    noteHtml: string;
    forwarded: { from: string | null; date: string | null; subject: string | null; bodyHtml: string } | null;
};

export type ThreadComposer = {
    state: 'idle' | 'working' | 'stopped' | 'disabled_closed' | 'legacy' | 'disabled_computer' | 'disabled_blocked' | 'readonly';
    model: string | null;
    effort: string | null;
    models: ModelFamily[];
    accountName: string | null;
    nextAttachmentNumber: number;
    /** The viewer's own unsent reply, kept on the server; empty when there is none. */
    draft: string;
    /** What the current session holds as of its latest assistant message; null until measured. */
    context: { tokens: number; input: number; cacheRead: number; cacheCreation: number } | null;
    /** When Claude Code compacts the session on its own, as the runner last read it; null until read. */
    autoCompact: { threshold: number | null; enabled: boolean; model: string | null } | null;
    /** Window size by model id and family alias, plus `default`. */
    contextWindows: Record<string, number> & { default: number };
    /** The turn running now: steps so far, its step limit (null when a person started it) and whether "Add steps" applies. Null otherwise. */
    turn: { steps: number; limit: number | null; canAddSteps: boolean; stepsToAdd: number; startedAt: string; isRunning: boolean } | null;
    /** The merge conflicts of the pull request and how far their fix is: `none` when nobody works on them. `since` is when the push began. */
    conflicts?: { rowId: number; number: number; base: string; state: 'none' | 'waiting' | 'fixing' | 'pushing'; since: string | null; canFix: boolean } | null;
    /** The end of the oldest turn whose changes still wait to be stored and pushed; null when all are. */
    savingSince?: string | null;
};

export type ThreadNoticeKind =
    | 'account_invalid'
    | 'account_expired'
    | 'usage_limit'
    | 'waiting_for_account'
    | 'waiting_for_sandbox'
    | 'waiting_for_repository'
    | 'repository_setup_failed'
    | 'repository_became_public'
    | 'credential_exposure'
    | 'restore_failed'
    | 'server_unreachable'
    | 'guard_turns'
    | 'guard_time'
    | 'restoring'
    | 'moved'
    | 'push_failed'
    | 'sandbox_deleted'
    | 'publish_held'
    | 'work_rescued';

export type ThreadWaiting = {
    position: number | null;
    turnsRunning: number;
    turnsLimit: number;
    accountName: string;
    /** The awake sandboxes, or the threads that run on the account. A thread the viewer cannot open has no id and no title. */
    slots: { state: 'running' | 'paused'; idleMinutes: number | null; isMine: boolean; isThis: boolean; isOfOwner: boolean; threadId: string | null; title: string | null; runningSeconds: number | null }[];
    ownSlotsUsed: number | null;
    ownSlotsCap: number | null;
    stoppableThreadId: string | null;
    awakeCap: number;
    /** Set when the thread's next sandbox may go to more than one server. */
    servers?: number;
    idleGraceMinutes: number;
    reason: 'person_share' | 'global_cap' | 'memory_floor' | null;
};

export type ThreadCapacity = {
    turns: { used: number; limit: number };
    sandboxes: { used: number; limit: number };
    share: { used: number; limit: number };
};

/** An account the viewer can move a thread to; mirrors `AccountOption` in App\Services\ClaudeAccounts\ThreadAccountSwitch. */
export type AccountOption = Appearance & {
    id: number;
    name: string;
    isShared: boolean;
    isCurrent: boolean;
    state: 'ready' | 'at_limit' | 'unusable';
    /** False for an API key, which has no 5-hour or weekly limit. */
    hasLimit: boolean;
    /** The share of each limit that is used, in percent; null while Yak has read none. */
    fiveHour: number | null;
    week: number | null;
    resetsAt: string | null;
};

export type AccountSwitch = { suggestedId: number | null; options: AccountOption[] };

export type ThreadNotice = {
    /** Set on an account problem when the viewer can move the thread to another account. */
    accountSwitch?: AccountSwitch;
    kind: ThreadNoticeKind;
    title: string;
    body: string;
    resetsAt: string | null;
    isOwnerOfAccount: boolean;
    canContinue: boolean;
    accountSettingsUrl: string | null;
    startOnOwnAccountUrl: string | null;
    repositoryUrl?: string | null;
    /** GitHub compare page of the rescue branch against the thread branch; set with `kind: 'work_rescued'`. */
    rescueCompareUrl?: string | null;
    /** The stopped task can be marked to continue once the repository's setup finishes; set on the repository setup notices. */
    canContinueAfterSetup?: boolean;
    /** The page of the setup run that failed, when the repository's setup failed. */
    failedSetupRunUrl?: string | null;
    /** The viewer's confirmation on this thread publishes the waiting commits; set with `kind: 'publish_held'`. */
    canPublish?: boolean;
    /** The server that gives no answer: when it answered last, and the last push of the thread's work. Set with `kind: 'server_unreachable'`. */
    server?: {
        name: string;
        lostAt: string;
        savedAt: string | null;
        /** The sandbox has work of a private thread that is nowhere else, so a rebuild needs a confirmation. */
        holdsOnlyCopy: boolean;
        /** The first name of the owner when only they may rebuild and the viewer is somebody else. */
        onlyOwner: string | null;
    };
    /** The repository a moved request continues in; null while it waits for one. Set with `kind: 'moved'`, and with `restore_failed` when the sandbox is the main thread's. */
    repo?: string | null;
    /** The branch of the main thread whose sandbox failed to rebuild; set beside `repo` on a research sub-thread. */
    branch?: string | null;
    threadId?: string | null;
    threadTitle?: string | null;
    waiting: ThreadWaiting | null;
    restoreSteps: {
        key: string;
        label: string;
        detail: string;
        status: 'pending' | 'running' | 'done' | 'failed';
        error: string | null;
        durationSeconds: number | null;
        outputTail: string[];
        exitCode: number | null;
    }[];
};

export type RepositorySetupState = 'pending' | 'running' | 'ready' | 'failed';

/** Props of the `Threads/New` page; mirrors `App\Http\Controllers\Threads\NewThreadController`. */
export type NewThreadPageData = {
    repos: { slug: string; /** Its name on GitHub, which can differ from the slug. */ fullName: string; name: string; setupStatus: RepositorySetupState; setupStep: string | null; setupFailure: string | null; isPublic: boolean; isVisibilityUnknown: boolean }[];
    picker: {
        accounts: PickerAccount[];
        defaultsByRepo: Record<string, { accountId: number | null; brokenDefaultAccountId: number | null; model: string | null; effort: string | null }>;
        models: ModelFamily[];
    };
    defaultRepo: string | null;
    /** Where the composer's Team / Only me switch starts: the person's setting. */
    defaultVisibility: ThreadData['visibility'];
    /** What the person picked when they last started a thread; the form starts there when no draft of its own is open. */
    lastPicks: { repo: string; repositories: StartRepository[] } | null;
    emailToYakAddress: string | null;
    /** The closed thread this one continues, or null. */
    follows?: { id: string; title: string; isPrivate: boolean } | null;
    /** A reviewed pull request to address, from `?address=owner/repo#N`, with the request filled in. */
    addressStart?: { work: PickedWork; text: string };
};

export type StartRepositoryRole = 'changes' | 'context';

/** An extra repository chosen in the start dialog; the primary is the form's `repo`. */
export type StartRepository = { repo: string; role: StartRepositoryRole };

/** What the Preview tab needs to offer notes on the running app; absent while the install setting is off. */
export type ThreadAppNotes = { policyRewrite: boolean; repositorySlug: string | null };

export type LinearIssueState = 'backlog' | 'unstarted' | 'started' | 'completed' | 'canceled' | 'triage';

export type LinearIssueLink = {
    rowId: number;
    identifier: string;
    title: string;
    url: string;
    stateName: string | null;
    stateType: LinearIssueState | null;
    assigneeName: string | null;
};

export type LinearIssueLinks = { canEdit: boolean; canCreate: boolean; issues: LinearIssueLink[] };

export type LinearIssueCheck = { rowId: number; identifier: string; stateName: string | null; assigneeName: string | null };

export type LinearIssueSearchResult = Pick<LinearIssueLink, 'identifier' | 'title' | 'url' | 'stateName' | 'stateType'>;

/** `ticket` is how the last try to make a ticket from the text ended; `isLimited` says that a public repository keeps Linear out. */
export type ThreadIdea = { rest: IdeaRest | null; /** Where the ticket of each request stands, by file name; no entry while nobody asked for one. */ tickets: Record<string, 'running' | 'missing' | 'linked'>; isLimited: boolean; builds: IdeaBuild[] };

/** A build that was started from an idea. `isOver`: it or its pull request closed without a merge, so its request can be built again. */
export type IdeaBuild = { key: string; /** Null when the viewer cannot open it. */ id: string | null; /** Null when it works in a repository the viewer cannot open. */ title: string | null; text: string; tone: string; /** The file it was started from, such as `build.md`. */ request: string | null; isOver: boolean };

/** What the New thread form needs to know of the idea whose text it opens with. */
export type IdeaStart = { id: string; request: string; /** The version of that file that the form opened with. */ version: number; isPrivate: boolean; files: SharedFile[] };

/** The answer of a Linear route: a remote read the page polls until it is `ready`. */
export type LinearAnswer<Data> = { state: 'loading' | 'ready' | 'refreshing' | 'unreachable'; data: Data | null; updatedAt: string | null; error: string | null };

/** `issueUrl` ends in a slash; the ticket's name follows it. */
export type LinearMentions = { issueUrl: string; teamKeys: string[] };

/** The hover card of a ticket named in the thread. */
export type LinearIssuePreview = {
    identifier: string;
    title: string;
    stateName: string | null;
    stateType: LinearIssueState | null;
    priorityLabel: string | null;
    assigneeName: string | null;
    estimate: number | null;
    labels: string[];
    excerpt: string;
    createdAt: string;
    updatedAt: string;
};

/** The card of a thread its settings check stopped, as `SettingsStopData` builds it. */
export type SettingsStop = {
    variant: 'self' | 'branch' | 'main';
    file: string;
    defaultBranch: string;
    at: string | null;
    /** False for a checkout that already differed from the default branch when the session started. */
    isChangedInSession: boolean;
    /** `label` names a step of another thread; a step of this thread is named from its entries. */
    changedByStep: { toolUseId: string; isInOtherThread: boolean; label: string | null } | null;
    changedInCommit: { sha: string; message: string; branch: string; url: string } | null;
    mainChangedIn: { prNumber: number | null; title: string; mergedAt: string | null } | null;
    diff: { type: 'add' | 'remove' | 'context' | 'gap'; text: string }[] | null;
    addedAllowRules: string[];
    /** The change holds more than allow rules, such as a hook. */
    changesMoreThanAllowRules: boolean;
    contentHash: string | null;
    canAccept: boolean;
    acceptBlockedReason: 'put_back' | 'turns_auto_mode_off' | 'turns_hooks_off' | 'too_large' | 'other_file' | 'unreadable' | 'baseline_unknown' | 'branch_commit' | 'main_changed' | null;
    canReset: boolean;
    /** This person's own right to answer is still being read. */
    isCheckingAccess: boolean;
    resetBlockedReason: 'branch_commit' | 'shared_sandbox' | null;
    ownerThread: { id: string; title: string; url: string } | null;
    answerers: PersonRef[];
};
