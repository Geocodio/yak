import { ConfirmDialog, Menu, cn, toast, type MenuItemSpec } from '@geocodio/console-ui';
import { Link, router, usePage } from '@inertiajs/react';
import { AlarmClock, AppWindowMac, ArrowLeft, Ban, Bot, Copy, Files, FolderInput, Hammer, Hand, Lightbulb, Link2, Monitor, SquareCheck, MessageSquare, MessageSquareCode, Moon, MoreHorizontal, MoveRight, PanelRight, Pencil, RotateCcw, Share2, Star, Trash2, UserPen, Video, X, XCircle, type LucideIcon } from 'lucide-react';
import { useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { ThreadProjectLine } from '@/components/projects/thread/ThreadProjectLine';
import { ThreadProjectMenu } from '@/components/projects/thread/ThreadProjectMenu';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { YakButton } from '@/ask/YakButton';
import { THREAD_GROUP, headerActions } from '@/commandPalette/threadPageActions';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { canOpenPanes } from '@/lib/phoneApp';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { StatusPill } from '@/components/threads/StatusPill';
import { threadStatus } from '@/threads/threadStatus';
import { headerPill, type HeaderPillInput } from '@/threads/phoneHeader';
import { useLiveProps } from '@/components/async/useLiveProps';
import { useThreadRuns } from '@/components/threads/actions/threadActionRuns';
import { countedLabel } from '@/components/threads/header/countedLabel';
import { HEADER_BUTTON } from '@/components/threads/header/headerButton';
import { LinearTicketsButton, LinearTicketsPopover, LinearTicketsSheet, useLinkRuns } from '@/components/threads/header/LinearTicketsButton';
import { PhonePullRequestRow } from '@/components/threads/header/PhonePullRequestRow';
import { hasOwnMenu, pullRequestFamily } from '@/components/threads/header/pullRequestFamily';
import { PullRequestsButton } from '@/components/threads/header/PullRequestsButton';
import { isPullRequestLive } from '@/lib/pullRequests';
import { readOnlyRepositories, shownRepository } from '@/threads/workspaceRepository';
import { ThreadHeaderMeta } from '@/components/threads/header/ThreadHeaderMeta';
import { ClaimButton, useClaimThread } from '@/components/threads/claim/ClaimButton';
import { ChangeOwnerDialog } from '@/components/threads/owner/ChangeOwnerDialog';
import { ShareThreadDialog } from '@/components/threads/share/ShareThreadDialog';
import { VisibilityBadge } from '@/components/threads/share/VisibilityBadge';
import { SnoozePopover, SnoozeSheet, SnoozedLine } from '@/components/threads/snooze/SnoozeMenu';
import { canTeleportThread, teleportLabel } from '@/components/threads/teleport/canTeleportThread';
import { OnComputerBadge } from '@/components/threads/teleport/OnComputerBadge';
import { breadcrumbParent } from '@/components/threads/header/breadcrumbParent';
import { refreshThreadList, toggleStar } from '@/lib/threadStar';
import { DELETE_THREAD_CONFIRM, closeThread, closeThreadConfirm, deleteThread } from '@/lib/threadLifecycle';
import { RUN_KIND, useRunFailure, useRunOutcome, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { ThreadLifecycleStrip } from '@/components/threads/actions/ThreadLifecycleStrip';
import { cancel, reopen, requestReview, show } from '@/routes/threads';
import { IdeaRequestDialog } from '@/components/ideas/screen/IdeaRequestDialog';
import { BuildDot, IdeaBuildsButton, UNSEEN_BUILD } from '@/components/ideas/screen/IdeaBuilds';
import { requestsOf, unbuiltRequests } from '@/components/ideas/screen/ideaScreen';
import { useBuildIdea } from '@/components/ideas/screen/useBuildIdea';
import { home, ideas } from '@/routes';
import { RestDialog } from '@/components/ideas/RestDialog';
import type { ClosedInfo } from '@/types/redesign';
import { update as updateTitle } from '@/routes/threads/title';
import { ThreadPresence } from '@/components/threads/people/ThreadPresence';
import { headerViews } from '@/threads/dock/headerViews';
import { ThreadDockToggles } from '@/threads/dock/ThreadDock';
import { PaneWindowMenu, openPaneWindow } from '@/threads/window/PaneWindowMenu';
import { PublicRepoHeaderBadge } from '@/threads/PublicRepoHeaderBadge';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';
import { HeldPullRequestButton, OpenPullRequestButton, PullRequestPill, ViewPullRequestButton, requestWalkthrough } from '@/threads/panels/changes/OpenPullRequestButton';
import { focusOf, viewsOf } from '@/threads/panels/review/reviewTab';
import type { Panel, PanelProps } from '@/threads/panels';
import { ALLOWED_GROUP_ID, AllowedSheet, allowedMenuItem, useAllowedInThread } from '@/components/threads/holds/AllowedInThread';
import type { PersonRef } from '@/types/people';
import type { SharedFile, ThreadIdea, ThreadPageData } from '@/types/threads';

type Props = {
    page: Pick<ThreadPageData, 'thread' | 'canDrive' | 'diffTotals' | 'pullRequest' | 'publishWarning' | 'walkthrough' | 'notice' | 'composer' | 'stackParent' | 'request' | 'actions' | 'coOwner' | 'stopped' | 'familyPullRequests' | 'reviews' | 'familyLinearIssues' | 'board' | 'openQuestions' | 'question' | 'hasFailed' | 'isPausedForUpdate' | 'teleport'>;
    dockPanels: Panel[];
    activeDock: Panel | null;
    diff: PanelProps['diff'];
    subThreadCount: number;
    isRailOpen: boolean;
    onSelectDock: (id: string | null) => void;
    onToggleRail: () => void;
    onOpenChanges: () => void;
    /** Opens the move-to-another-repository dialog. */
    onMove: () => void;
    /** Opens the dialog that moves the thread to the person's computer, or back to Yak. */
    onTeleport: () => void;
    /** The label of the progress step that failed, if any; it gives the phone's stopped pill its reason. */
    failedStepLabel?: string | null;
    /** The request waits for a worker, such as right after a retry. */
    isQueued?: boolean;
    /** What the thread itself asks the viewer next to its questions, such as "Sign in to Tracker". */
    ownRequest?: string | null;
    /** Who works with this sub-thread directly since somebody took it over. */
    takenOver?: string | null;
    /** A thread made from an old task shows as closed on a phone. */
    isLegacy?: boolean;
    /** The teammate this person follows, and what a click on a teammate's face does. */
    /** The page is the screen of an idea: no views, no pull requests and no rail, and the ways on from the idea in their place. */
    isIdea?: boolean;
    /** The idea has a page to show, so a ticket or a build can start from it. */
    hasIdeaPage?: boolean;
    following?: number | null;
    onFollow?: (person: PersonRef) => void;
};

function copyBranchName(branch: string): void {
    navigator.clipboard.writeText(branch).then(
        () => toast.success('Copied the branch name'),
        () => toast.error('Could not copy the branch name.'),
    );
}

function copyThreadLink(threadId: string): void {
    navigator.clipboard.writeText(new URL(show.url(threadId), window.location.origin).toString()).then(
        () => toast.success('Copied the thread link'),
        () => toast.error('Could not copy the thread link.'),
    );
}

const VIEW_ICONS: Record<string, LucideIcon> = { files: Files, agents: Bot, review: MessageSquare };

/** The ways on from an idea are quiet: none of them is what the person has to do next. */
const IDEA_BUTTON = 'inline-flex h-8 shrink-0 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-[8px] border border-hair bg-panel px-3 text-[13px] font-medium text-body transition-colors duration-150 hover:bg-panel-2 disabled:cursor-default disabled:opacity-60 motion-reduce:transition-none';

/** The thread page header: title and state, the line under it, the views, the pull requests, and the menu. A control stands here while it helps; the menu has the others. */
export function ThreadHeader({ page, dockPanels, activeDock, diff, subThreadCount, isRailOpen, onSelectDock, onToggleRail, onOpenChanges, onMove, onTeleport, failedStepLabel = null, isQueued = false, ownRequest = null, takenOver = null, isLegacy = false, isIdea = false, hasIdeaPage = false, following = null, onFollow }: Props) {
    const { thread, canDrive, diffTotals, pullRequest, publishWarning, walkthrough, notice, composer, stackParent, request, actions: threadActions, coOwner, stopped, familyPullRequests, reviews, familyLinearIssues, board, openQuestions, question } = page;
    const hasPendingLinearRun = Object.entries(useThreadRuns()).some(([kind, run]) => run.status === 'pending' && kind.startsWith('linear-issue.'));
    useLiveProps({ channel: null, props: ['actionRuns', 'familyLinearIssues', 'linearIssueCheck'], isWaiting: hasPendingLinearRun });
    const hasLinearIssues = familyLinearIssues.issues.length > 0;
    const hasLinkRun = useLinkRuns().length > 0;
    const hasLinearTickets = familyLinearIssues.issues.length > 0 || familyLinearIssues.canEdit;
    const isPublicRepo = usePublicRepoLimits() !== undefined;
    const parent = breadcrumbParent(thread, stackParent);
    const { withoutPullRequest, isFamily: hasPullRequestFamily, only: onlyPullRequest, threadIdOf } = pullRequestFamily({ isSubThread: parent !== null, familyPullRequests, pullRequest, rows: board?.rows ?? [] });
    const reviewOf = (url: string) => reviews?.pullRequests.find((review) => review.pullRequest.url === url) ?? null;
    const familyReview = focusOf(viewsOf(reviews).filter((view) => familyPullRequests.some((link) => link.url === view.review.pullRequest.url && isPullRequestLive(link))))?.status ?? null;
    // The page knows how many files changed before the diff is loaded.
    const changes = diff ?? diffTotals;
    const { tabs, others } = headerViews(dockPanels, { openId: activeDock?.id ?? null, changedFiles: changes?.filesCount ?? 0, reviews: reviews?.pullRequests.map(({ status }) => status.key) ?? [] });
    const repositories = [...new Set([shownRepository(thread), ...(board?.rows.map((row) => row.repo) ?? [])])].filter((repo): repo is string => repo !== null && repo !== 'unknown');
    const [isSharing, setIsSharing] = useState(false);
    const [isChangingOwner, setIsChangingOwner] = useState(false);
    const [isLinkingTicket, setIsLinkingTicket] = useState(false);
    const allowed = useAllowedInThread();
    const [isAllowedOpen, setIsAllowedOpen] = useState(false);
    // On a wide screen the list sits in the Overview rail, which opens if it is shut; a narrower one opens it as a sheet.
    const showAllowed = () => {
        if (!isDesktop || isIdea) {
            setIsAllowedOpen(true);

            return;
        }

        if (!isRailOpen) {
            onToggleRail();
        }

        window.setTimeout(() => {
            const heading = document.getElementById(ALLOWED_GROUP_ID);
            heading?.scrollIntoView({ block: 'nearest', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            heading?.focus({ preventScroll: true });
        }, 60);
    };
    const [confirming, setConfirming] = useState<'close' | 'delete' | 'cancel' | 'requestReview' | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const reviewRun = useThreadRun(RUN_KIND.requestReview);
    const isReviewing = reviewRun?.status === 'pending';
    useRunOutcome(reviewRun, (run) => toast.success(String(run.result?.sentence ?? 'Check requested.')));
    useRunFailure(reviewRun, (run) => toast.error('Could not start a check', { description: run.message ?? 'Try again in a moment.' }));
    const [isRenaming, setIsRenaming] = useState(false);
    const [draftTitle, setDraftTitle] = useState('');
    const [titleError, setTitleError] = useState<string | null>(null);
    const titleInput = useRef<HTMLInputElement>(null);
    const isRenameSettled = useRef(false);
    const isDesktop = useMediaQuery('(min-width: 900px)');
    // An unfolded phone on its side: the title needs the room, so Claim stays in the menu.
    const isSnug = !useMediaQuery('(min-width: 1024px)') && isDesktop;
    const isOpen = thread.status === 'open';
    const claim = useClaimThread(thread.id);
    const canClaim = thread.canClaim === true && isOpen && thread.parentThreadId === null;
    const canStar = thread.parentThreadId === null;
    // An idea has its own rest, and a thread without an owner is claimed first.
    const canSnooze = canStar && isOpen && !isIdea && thread.canClaim !== true;
    // A snooze that ended while the page was open says nothing any more.
    const snoozedUntil = thread.snoozedUntil !== undefined && Date.parse(thread.snoozedUntil) > Date.now() ? thread.snoozedUntil : null;
    const [isSnoozing, setIsSnoozing] = useState(false);
    /** What a choice in the menu opens on a wide screen stands under the button of the menu. */
    const menuButton = useRef<HTMLSpanElement>(null);
    // A thread on the person's computer cannot push or open a pull request from Yak. Only the owner publishes a private thread.
    // A thread that only reads has nothing of its own to publish, but the main thread's click also publishes its sub-threads.
    const hasNothingToPublish = readOnlyRepositories(thread).length > 0 && subThreadCount === 0;
    const canOpenPullRequest = !hasNothingToPublish && canDrive && isOpen && pullRequest === null && diffTotals !== null && composer.state !== 'disabled_computer' && (!publishWarning || thread.isOwner);
    const showOpenPullRequest = isDesktop && canOpenPullRequest;
    const isHeldForCoOwner = pullRequest === null && (coOwner?.status === 'pending' || thread.pullRequestOpening?.state === 'held');
    const actions = useMemo(
        () =>
            headerActions({
                threadId: thread.id,
                parentThreadId: thread.parentThreadId,
                isOwner: thread.canShare,
                visibility: thread.visibility,
                canOpenPullRequest,
                pullRequestOpeningState: thread.pullRequestOpening?.state,
                hasNothingToPublish: thread.hasNothingToPublish === true,
                publishWarning,
                isPublicRepo,
                openShareDialog: () => setIsSharing(true),
                canStar,
                isStarred: thread.isStarred,
                canSnooze,
                snoozedUntil,
                canClose: canDrive && isOpen,
                canDelete: canDrive,
                subThreadCount,
            }),
        [thread.id, thread.parentThreadId, thread.canShare, thread.visibility, canOpenPullRequest, thread.pullRequestOpening?.state, thread.hasNothingToPublish, publishWarning, isPublicRepo, canStar, thread.isStarred, canSnooze, snoozedUntil, canDrive, isOpen, subThreadCount],
    );
    const pillInput: HeaderPillInput = {
        noticeStatus: threadStatus(notice, 'idle'),
        isClosed: !isOpen,
        isLegacy,
        // A question for somebody else waits for that person, as the board and the sidebar say.
        questionCount: openQuestions.filter(({ forName }) => forName === null).length + (question === null ? 0 : 1),
        asksPerson: openQuestions.find(({ forName }) => forName !== null)?.forName,
        ownRequest,
        isHeldForCoOwner,
        isWorking: composer.state === 'working' || isQueued,
        rows: board?.rows,
        isWaitingForStart: board?.isWaitingForStart,
        familyPullRequests: familyPullRequests.length > 0 || pullRequest === null ? familyPullRequests : [pullRequest],
        // A failure without a stored reason has no card, so only the state of the request tells it.
        isStopped: stopped === null ? request.status.key === 'stopped' : stopped.kind === 'yak_stopped',
        hasFailed: page.hasFailed,
        isPausedForUpdate: page.isPausedForUpdate,
        failedStepLabel: null,
    };
    const pill = headerPill(pillInput);
    const isLongPill = (pill?.label.length ?? 0) > 12;
    useCommandPaletteActions(THREAD_GROUP, actions);

    const startRenaming = () => {
        isRenameSettled.current = false;
        setDraftTitle(thread.title);
        setTitleError(null);
        setIsRenaming(true);
    };
    const stopRenaming = () => {
        isRenameSettled.current = true;
        setIsRenaming(false);
        setTitleError(null);
    };
    const saveTitle = () => {
        if (isRenameSettled.current) {
            return;
        }
        const title = draftTitle.trim();
        if (title === '') {
            setTitleError("Title can't be empty");
            return;
        }
        if (title === thread.title) {
            stopRenaming();
            return;
        }
        // Settled while the request runs, so a blur after Enter does not send a second save.
        isRenameSettled.current = true;
        router.patch(updateTitle.url(thread.id), { title }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => { stopRenaming(); refreshThreadList(); },
            onError: (errors) => { isRenameSettled.current = false; setTitleError(errors.title ?? 'Could not rename the thread.'); },
        });
    };
    const focusTitle = () => {
        titleInput.current?.focus();
        titleInput.current?.select();
    };
    // At once: a later focus would pull a person who already types in another field back to the title.
    const renameFromTitle = () => {
        flushSync(startRenaming);
        focusTitle();
    };
    // The overflow menu hands focus back to its trigger as it closes, so the input claims focus after that.
    const renameFromMenu = () => {
        startRenaming();
        window.setTimeout(focusTitle, 50);
    };

    const { openPullRequestCount = 0, closedInfo = null, idea, sharedFiles, hasAsk = false } = usePage<{ hasAsk?: true; openPullRequestCount?: number; closedInfo?: ClosedInfo | null; idea?: ThreadIdea; sharedFiles: SharedFile[] }>().props;
    const [ideaGoal, setIdeaGoal] = useState<'ticket' | 'build' | null>(null);
    const { build, isPending: isOpeningBuild } = useBuildIdea(() => setIdeaGoal('build'));
    const canUseIdea = isIdea && hasIdeaPage && canDrive && isOpen;
    const builds = idea?.builds ?? [];
    const requests = requestsOf(sharedFiles);
    const isAllBuilt = requests.length > 0 && unbuiltRequests(requests, builds).length === 0;
    const [isPickingRest, setIsPickingRest] = useState(false);
    const closeConfirm = closeThreadConfirm(subThreadCount, openPullRequestCount);
    // The count is not part of the page load; it comes when the person asks to close.
    const askToClose = () => {
        setConfirming('close');
        router.reload({ only: ['openPullRequestCount'] });
    };
    const isRecording = walkthrough?.isRecording ?? false;
    const project = useThreadProjectData();
    const canPickProject = project?.canMove === true && !isIdea;
    const [isPickingProject, setIsPickingProject] = useState(false);
    const menuGroups: MenuItemSpec[][] = [
        [
            ...(isIdea && !isDesktop ? builds.map(({ key, id, title, text, tone }) => ({ key: `idea-build-${key}`, label: countedLabel(title ?? UNSEEN_BUILD, text), icon: <BuildDot tone={tone} />, disabled: id === null, onSelect: () => id !== null && router.visit(show.url(id)), testId: `thread-menu-idea-build-${key}` })) : []),
            ...(canUseIdea && !isDesktop ? [
                { key: 'idea-ticket', label: 'Linear ticket', icon: <SquareCheck size={14} />, onSelect: () => setIdeaGoal('ticket'), testId: 'thread-menu-idea-ticket' },
                { key: 'idea-build', label: isAllBuilt ? 'Build again' : 'Build it', icon: <Hammer size={14} />, onSelect: build, testId: 'thread-menu-idea-build' },
            ] : []),
            // A phone has a tab for each view, and an idea opens what else there is from its talk.
            ...(isDesktop && !isIdea ? others.map((view) => {
                const Icon = VIEW_ICONS[view.id];

                return { key: `view-${view.id}`, label: countedLabel(view.label, view.badge && <view.badge thread={thread} diff={changes} />), icon: Icon && <Icon size={14} />, onSelect: () => onSelectDock(view.id), testId: `thread-menu-view-${view.id}` };
            }) : []),
        ],
        [
            ...(canStar ? [{ key: 'star', label: thread.isStarred ? 'Remove star' : 'Star thread', icon: <Star size={14} className={cn(thread.isStarred && 'fill-warn text-warn')} />, onSelect: () => toggleStar(thread.id), testId: 'thread-menu-star' }] : []),
            ...(canSnooze ? [{ key: 'snooze', label: snoozedUntil === null ? 'Snooze' : 'Change snooze', icon: <AlarmClock size={14} />, onSelect: () => setIsSnoozing(true), testId: 'thread-menu-snooze' }] : []),
            ...(canDrive ? [{ key: 'rename', label: 'Rename', icon: <Pencil size={14} />, onSelect: renameFromMenu, testId: 'thread-menu-rename' }] : []),
            ...(canClaim && (!isDesktop || isSnug) ? [{ key: 'claim', label: claim.hasFailed ? 'Could not claim. Try again' : 'Claim thread', icon: <Hand size={14} />, disabled: claim.isClaiming, onSelect: claim.claim, testId: 'thread-menu-claim' }] : []),
            ...(thread.canShare && !isDesktop ? [{ key: 'share', label: 'Share', icon: <Share2 size={14} />, onSelect: () => setIsSharing(true), testId: 'thread-menu-share' }] : []),
            ...(thread.canShare && thread.canAssignOwner !== false && thread.parentThreadId === null ? [{ key: 'owner', label: 'Change owner', icon: <UserPen size={14} />, onSelect: () => setIsChangingOwner(true), testId: 'thread-menu-owner' }] : []),
            ...(hasLinearTickets && (isIdea || !hasLinearIssues) ? [{ key: 'linear', label: hasLinearIssues ? 'Linked tickets' : 'Link a Linear ticket', icon: <SquareCheck size={14} />, onSelect: () => setIsLinkingTicket(true), testId: 'thread-menu-linear' }] : []),
        ],
        [
            { key: 'copy-link', label: 'Copy thread link', icon: <Link2 size={14} />, onSelect: () => copyThreadLink(thread.id), testId: 'thread-menu-copy-link' },
            ...(thread.branch !== null ? [{ key: 'copy-branch', label: 'Copy branch name', icon: <Copy size={14} />, onSelect: () => copyBranchName(thread.branch as string), testId: 'thread-menu-copy-branch' }] : []),
            // For a keyboard and VoiceOver, which cannot hold a button, and for the narrow page without those buttons.
            ...(!isIdea && canOpenPanes() ? [{ key: 'pane-window', label: 'Open in its own window', icon: <AppWindowMac size={14} />, submenu: [{ id: 'overview', label: 'Overview' }, ...dockPanels].map(({ id, label }) => ({ key: id, label, onSelect: () => openPaneWindow(thread.id, id), testId: `thread-menu-pane-window-${id}` })), testId: 'thread-menu-pane-window' }] : []),
        ],
        [
            ...(allowed.isShown ? [allowedMenuItem(allowed.allowances.length, showAllowed)] : []),
            ...(canDrive && isOpen && hasPullRequestFamily && pullRequest !== null ? [{ key: 'record', label: isRecording ? 'Recording walkthrough' : 'Record walkthrough', icon: <Video size={14} />, disabled: isRecording || thread.runnerState === 'busy', onSelect: () => requestWalkthrough(thread.id, 'record_walkthrough', false), testId: 'record-walkthrough' }] : []),
            ...(idea !== undefined && canDrive && !(isIdea && isDesktop) ? [{ key: 'rest', label: 'Let it rest', icon: <Moon size={14} />, onSelect: () => setIsPickingRest(true), testId: 'thread-menu-rest' }] : []),
            ...(threadActions.canRequestReview ? [{ key: 'request-review', label: 'Ask Yak to check', icon: <MessageSquareCode size={14} />, onSelect: () => setConfirming('requestReview'), testId: 'thread-menu-request-review' }] : []),
            ...(canPickProject ? [{ key: 'project', label: project?.current == null ? 'Add to a project' : 'Move to another project', icon: <FolderInput size={14} />, onSelect: () => setIsPickingProject(true), testId: 'thread-menu-project' }] : []),
            ...(!isIdea && canTeleportThread(page.teleport) ? [{ key: 'teleport', label: teleportLabel(page.teleport), icon: <Monitor size={14} />, onSelect: onTeleport, testId: 'thread-menu-teleport' }] : []),
            ...(threadActions.canMove ? [{ key: 'move', label: 'Move to another repository', icon: <MoveRight size={14} />, onSelect: onMove, testId: 'thread-menu-move' }] : []),
            ...(threadActions.canCancel ? [{ key: 'cancel', label: 'Cancel', icon: <Ban size={14} />, danger: true, onSelect: () => setConfirming('cancel'), testId: 'thread-menu-cancel' }] : []),
        ],
        [
            ...(closedInfo?.canReopen === true ? [{ key: 'reopen', label: 'Open again', icon: <RotateCcw size={14} />, onSelect: () => router.post(reopen.url(thread.id), {}, { preserveScroll: true }), testId: 'thread-menu-reopen' }] : []),
            ...(canDrive && isOpen ? [{ key: 'close', label: 'Close thread', icon: <XCircle size={14} />, onSelect: askToClose, testId: 'thread-menu-close' }] : []),
            ...(canDrive ? [{ key: 'delete', label: 'Delete thread', icon: <Trash2 size={14} />, danger: true, onSelect: () => setConfirming('delete'), testId: 'thread-menu-delete' }] : []),
        ],
    ];
    const menuItems = menuGroups.filter((group) => group.length > 0).flatMap((group, index) => group.map((item, place) => ({ ...item, dividerAbove: index > 0 && place === 0 })));

    const confirmClose = () => {
        setConfirming(null);
        closeThread(thread.id, thread.parentThreadId);
    };
    const runConfirmed = (url: string) => {
        setIsBusy(true);
        router.post(url, {}, { preserveScroll: true, onFinish: () => { setIsBusy(false); setConfirming(null); } });
    };
    const confirmDelete = () => {
        setConfirming(null);
        deleteThread(thread.id);
    };

    return (
        <header className="@container shrink-0 border-b border-hair bg-app px-4 py-2.5 sm:px-5" data-testid="thread-header">
            {/* On a phone the title starts on the text column of the messages. From `lg` the buttons wrap to a row of their own where they would leave the title less than 10rem, or 20rem where the pill and who can see the thread stand beside it. A header below 38rem has no room for all buttons on one row, so the menu, Overview and close stand beside the title there. */}
            <div className="flex items-center gap-x-3 gap-y-2 max-sm:gap-2 max-sm:pl-1 lg:flex-wrap">
                <div className="min-w-0 flex-1 lg:grow-[999] lg:basis-40 lg:@max-[38rem]:-order-2 lg:@max-[38rem]:basis-[calc(100%-8rem)] lg:@min-[50rem]:basis-80">
                    {/* A phone on its side has no height for a line of its own for the project. */}
                    <div className="sm:[@media(max-height:500px)]:flex sm:[@media(max-height:500px)]:items-center sm:[@media(max-height:500px)]:gap-2">
                        {!isIdea && <ThreadProjectLine threadId={thread.id} title={thread.title} />}
                        <div className="flex min-w-0 flex-1 items-center gap-2">
                            {isIdea && (
                                <Link href={ideas.url()} aria-label="Back to Ideas" className="-ml-1.5 inline-flex h-8 shrink-0 items-center gap-1 rounded-control px-1.5 text-[13px] text-muted hover:bg-panel-2 hover:text-body max-lg:h-10" data-testid="idea-back">
                                    <ArrowLeft size={15} aria-hidden />
                                    <span className="max-sm:hidden">Ideas</span>
                                </Link>
                            )}
                            <h1 className={cn('m-0 min-w-0 truncate text-[15px] leading-6 font-semibold text-body', isRenaming && 'flex-1')} data-testid="thread-title">
                                {isRenaming ? (
                                    <input
                                        ref={titleInput}
                                        value={draftTitle}
                                        maxLength={120}
                                        aria-label="Thread title"
                                        aria-invalid={titleError !== null}
                                        data-testid="thread-title-input"
                                        onChange={(event) => { setDraftTitle(event.target.value); setTitleError(null); }}
                                        onBlur={saveTitle}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                event.preventDefault();
                                                saveTitle();
                                            } else if (event.key === 'Escape') {
                                                stopRenaming();
                                            }
                                        }}
                                        className="w-full rounded-control border border-hair bg-panel px-1.5 text-[15px] font-semibold text-body outline-none focus:border-brand aria-invalid:border-fail"
                                    />
                                ) : canDrive ? (
                                    <button
                                        type="button"
                                        title={`${thread.title}. Click to rename`}
                                        data-testid="thread-title-edit"
                                        onClick={renameFromTitle}
                                        className="-mx-1 max-w-[calc(100%+0.5rem)] cursor-text truncate rounded-control px-1 text-left align-top font-semibold hover:bg-panel-2"
                                    >
                                        {thread.title}
                                    </button>
                                ) : (
                                    <span title={thread.title}>{thread.title}</span>
                                )}
                            </h1>
                            {isIdea && <span className="inline-flex shrink-0 items-center gap-1 rounded-pill bg-panel-2 px-2 py-0.5 text-[11px] font-medium text-muted" data-testid="idea-badge"><Lightbulb size={11} aria-hidden />Idea</span>}
                            <OnComputerBadge teleport={page.teleport} />
                            {/* Where the header is narrow the pill and who can see the thread go to the line below, a long pill sooner, so the title keeps its room. */}
                            <StatusPill status={pill} className={cn('max-sm:hidden', isLongPill ? 'lg:@max-[70rem]:hidden' : 'lg:@max-[50rem]:hidden')} />
                            <StatusPill status={headerPill({ ...pillInput, isWaitingForRepository: !thread.hasRepository, failedStepLabel })} className="ml-auto sm:hidden" testId="thread-phone-pill" />
                            {!isIdea && <VisibilityBadge thread={thread} onShare={() => setIsSharing(true)} className="max-sm:hidden lg:@max-[50rem]:hidden" />}
                        </div>
                    </div>
                    {titleError !== null && <p className="mt-0.5 text-[12px] text-fail" role="alert" data-testid="thread-title-error">{titleError}</p>}
                    {/* Below desktop width the header is one line: the repository, source and diff live in Overview and Files. A sub-thread keeps the way to its parent, and a public repo its badge. */}
                    {(parent !== null || isPublicRepo) && (
                        <div className="mt-0.5 flex min-w-0 items-center gap-3 overflow-hidden text-[12.5px] whitespace-nowrap text-muted lg:hidden" data-testid="thread-header-phone-meta">
                            {parent !== null && <span className="min-w-0 truncate">{takenOver !== null && `${takenOver}. `}Part of <Link href={show.url(parent.id)} className="text-muted underline-offset-2 hover:underline">{parent.title}</Link></span>}
                            {isPublicRepo && <PublicRepoHeaderBadge />}
                        </div>
                    )}
                    <div className="flex min-w-0 items-center gap-2.5 max-lg:hidden lg:@max-[50rem]:overflow-hidden">
                        <StatusPill status={pill} className={cn('mt-0.5 hidden max-w-full', isLongPill ? 'lg:@max-[70rem]:block' : 'lg:@max-[50rem]:block')} testId="thread-status-pill-below" />
                        {!isIdea && <VisibilityBadge thread={thread} onShare={() => setIsSharing(true)} className="-mx-1 hidden min-w-0 shrink lg:@max-[50rem]:inline-flex" testId="visibility-badge-below" />}
                        {!isIdea && <ThreadHeaderMeta isPublicRepo={isPublicRepo} thread={thread} diffTotals={diffTotals} request={request} parent={parent} takenOver={takenOver} repositories={repositories} isShort={isLongPill} onOpenChanges={onOpenChanges} />}
                        {isIdea && isPublicRepo && <PublicRepoHeaderBadge />}
                    </div>
                </div>

                <div className="flex shrink-0 items-center gap-2 lg:shrink lg:grow lg:flex-wrap lg:@max-[38rem]:contents">
                    <span className="shrink-0 empty:hidden max-sm:hidden">
                        <ThreadPresence thread={thread} following={following} onFollow={onFollow} />
                    </span>

                    {!isIdea && <ThreadDockToggles thread={thread} panels={tabs} active={activeDock} changes={changes} onSelect={onSelectDock} />}

                    {!isIdea && (hasLinearIssues || (isDesktop && hasLinkRun)) && <LinearTicketsButton data={familyLinearIssues} threadId={thread.id} className="max-sm:hidden" />}
                    {!isIdea && isDesktop && hasPullRequestFamily && <PullRequestsButton pullRequests={familyPullRequests} threadIdOf={threadIdOf} withoutPullRequest={withoutPullRequest} review={familyReview} address={reviews?.address} />}

                    {isIdea ? null : isDesktop && pullRequest !== null && !hasPullRequestFamily ? (
                        // Anyone needs the way to the review page, so only a closed pull request leads straight to GitHub.
                        pullRequest.state !== 'closed' || hasOwnMenu({ canDrive, isThreadOpen: isOpen, pullRequest }) ? (
                            <ViewPullRequestButton thread={thread} pullRequest={pullRequest} review={reviewOf(pullRequest.url)} isRecording={isRecording} canRecord={canDrive && isOpen} />
                        ) : (
                            <PullRequestPill pullRequest={pullRequest} review={reviewOf(pullRequest.url)} className="rounded-[8px]" />
                        )
                    ) : isDesktop && isHeldForCoOwner ? (
                        <HeldPullRequestButton />
                    ) : (
                        showOpenPullRequest && (
                            <span className="inline-flex shrink-0" data-testid="thread-header-open-pr">
                                <OpenPullRequestButton thread={thread} publishWarning={publishWarning} isRecording={isRecording} />
                            </span>
                        )
                    )}

                    <div className="ml-auto flex shrink-0 items-center gap-1 lg:@max-[38rem]:-order-1">
                        {canClaim && isDesktop && !isSnug && <ClaimButton claim={claim} title={thread.title} testId="thread-claim" className="h-8 rounded-[8px] px-3 text-[13px]" />}
                        {isIdea && isDesktop && <VisibilityBadge thread={thread} onShare={() => setIsSharing(true)} />}
                        {isIdea && isDesktop && canDrive && <button type="button" onClick={() => setIsPickingRest(true)} className={IDEA_BUTTON} data-testid="idea-rest"><Moon size={13} className="text-muted" aria-hidden />Let it rest</button>}
                        {canUseIdea && isDesktop && (
                            <button type="button" onClick={() => setIdeaGoal('ticket')} className={IDEA_BUTTON} data-testid="idea-ticket"><SquareCheck size={13} className="text-muted" aria-hidden />Linear ticket</button>
                        )}
                        {isIdea && isDesktop && builds.length > 0 && <IdeaBuildsButton builds={builds} onBuildAgain={canUseIdea && isAllBuilt ? build : undefined} className={IDEA_BUTTON} />}
                        {canUseIdea && isDesktop && !isAllBuilt && (
                            <button type="button" onClick={build} disabled={isOpeningBuild} aria-busy={isOpeningBuild || undefined} className={IDEA_BUTTON} data-testid="idea-build"><Hammer size={13} className="text-muted" aria-hidden />Build it</button>
                        )}
                        <span ref={menuButton} className="inline-flex">
                            <Menu
                                trigger={<MoreHorizontal size={16} aria-hidden />}
                                aria-label="More actions"
                                align="end"
                                items={menuItems}
                                className={cn(HEADER_BUTTON, 'w-8 p-0 data-[popup-open]:bg-panel-2 data-[popup-open]:text-body max-sm:size-10')}
                                data-testid="thread-menu"
                            />
                        </span>
                        {!isIdea && (
                            <PaneWindowMenu threadId={thread.id} pane="overview" label="Overview" onOpened={() => { if (isRailOpen) { onToggleRail(); } }}>
                                <button
                                    type="button"
                                    aria-pressed={isRailOpen}
                                    aria-label="Overview"
                                    title="Overview"
                                    data-testid="thread-rail-toggle"
                                    onClick={onToggleRail}
                                    className={cn(HEADER_BUTTON, 'w-8 max-lg:hidden')}
                                >
                                    <PanelRight size={16} aria-hidden />
                                </button>
                            </PaneWindowMenu>
                        )}
                        {!isIdea && isDesktop && (
                            <Link href={home.url()} aria-label="Close this view" title="Close this view. The thread goes on." className={cn(HEADER_BUTTON, 'w-8')} data-testid="thread-view-close">
                                <X size={16} aria-hidden />
                            </Link>
                        )}
                        {hasAsk && !isDesktop && <YakButton place="thread" />}
                    </div>
                </div>
            </div>
            {!isDesktop && !isIdea && (
                <PhonePullRequestRow
                    thread={thread}
                    canRecord={canDrive && isOpen && pullRequest !== null}
                    isRecording={isRecording}
                    pullRequest={onlyPullRequest}
                    review={onlyPullRequest === null ? null : reviewOf(onlyPullRequest.url)}
                    subThreadId={pullRequest === null && onlyPullRequest !== null ? threadIdOf(onlyPullRequest.url) : undefined}
                    link={familyPullRequests.find((link) => link.url === onlyPullRequest?.url) ?? null}
                    family={hasPullRequestFamily ? { pullRequests: familyPullRequests, threadIdOf, withoutPullRequest, address: reviews?.address, review: familyReview } : null}
                />
            )}
            {!isIdea && hasLinearTickets && hasLinearIssues && <LinearTicketsButton data={familyLinearIssues} threadId={thread.id} testId="thread-header-linear-tickets-phone" className="mt-2 -ml-8 h-10 w-[calc(100%+2rem)] justify-center sm:hidden" />}
            {snoozedUntil !== null && <SnoozedLine threadId={thread.id} snoozedUntil={snoozedUntil} />}
            <ThreadLifecycleStrip threadId={thread.id} parentThreadId={thread.parentThreadId} />
            <ConfirmDialog
                open={confirming === 'close'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title={closeConfirm.title}
                body={closeConfirm.body}
                confirmLabel={closeConfirm.confirmLabel}
                confirmTestId="thread-close-confirm"
                onConfirm={confirmClose}
            />
            <ConfirmDialog
                open={confirming === 'delete'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title={DELETE_THREAD_CONFIRM.title}
                body={DELETE_THREAD_CONFIRM.body}
                confirmLabel={DELETE_THREAD_CONFIRM.confirmLabel}
                confirmTestId="thread-delete-confirm"
                onConfirm={confirmDelete}
            />
            <ConfirmDialog
                open={confirming === 'cancel'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Cancel this task?"
                body="The sandbox will be destroyed and the agent will stop."
                confirmLabel="Cancel task"
                busy={isBusy}
                confirmTestId="thread-cancel-confirm"
                onConfirm={() => runConfirmed(cancel.url(thread.id))}
            />
            <ConfirmDialog
                open={confirming === 'requestReview'}
                onOpenChange={(open) => !open && setConfirming(null)}
                title="Have Yak check this PR?"
                body="Yak checks the latest commit of this PR."
                confirmLabel="Confirm"
                destructive={false}
                busy={isBusy || isReviewing}
                confirmTestId="thread-request-review-confirm"
                onConfirm={() => runConfirmed(requestReview.url(thread.id))}
            />
            {(!isDesktop || isIdea) && allowed.isShown && <AllowedSheet open={isAllowedOpen} onOpenChange={setIsAllowedOpen} />}
            {hasLinearTickets && (isDesktop && !isIdea
                ? <LinearTicketsPopover open={isLinkingTicket} onOpenChange={setIsLinkingTicket} anchor={menuButton} data={familyLinearIssues} threadId={thread.id} />
                : <LinearTicketsSheet open={isLinkingTicket} onOpenChange={setIsLinkingTicket} data={isIdea ? { ...familyLinearIssues, canCreate: false } : familyLinearIssues} threadId={thread.id} />)}
            {isPickingRest && idea !== undefined && <RestDialog idea={{ id: thread.id, title: thread.title, rest: idea.rest }} onClose={() => setIsPickingRest(false)} />}
            {ideaGoal !== null && <IdeaRequestDialog goal={ideaGoal} onClose={() => setIdeaGoal(null)} />}
            {canSnooze && (isDesktop
                ? <SnoozePopover open={isSnoozing} onOpenChange={setIsSnoozing} anchor={menuButton} threadId={thread.id} snoozedUntil={snoozedUntil} />
                : <SnoozeSheet open={isSnoozing} onOpenChange={setIsSnoozing} threadId={thread.id} snoozedUntil={snoozedUntil} />)}
            {canPickProject && <ThreadProjectMenu threadId={thread.id} title={thread.title} current={project.current} open={isPickingProject} onOpenChange={setIsPickingProject} anchor={menuButton} align="end" />}
            {isChangingOwner && <ChangeOwnerDialog thread={thread} onClose={() => setIsChangingOwner(false)} />}
            {isSharing && <ShareThreadDialog thread={thread} onClose={() => setIsSharing(false)} />}
        </header>
    );
}
