import { usePullRequestToasts } from '@/threads/usePullRequestToasts';
import { isApiResponseNote, isAppNote, isCodeNote, isSharedFileNote } from '@/types/thread-notes';
import { Head, router, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { useCallback, useEffect, useMemo, useRef, useState, type ComponentProps, type CSSProperties, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import { failedStepReason, withStoppedStep } from '@/threads/phoneHeader';
import { ThreadProjectNotices } from '@/components/projects/thread/ThreadProjectNotices';
import { OpenQuestionCards } from '@/components/threads/cards/OpenQuestionCards';
import { clearAllCardDrafts, clearCardDrafts, clearClosedQuestionDrafts, clearClosedReviewDrafts } from '@/components/threads/cards/useCardDraft';
import { THREAD_GROUP, showActions, type ShowActionOptions } from '@/commandPalette/threadPageActions';
import { BOARD_COMMAND_EVENT, threadDataActions } from '@/commandPalette/threadDataActions';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { AnswerLine } from '@/components/threads/cards/AnswerLine';
import { AutomationCard } from '@/components/threads/cards/AutomationCard';
import { AUTOMATION_ID, QUESTIONS_ID } from '@/components/threads/cards/questionPin';
import { answerLineWords, type FormStatus } from '@/components/threads/cards/answerLineWords';
import { QuestionCards } from '@/components/threads/cards/QuestionCards';
import { ThreadCards, isQuestionCard, isQuestionShown } from '@/components/threads/cards/ThreadCards';
import { hasPictures } from '@/components/tasks/questions/answers';
import { ClosedCard } from '@/components/threads/cards/ClosedCard';
import { ThreadComposer } from '@/components/threads/composer/ThreadComposer';
import { canTypeInComposer } from '@/components/threads/composer/canTypeInComposer';
import { withoutQueuedMessages } from '@/components/threads/composer/queuedMessages';
import { QueuedMessages } from '@/components/threads/conversation/QueuedMessages';
import type { UnsentMessage } from '@/threads/outbox/outbox';
import { latestEditable } from '@/threads/queue/queuedGroups';
import { FailedStepStrip } from '@/components/threads/conversation/FailedStepStrip';
import { RunLogOverlay, runLogMeta, type RunLogTarget } from '@/components/threads/conversation/RunLogOverlay';
import { LegacyConversation } from '@/components/threads/conversation/LegacyConversation';
import { Conversation } from '@/components/threads/conversation/Conversation';
import { ChecklistCard } from '@/components/threads/board/ChecklistCard';
import { StepsCard } from '@/components/threads/board/StepList';
import { ThreadBoardCard } from '@/components/threads/board/ThreadBoardCard';
import { withLiveRows } from '@/components/threads/board/liveBoard';
import { useBoardRefresh } from '@/components/threads/board/useBoardRefresh';
import { ChildBriefCard } from '@/components/threads/header/ChildBriefCard';
import { breadcrumbParent } from '@/components/threads/header/breadcrumbParent';
import { MoveRepositoryDialog } from '@/components/threads/header/MoveRepositoryDialog';
import { PanelFrameHeader } from '@/components/threads/header/PanelFrameHeader';
import { ThreadHeader } from '@/components/threads/header/ThreadHeader';
import { LinearMentions } from '@/components/threads/linear/LinearMentions';
import { readableName } from '@/components/threads/conversation/stackLine';
import { SiblingTabs } from '@/components/threads/stack/SiblingTabs';
import { AccessRequestCard } from '@/components/threads/share/AccessRequestCard';
import { ChildParentBanner } from '@/components/threads/stack/ChildParentBanner';
import { canTeleportThread, teleportLabel as teleportLabelFor } from '@/components/threads/teleport/canTeleportThread';
import { TeleportCard } from '@/components/threads/teleport/TeleportCard';
import { TeleportDialog } from '@/components/threads/teleport/TeleportDialog';
import { ContinuedFromNotice, TeleportNotice } from '@/components/threads/teleport/TeleportNotice';
import { AppLayout } from '@/layouts/AppLayout';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { ClaudeWorkingStrip } from '@/threads/dock/ClaudeWorkingStrip';
import { DOCK_TAB_IDS, phoneDockIdFor, phoneTabIdFor, phoneTabs, type PhoneTabId } from '@/threads/dock/dockState';
import { ConversationResizeHandle } from '@/threads/dock/ConversationResizeHandle';
import { conversationWidthCss, DEFAULT_CONVERSATION, readConversationWidth, writeConversationWidth } from '@/threads/dock/conversationWidth';
import { ThreadDockPanel } from '@/threads/dock/ThreadDock';
import { ThreadPhoneTabs } from '@/threads/dock/ThreadPhoneTabs';
import { useDockState } from '@/threads/dock/useDockState';
import { ideaPageOf } from '@/components/ideas/ideaPage';
import { useIdeaPage, useOpeningIdeaPage } from '@/components/ideas/useIdeaPage';
import { SuggestionChips } from '@/components/ideas/screen/SuggestionChips';
import { currentVersion } from '@/threads/output/outputTargets';
import { useIsWriting } from '@/threads/output/pageWriting';
import { panelLayout } from '@/threads/dock/panelLayout';
import { PaneWindowEmpty, PaneWindowHeader, openThreadInMain } from '@/threads/window/PaneWindowParts';
import { ownPane } from '@/threads/window/paneWindow';
import { isPanelFrameUrl, subThreadIdOfPanel, subThreadPanelId } from '@/threads/dock/panelFrame';
import { PanelFrameBridge } from '@/threads/dock/PanelFrameBridge';
import { canOpenBesideParent, OpenSubThreadContext, SubThreadPanel } from '@/threads/dock/SubThreadPanel';
import { OpenApiRequestContext } from '@/threads/panels/preview/requests/OpenApiRequestContext';
import { OpenPreviewPageContext } from '@/threads/panels/preview/OpenPreviewPageContext';
import { useViewportWidth } from '@/threads/dock/useViewportWidth';
import { dockPanelsFor, type Panel, type PanelProps } from '@/threads/panels';
import { NO_AGENT_FEED, type AgentFeed } from '@/threads/panels/agents/buildAgentConversation';
import { AgentsProvider } from '@/threads/panels/agents/AgentsContext';
import { agentTitle, childrenSignature, overlayChildren } from '@/threads/panels/agents/agentsState';
import { refreshThreadList } from '@/lib/threadStar';
import type { ThreadEventState } from '@/types/thread-events';
import { show as showThread } from '@/routes/threads';
import { log as agentLog } from '@/routes/threads/agents';
import type { ThreadAgent } from '@/types/thread-agents';
import '@/threads/panels/index';
import { Overview } from '@/threads/panels/environment/Overview';
import { resolveFilesMode, type FilesMode, type FocusRequest } from '@/threads/panels/files/filesMode';
import { ReviewCodeProvider, ThreadReviewsProvider, type ReviewCodeActions, type ReviewFocus, type ReviewTarget } from '@/threads/panels/review/reviewFocus';
import { BarMergeMenu } from '@/threads/panels/review/BarMergeMenu';
import { ReviewBar } from '@/threads/panels/review/ReviewBar';
import { focusOf, shownSteps, viewsOf } from '@/threads/panels/review/reviewTab';
import { BAR_MENU, mergeMenuOf, PHONE_PULL_REQUEST_MENU, pullRequestFamily } from '@/components/threads/header/pullRequestFamily';
import { PullRequestFlowProvider } from '@/components/threads/header/merge/PullRequestFlow';
import { AddChildDialog } from '@/threads/panels/stack/AddChildDialog';
import { useFailedStartBar } from '@/components/threads/stack/FailedStartBar';
import { useStack } from '@/threads/panels/stack/useStack';
import { useThreadDiff } from '@/threads/panels/changes/useThreadDiff';
import type { LinkState } from '@/threads/realtime/catchUpRunner';
import { EmbedAgentsReporter } from '@/embed/EmbedAgentsReporter';
import { useEmbed } from '@/embed/useEmbed';
import { useThreadNotes } from '@/threads/notes/useThreadNotes';
import { JoinThemChip } from '@/components/threads/composer/JoinThemChip';
import { followedSpot, isSameSpot, joinChipOf, type Spot } from '@/threads/presence/liveLayer';
import { placeOf } from '@/threads/presence/liveWords';
import { useJoinThreadPresence, useMultiplayer } from '@/threads/presence/threadPresence';
import { useLiveLayerSync, useLiveSnapshot } from '@/threads/presence/useLiveLayer';
import { RecapCard } from '@/components/threads/recap/RecapCard';
import { holdSeenUntil } from '@/components/shell/useMarkThreadSeen';
import { dismissedRecaps, nextRecapLatch, recapKey } from '@/threads/recap/recapLatch';
import { recapNowLine } from '@/threads/recap/recapWords';
import type { PersonRef } from '@/types/people';
import { useFragmentScroll } from '@/components/threads/useFragmentScroll';
import { desktopBridge, tabStatusForThread, viewerStateInList } from '@/lib/desktop';
import { openingFragment } from '@/lib/initialFragment';
import type { PageProps, SharedProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';
import { openDecisionOf, variantFiles } from '@/threads/decisions/decisionWords';
import { CompareWindow } from '@/threads/panels/preview/CompareWindow';
import type { ShownVariants, ThreadDecision } from '@/types/thread-decisions';

type Props = PageProps<ThreadPageData>;

/** From this width the page shows the views side by side; below it the phone tabs take over. */
const DESKTOP_QUERY = '(min-width: 900px)';

/** A window with room for the question beside the thread: the question starts pinned there. In a lower one it scrolls with the thread. */
const PINNED_QUESTION_QUERY = '(min-width: 900px) and (min-height: 801px)';

/** How long a return to the tab waits before it asks for the recap again after a failed request. */
const RECAP_RETRY_MS = 3000;

export default function Show({ thread, hasFailed, isPausedForUpdate, accessRequests, canDrive, diffTotals, pullRequest, publishWarning, walkthrough, earlierWalkthroughs, researchReport, sharedFiles, brief, turnAnchors, appNotes, isExpiredCoOwnerStop, messages, queuedMessages, queue, isLegacy, legacyAnswers, localTurnStints, notice, composer, capacity, teleport, stackParent, modelLabels, question, holds, settingsStop, request, progress: storedProgress, runDetails, milestones, runs, agents, slashCommands, openLog, card, repositoryQuestion, earlyWarning, coOwner, stopped, actions, ciChecks, claudeWait = null, existingWorkRun, automationCard, connectionRequests, closedInfo, recap, familyPullRequests, reviews, familyLinearIssues, linearIssueCheck, linearMentions, board: loadedBoard, steps, checklist, openQuestions, lastReadSequence, idea }: Props) {
    useFragmentScroll(thread.id, turnAnchors);
    // In the phone's web view the page is the conversation and its cards; the header, tabs, panes and composer are native.
    const embed = useEmbed();
    const isEmbed = embed !== null;
    // The message box is hidden on a closed thread and on one stopped because its repo became public.
    const isClosedForReplies = closedInfo !== null && closedInfo.replyUntil === null;
    const showsComposer = !isEmbed && !isClosedForReplies && notice?.kind !== 'repository_became_public';
    const canAddDetails = canTypeInComposer({ composerState: composer.state, isClosed: isClosedForReplies, noticeKind: notice?.kind ?? null, isEmbed });
    // In the frame of the side panel the page is the conversation under a compact header: no sidebar, no rail, no dock.
    const isFrame = isPanelFrameUrl(usePage().url);
    // The window of a pane shows that pane of the thread and nothing else. The conversation stays mounted: it brings the live events.
    const pane = ownPane();
    const showsChrome = !isEmbed && !isFrame && pane === null;
    const knownPeople = useMemo(() => runs.flatMap((run) => [run.requester, ...run.steeredBy, run.stoppedBy]).filter((person): person is PersonRef => person !== null), [runs]);
    // The phone's app keeps presence natively and a legacy thread has no live layer, so neither joins the channel.
    useJoinThreadPresence(isEmbed || isLegacy ? null : thread.id, knownPeople);
    const { myId, members, isShared } = useMultiplayer(thread);
    useLiveLayerSync(myId);
    const myName = usePage<SharedProps>().props.auth.user?.name ?? '';
    // The first recap of a visit is kept: the page's own seen post and every props reload would otherwise erase it.
    // Coming back to a tab that was hidden is a new visit: the page asks for the recap again before any seen post.
    const [visit, setVisit] = useState(0);
    const hasSharedWork = thread.sharedWorkStartedAt !== null;
    useEffect(() => {
        if (isEmbed || !hasSharedWork) {
            return;
        }
        let wasHidden = document.visibilityState === 'hidden';
        let retryTimer = 0;
        // Set while the seen hold of a return is on; the hold ends when this is called.
        let releaseHold: (() => void) | null = null;
        const stopAsking = (): (() => void) | null => {
            window.clearTimeout(retryTimer);
            const release = releaseHold;
            releaseHold = null;
            return release;
        };
        // A request the page sends by itself shows no error. A dead network or a failing server keeps the hold and
        // asks again, so the work done while the person was away stays unread until a recap of it arrives.
        const askForRecap = () => {
            let shouldRetry = false;
            const retry = (): false => {
                shouldRetry = true;
                return false;
            };
            router.reload({
                only: ['recap'],
                onSuccess: () => setVisit((count) => count + 1),
                onNetworkError: retry,
                onHttpException: (response) => (response.status >= 500 ? retry() : false),
                onFinish: () => {
                    if (shouldRetry && releaseHold !== null) {
                        retryTimer = window.setTimeout(askForRecap, RECAP_RETRY_MS);
                        return;
                    }
                    stopAsking()?.();
                },
            });
        };
        const onVisibilityChange = () => {
            if (document.visibilityState === 'hidden') {
                wasHidden = true;
                // The hold lasts past this event, so the post on hiding stays skipped and the position stays where the person left.
                const release = stopAsking();
                if (release !== null) {
                    window.setTimeout(release, 0);
                }
                return;
            }
            if (!wasHidden) {
                return;
            }
            wasHidden = false;
            holdSeenUntil(new Promise<void>((answered) => {
                releaseHold = answered;
            }));
            askForRecap();
        };
        document.addEventListener('visibilitychange', onVisibilityChange);
        return () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            stopAsking()?.();
        };
    }, [isEmbed, hasSharedWork]);
    const [latch, setLatch] = useState(() => nextRecapLatch(null, thread.id, visit, recap));
    const currentLatch = nextRecapLatch(latch, thread.id, visit, recap);
    if (currentLatch !== latch) {
        setLatch(currentLatch);
    }
    const latchedRecap = currentLatch.recap;
    const [, setDismissals] = useState(0);
    const isRecapDismissed = latchedRecap !== null && dismissedRecaps.has(recapKey(thread.id, latchedRecap));
    const [isUnreadLineShown, setIsUnreadLineShown] = useState(false);
    const [decisions, setDecisions] = useState<ThreadDecision[]>([]);
    const [comparedDecisionId, setComparedDecisionId] = useState<number | null>(null);
    const [shownVariants, setShownVariants] = useState<ShownVariants | null>(null);
    // A pick, wherever it is made, settles the decision and so closes the window.
    const comparedDecision = decisions.find((decision) => decision.id === comparedDecisionId && decision.state === 'variants') ?? null;
    const compareVariants = (decision: ThreadDecision) => setComparedDecisionId(decision.id);
    const [editingQueuedId, setEditingQueuedId] = useState<number | null>(null);
    const waitingCount = queuedMessages.filter((row) => row.position !== null).length;
    const nowLine = recapNowLine({ queue, waitingCount, isWorking: composer.state === 'working', workingFor: queue?.workingFor?.person ?? runs.filter((run) => run.isActive).at(-1)?.requester ?? null, myId });
    const openDecision = openDecisionOf(decisions);
    const isChoiceForViewer = openDecision?.kind === 'choice' && openDecision.state === 'variants' && (openDecision.raisedBy === null || openDecision.raisedBy.id === myId);
    const signIn = connectionRequests.find((request) => request.isForViewer);
    const ownRequest = signIn !== undefined ? `${signIn.kind === 'sign_in' ? 'Sign in to' : 'Decide about'} ${signIn.connection}` : isChoiceForViewer ? 'Pick a page' : null;
    const variantFilesOfOpenDecision = isEmbed || openDecision?.state !== 'variants' ? null : variantFiles(openDecision, sharedFiles ?? []);
    const variantsToShow = variantFilesOfOpenDecision === null ? null : (variantFilesOfOpenDecision.a ?? variantFilesOfOpenDecision.b);
    const recapCard =
        latchedRecap === null || isRecapDismissed || !latchedRecap.items.some((item) => item.person === null || item.person.id !== myId) ? null : (
            <RecapCard
                recap={latchedRecap}
                myId={myId}
                myFirstName={myName.split(' ')[0] ?? ''}
                nowLine={nowLine}
                canJump={isUnreadLineShown}
                onShowVariants={variantsToShow === null ? undefined : () => (openDecision !== null && variantFilesOfOpenDecision?.a != null && variantFilesOfOpenDecision.b !== null ? compareVariants(openDecision) : openSharedFile(variantsToShow.id))}
                onJump={() => document.getElementById('thread-unread-line')?.scrollIntoView({ block: 'center' })}
                onDismiss={() => {
                    dismissedRecaps.add(recapKey(thread.id, latchedRecap));
                    setDismissals((count) => count + 1);
                }}
            />
        );
    const briefText = stackParent === null ? undefined : brief?.text;
    // The brief of a sub-thread is the line above the conversation, so its first message does not repeat it.
    const conversation = useMemo(() => withoutQueuedMessages(messages).filter((message) => briefText === undefined || message.text !== briefText || message.attachments.length > 0), [messages, briefText]);
    const [liveAgents, setLiveAgents] = useState<Record<string, ThreadAgent>>({});
    const [agentFeed, setAgentFeed] = useState<AgentFeed>(NO_AGENT_FEED);
    const [liveChildren, setLiveChildren] = useState<ThreadEventState['children']>({});
    const board = useMemo(() => withLiveRows(loadedBoard, liveChildren), [loadedBoard, liveChildren]);
    const { stack: loadedStack, reload: reloadStack } = useStack(thread, !isEmbed);
    const stack = useMemo(() => (loadedStack === null ? null : { ...loadedStack, children: overlayChildren(loadedStack.children, liveChildren) }), [loadedStack, liveChildren]);
    const failedStartBar = useFailedStartBar(isEmbed || stack === null || !stack.isRoot || !stack.canDrive || composer.state === 'readonly' ? [] : stack.children, reloadStack);
    const ownState = stack?.boardStates?.[thread.id];
    const takenOver = ownState?.takenOver ?? null;
    const dockPanels = dockPanelsFor(thread, { hasReviews: (reviews?.pullRequests.length ?? 0) > 0 });
    const isDesktop = useMediaQuery(DESKTOP_QUERY);
    // Below the width that leaves room, the rail floats over an open view instead of sitting beside it.
    const viewportWidth = useViewportWidth();
    const hasRailRoom = (isPanelOpen: boolean): boolean => panelLayout(viewportWidth, { isListOpen: true, isPanelOpen }).rail;
    const isIdea = idea !== undefined && showsChrome;
    // Closing the picture would delete the note that a person writes on it, so the question waits for the end of that note.
    const isWritingOnPage = useIsWriting();
    const isPictureQuestion = !isWritingOnPage && question !== null && hasPictures(question.questions) && isQuestionShown({ question, existingWorkRun, composer }) && !hasRailRoom(true);
    const ideaOpening = useOpeningIdeaPage({ isIdea, threadId: thread.id, files: sharedFiles, isDesktop, isRoomNeeded: isPictureQuestion });
    const dock = useDockState(ideaOpening.target === null ? null : 'preview');
    const [isPictureClosed, setIsPictureClosed] = useState(false);
    useEffect(() => setIsPictureClosed(false), [thread.id]);
    // The picture of an idea stands beside its talk until the person closes it, except while a question with pictures needs the room.
    const dockId = dock.activeId ?? (pane === 'overview' ? null : pane) ?? (isIdea && isDesktop && !isPictureQuestion && !isPictureClosed ? 'preview' : null);
    const [following, setFollowing] = useState<number | null>(null);
    const isFollowOpening = useRef(false);
    useEffect(() => setFollowing(null), [thread.id]);
    const dockPanelIds = dockPanels.map((panel) => panel.id);
    // A sub-thread beside its parent is a panel of its own, opened from rows and never from the toggles.
    const subThreadId = showsChrome && isDesktop ? subThreadIdOfPanel(dockId) : null;
    const subThreadRow = subThreadId === null ? undefined : stack?.children.find((child) => child.id === subThreadId);
    const subThreadPanel: Panel | null = subThreadId === null || (stack !== null && subThreadRow === undefined) ? null : { id: subThreadPanelId(subThreadId), label: subThreadRow === undefined ? 'Sub-thread' : readableName(subThreadRow.name), order: 100, component: SubThreadPanel, visible: () => true };
    const activeDock = dockPanels.find((panel) => panel.id === dockId) ?? subThreadPanel;
    // Below desktop width, and in the web view at any width, the card scrolls with the conversation and only the composer stays pinned. The placement
    // follows the viewport; what was typed in the card is kept by the card drafts, so the move does not lose it.
    const isPhone = useMediaQuery('(max-width: 899px)') || isEmbed;
    // The tab row gives its height to the conversation while the keyboard is up.
    const [isComposerFocused, setIsComposerFocused] = useState(false);
    // A composer that unmounts while focused sends no blur, so the tabs would stay hidden.
    useEffect(() => {
        if (!showsComposer || teleport.state === 'on_device') {
            setIsComposerFocused(false);
        }
    }, [showsComposer, teleport.state]);
    const progress = withStoppedStep(storedProgress, request.status.key);
    const viewerState = viewerStateInList(usePage<SharedProps>().props.threadList, thread.id);
    // The Mac app's tab shows the state the thread list shows; it clears when the page goes away.
    useEffect(() => {
        const bridge = desktopBridge();
        bridge?.setTabStatus(tabStatusForThread(viewerState));

        return () => bridge?.setTabStatus('none');
    }, [viewerState]);
    const isQueued = request.status.key === 'working' && progress?.steps[0]?.state === 'current';
    const openQuestionCards = <OpenQuestionCards key={thread.id} questions={openQuestions} isShared={hasSharedWork} isOtherWorkRunning={board?.rows.some((row) => row.state === 'working' || row.state === 'starting')} />;
    useEffect(() => clearCardDrafts(thread.id, card), [thread.id, card]);
    useEffect(() => clearClosedQuestionDrafts(openQuestions.map((openQuestion) => openQuestion.id)), [openQuestions]);
    const reviewQuestions = reviews?.address?.questions ?? null;
    useEffect(() => clearClosedReviewDrafts(reviewQuestions?.id ?? null, shownSteps(reviewQuestions).filter((step) => !step.isSent).map((step) => step.id)), [reviewQuestions]);
    // What was typed in a card is dropped when the reader leaves the thread, so coming back starts with a clean card.
    useEffect(() => clearAllCardDrafts, [thread.id]);
    const [isRailOpen, setIsRailOpen] = useState(() => activeDock?.id !== 'files' && hasRailRoom(activeDock !== null));
    // An open view can take the whole page; the next view opens beside the conversation again.
    const [hidesThread, setHidesThread] = useState(false);
    const isThreadHidden = isDesktop && activeDock !== null && hidesThread;
    const isViewOpen = activeDock !== null;
    const splitRow = useRef<HTMLDivElement>(null);
    const [conversationWidth, setConversationWidth] = useState(readConversationWidth);
    const chooseConversationWidth = (width: number): void => {
        setConversationWidth(width);
        writeConversationWidth(width);
    };
    useEffect(() => setHidesThread(false), [thread.id, isViewOpen]);
    // A command that puts the focus in the thread needs it on the page at once: nothing hidden takes the focus.
    const revealThread = useCallback(() => flushSync(() => setHidesThread(false)), []);
    useEffect(() => {
        // Capturing comes before the board's own listener.
        window.addEventListener(BOARD_COMMAND_EVENT, revealThread, true);

        return () => window.removeEventListener(BOARD_COMMAND_EVENT, revealThread, true);
    }, [revealThread]);
    // What the rail goes back to when the view beside it closes.
    const wasRailOpen = useRef(true);
    const [phoneTab, setPhoneTab] = useState<PhoneTabId>(() => (ideaOpening.address === 'nothing' ? 'chat' : phoneTabIdFor(activeDock?.id ?? null)));
    const [filesMode, setFilesMode] = useState<FilesMode | null>(null);
    const [focusRequest, setFocusRequest] = useState<FocusRequest | null>(null);
    const focusCounter = useRef(0);
    const [logState, setLogState] = useState<{ threadId: string; target: RunLogTarget | null }>(() => ({ threadId: thread.id, target: openLog === null ? null : { kind: isLegacy ? 'task' : 'run', id: openLog.runId, entryId: openLog.entryId, headline: thread.title } }));
    // The overlay target belongs to the thread it was opened on; a visit to another thread starts without one.
    const logTarget = logState.threadId === thread.id ? logState.target : null;
    const setLogTarget = (target: RunLogTarget | null) => setLogState({ threadId: thread.id, target });
    const [walkthroughRequest] = useState(() => {
        const requested = new URLSearchParams(window.location.search).get('walkthrough');
        const seconds = requested === null || requested.trim() === '' ? NaN : Number(requested);

        const linked = openingFragment(thread.id).match(/^walkthrough-(\d+)$/);

        // The time applies to the walkthrough the hash names, or to the latest one.
        return { threadId: thread.id, seconds: Number.isFinite(seconds) && seconds >= 0 ? seconds : null, number: linked === null ? null : Number(linked[1]) };
    });
    const walkthroughStartAt = walkthroughRequest.threadId === thread.id ? walkthroughRequest.seconds : null;
    const walkthroughStartNumber = walkthroughRequest.threadId === thread.id ? walkthroughRequest.number : null;
    const [liveSteps, setLiveSteps] = useState(0);
    const [selectedAgentId, setSelectedAgentId] = useState<string | null>(null);
    useEffect(() => setSelectedAgentId(null), [thread.id]);
    const [linkKind, setLinkKind] = useState<LinkState['kind']>('ok');
    const [restoredDraft, setRestoredDraft] = useState<{ text: string } | null>(null);
    const hasChips = isIdea && showsComposer && teleport.state !== 'on_device' && (composer.state === 'idle' || composer.state === 'working');
    const [suggestions, setSuggestions] = useState<string[]>([]);
    const [isAddingSubThread, setIsAddingSubThread] = useState(false);
    const [isTeleportOpen, setIsTeleportOpen] = useState(false);
    const [isMoving, setIsMoving] = useState(false);
    // The left thread list is its own fetch; a sub-thread's card event reads it again at once instead of on its next tick.
    const liveChildrenSignature = childrenSignature(liveChildren);
    useEffect(() => {
        if (liveChildrenSignature !== '') {
            refreshThreadList();
        }
    }, [liveChildrenSignature]);
    usePullRequestToasts(thread, pullRequest, publishWarning);
    const { diff, isLoading: isDiffLoading } = useThreadDiff(thread, null, !isEmbed);
    const canAddSubThread = canDrive && stack !== null && stack.canDrive && stack.isRoot && thread.ownerSide === 'yak' && thread.status === 'open';
    const subThreadCount = stack?.children.length ?? 0;
    const latestRun = runs.at(-1);
    const runLogs = useMemo<ComponentProps<typeof RunLogOverlay>['runs']>(() => (isLegacy ? [] : runs.map((run) => ({ target: { kind: 'run', id: run.runId, entryId: null, headline: thread.title }, meta: runLogMeta(run, modelLabels) }))), [isLegacy, runs, thread.title, modelLabels]);
    // A narrow window has no room for a third column: there the rail opens over the conversation.
    const isOverlayRail = !hasRailRoom(activeDock !== null);
    // The width that the rail takes from the conversation and the open view.
    const railWidth = showsChrome && !isIdea && isRailOpen && !isOverlayRail ? 312 : 0;
    const isRailHidden = isDesktop ? !isRailOpen : phoneTab !== 'overview';

    /** Opens a view and decides the rail: Files in Changed mode takes the full width, a narrow screen floats the rail, otherwise it stays beside the view. */
    const selectDock = (id: string | null, requestedMode: FilesMode | null = filesMode, threadId?: string) => {
        // Following a teammate opens views itself; any other choice of view is the person's own and ends it.
        if (!isFollowOpening.current) {
            setFollowing(null);
        }
        if (id === null) {
            // Closing another view of an idea shows its picture, which does not show a hidden conversation by itself.
            setHidesThread(false);
        }
        if (embed !== null) {
            // The panes are native: the app opens the one the page asks for.
            if (id === 'preview' || id === 'terminal') {
                embed.post({ type: 'openPane', pane: id, ...(id === 'preview' && threadId !== undefined ? { threadId } : {}) });
            } else if (id === 'files') {
                embed.post({ type: 'openPane', pane: 'files', mode: requestedMode === 'everything' ? 'everything' : 'changed' });
            }

            return;
        }
        dock.setActiveId(id);
        if (id === 'preview') {
            setIsPictureClosed(false);
        }
        const isChangedReview = id === 'files' && resolveFilesMode(requestedMode, diff, isDiffLoading) !== 'everything';
        if (id !== null && activeDock === null) {
            wasRailOpen.current = isRailOpen;
        }
        if (id !== null || activeDock !== null) {
            setIsRailOpen(!isChangedReview && hasRailRoom(id !== null) && (id !== null || wasRailOpen.current));
        }
    };
    const questionRound = question === null ? null : `${question.taskId}:${question.questions.map(({ id, question: text }) => `${id}=${text}`).join('|')}`;
    // A new round of questions with pictures takes the room from the picture of the idea. A person can open it again beside that round.
    const pictureRound = isPictureQuestion ? questionRound : null;
    const lastPictureRound = useRef(pictureRound);
    useEffect(() => {
        if (isIdea && pictureRound !== null && pictureRound !== lastPictureRound.current && dock.activeId === 'preview') {
            dock.setActiveId(null);
        }
        // A note that ends does not start the same round again.
        lastPictureRound.current = pictureRound ?? lastPictureRound.current;
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- once for each round; the panel that a person opens later stays
    }, [pictureRound]);
    const isQuestionOpen = isQuestionShown({ question, existingWorkRun, composer });
    const hasQuestionCard = isQuestionCard({ question, existingWorkRun, composer, card, repositoryQuestion });
    const hasQuestions = hasQuestionCard || openQuestions.length > 0;
    const hasRoomForPin = useMediaQuery(PINNED_QUESTION_QUERY);
    // The person's choice belongs to one round of questions; the next round starts as the window allows.
    const [pinChoice, setPinChoice] = useState<boolean | null>(null);
    useEffect(() => setPinChoice(null), [thread.id, questionRound, hasQuestions]);
    const isQuestionPinned = hasQuestions && !isPhone && !isLegacy && (pinChoice ?? hasRoomForPin);
    // A short window, such as an unfolded phone on its side, has no room for fixed cards either. A pinned question fills the footer that would hold
    // them, and an older thread has no such footer.
    const isShortWindow = useMediaQuery('(max-height: 700px)');
    const isLeadInline = isShortWindow && !isLegacy;
    const areCardsInline = (isPhone || isShortWindow) && !isQuestionPinned && !isLegacy;
    // The thread opens at the recap when it and the cards below it do not fit together. A question decides that place itself.
    const opensAtRecap = areCardsInline && !isPhone && recapCard !== null && !hasQuestions;
    const [hasAutomationFailed, setHasAutomationFailed] = useState(false);
    const [formStatus, setFormStatus] = useState<FormStatus>({ answered: 0, hasFailed: false });
    // A question with a picture needs the width of the rail. An open view decides the rail itself; the question takes over when it closes.
    const wantsRailRoom = isDesktop && activeDock === null && isQuestionOpen && hasPictures(question?.questions ?? []) && !hasRailRoom(true);
    const hasOpenView = useRef(false);
    hasOpenView.current = activeDock !== null;
    useEffect(() => {
        if (!wantsRailRoom || !isRailOpen) {
            return;
        }

        setIsRailOpen(false);

        // The rail comes back after the answer, or once a view that opened meanwhile closes.
        return () => {
            if (hasOpenView.current) {
                wasRailOpen.current = true;
            } else {
                setIsRailOpen(true);
            }
        };
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- folds the rail once when the question gets the page; opening it again is the person's choice
    }, [wantsRailRoom]);
    const changesCounter = useRef(0);
    const [changesOf, setChangesOf] = useState<PanelProps['changesOf']>(null);
    const requestFile = (path: string | undefined, line?: number) => {
        focusCounter.current += 1;
        setFocusRequest(path === undefined ? null : { path, id: focusCounter.current, ...(line === undefined ? {} : { line }) });
    };
    /** Opens the changed files of this thread, or of one of its sub-threads. */
    const openChanges = (path?: string, threadId?: string) => {
        if (embed !== null) {
            embed.post({ type: 'openPane', pane: 'files', mode: 'changed', ...(path === undefined ? {} : { path }), ...(threadId === undefined ? {} : { threadId }) });

            return;
        }
        changesCounter.current += 1;
        setChangesOf({ threadId: threadId ?? null, id: changesCounter.current });
        setFilesMode('changed');
        requestFile(path);
        selectDock('files', 'changed');
        setPhoneTab('files');
    };
    const openFile = (path: string, line?: number) => {
        if (embed !== null) {
            embed.post({ type: 'openPane', pane: 'files', mode: 'everything', path });

            return;
        }
        setFilesMode('everything');
        requestFile(path, line);
        selectDock('files', 'everything');
        setPhoneTab('files');
    };
    const reviewCounter = useRef(0);
    const [reviewFocus, setReviewFocus] = useState<ReviewFocus | null>(null);
    /** Opens Files on the commits pushed since Yak's review of a pull request. */
    const openReviewRange = (pullRequest: ReviewFocus['pullRequest']) => {
        reviewCounter.current += 1;
        setReviewFocus({ id: reviewCounter.current, pullRequest, view: 'range' });
        setFilesMode('changed');
        requestFile(undefined);
        selectDock('files', 'changed');
        setPhoneTab('files');
    };
    const [reviewTarget, setReviewTarget] = useState<ReviewTarget | null>(null);
    /** Opens the Review tab, on a pull request and one thing in it when given. */
    const openReview = (pullRequest: ReviewTarget['pullRequest'], select: string | null = null) => {
        reviewCounter.current += 1;
        setReviewTarget({ id: reviewCounter.current, pullRequest, select });
        selectDock('review');
        setPhoneTab('review');
    };
    const headerPullRequests = pullRequestFamily({ isSubThread: breadcrumbParent(thread, stackParent) !== null, familyPullRequests, pullRequest, rows: board?.rows ?? [] });
    const hasReviewBar = !isEmbed && composer.state !== 'readonly' && focusOf(viewsOf(reviews)) !== null;
    const mergeMenuId = showsChrome ? mergeMenuOf(headerPullRequests, { isIdea, isDesktop, canDrive, isThreadOpen: thread.status === 'open', pullRequest, hasBar: hasReviewBar }) : null;
    const reviewCodeActions: ReviewCodeActions | null = isEmbed ? null : { openReview, openFinding: (pullRequest, findingId) => openReview(pullRequest, `finding:${findingId}`), openRange: openReviewRange, mergeMenuId };
    const previewRequestCounter = useRef(0);
    const [previewRequest, setPreviewRequest] = useState<PanelProps['previewRequest']>(ideaOpening.target === null ? null : { target: ideaOpening.target, noteNumber: null, id: 0 });
    // A request is for the view that is open now; closing the view forgets it so a later opening shows this thread again.
    useEffect(() => {
        if (activeDock?.id !== 'preview') {
            setPreviewRequest(null);
        }
        if (activeDock?.id !== 'files') {
            setChangesOf(null);
            setReviewFocus(null);
        }
    }, [activeDock?.id]);
    const requestPreviewTarget = (target: string) => {
        previewRequestCounter.current += 1;
        setPreviewRequest({ target, noteNumber: null, id: previewRequestCounter.current });
    };
    const ideaPage = useIdeaPage({
        isIdea,
        files: sharedFiles,
        decisions,
        opening: ideaOpening,
        activeDockId: dockId,
        isDesktop,
        isPreviewVisible: isDesktop ? activeDock?.id === 'preview' : phoneTab === 'preview',
        // Following a teammate decides what shows, and a question with a picture keeps the width of the page.
        isHeld: following !== null || wantsRailRoom,
        lastReadSequence,
        onOpen: (target) => {
            requestPreviewTarget(target);
            if (activeDock?.id !== 'preview') {
                selectDock('preview');
            }
        },
    });
    const closePicture = () => {
        setIsPictureClosed(true);
        selectDock(null);
    };
    const reopenPicture = () => {
        if (ideaPage.target !== null) {
            ideaPage.pick(ideaPage.target);
            requestPreviewTarget(ideaPage.target);
        }
        selectDock('preview');
    };
    /** Opens Preview on a shared HTML file, on a note's pin when a number is given. */
    const openSharedFile = (fileId: string, noteNumber?: number, version?: number) => {
        const file = version === undefined ? undefined : sharedFiles.find(({ id }) => id === fileId);
        const isEarlier = file !== undefined && version !== currentVersion(file);
        ideaPage.pick(`file:${fileId}`, isEarlier);
        previewRequestCounter.current += 1;
        setPreviewRequest({ target: `file:${fileId}`, noteNumber: noteNumber ?? null, id: previewRequestCounter.current, ...(isEarlier ? { version } : {}) });
        selectDock('preview');
        setPhoneTab('preview');
    };
    /** Opens Preview on Requests with one request selected, as a card in the conversation does. */
    const openApiRequest = (requestId: string, responseId?: string, threadId?: string, app?: string, compareWithId?: string) => {
        previewRequestCounter.current += 1;
        ideaPage.pick('app');
        setPreviewRequest({ target: threadId === undefined || threadId === thread.id ? 'app' : `thread:${threadId}`, noteNumber: null, id: previewRequestCounter.current, apiRequestId: requestId, apiResponseId: responseId, apiCompareWithId: compareWithId, app: app ?? null });
        selectDock('preview');
        setPhoneTab('preview');
    };
    /** Opens Preview on the running app at a page, on a note's pin. */
    const openRunningApp = (path: string, noteNumber: number, app: string | null = null) => {
        previewRequestCounter.current += 1;
        ideaPage.pick('app');
        setPreviewRequest({ target: 'app', noteNumber, id: previewRequestCounter.current, path, app });
        selectDock('preview');
        setPhoneTab('preview');
    };
    /** Opens Preview on a page of this thread's running app, as a page card in a reply does. */
    const openPreviewPage = (path: string) => {
        previewRequestCounter.current += 1;
        ideaPage.pick('app');
        setPreviewRequest({ target: 'app', noteNumber: null, id: previewRequestCounter.current, path, app: null });
        selectDock('preview');
        setPhoneTab('preview');
    };
    /** Opens the output a teammate has open: a shared file, the running app or a preview, or a code file. */
    const openSpot = (spot: Spot) => {
        if (spot.target.startsWith('file:')) {
            openSharedFile(spot.target.slice('file:'.length));
        } else if (spot.target.startsWith('code:')) {
            openFile(spot.target.slice('code:'.length));
        } else {
            previewRequestCounter.current += 1;
            ideaPage.pick(spot.target);
            setPreviewRequest({ target: spot.target, noteNumber: null, id: previewRequestCounter.current, path: spot.path, app: spot.app ?? null });
            selectDock('preview');
            setPhoneTab('preview');
        }
    };
    const changeFilesMode = (mode: FilesMode) => {
        setFilesMode(mode);
        setFocusRequest(null);
    };
    const openOverview = () => {
        if (isIdea) {
            return;
        }
        setIsRailOpen(true);
        setPhoneTab('overview');
    };
    const selectPhoneTab = (id: PhoneTabId) => {
        setPhoneTab(id);
        const dockId = phoneDockIdFor(id);
        if (dockId !== null) {
            dock.setActiveId(dockId);
        }
        if (id === 'preview' && ideaPage.target !== null) {
            ideaPage.pick(ideaPage.target);
            requestPreviewTarget(ideaPage.target);
        }
    };
    // The frame has no tabs: an open output takes the place of the conversation there until the person goes back.
    const shownTab = isFrame || pane !== null ? phoneTabIdFor(activeDock?.id ?? null) : phoneTab;
    const isPhoneDockVisible = phoneDockIdFor(shownTab) !== null;
    const openAgentsPanel = (agentId?: string) => {
        setSelectedAgentId(agentId ?? null);
        selectDock('agents');
        setPhoneTab('agents');
    };
    const openAgentLog = (agent: ThreadAgent) => setLogTarget({ kind: 'url', id: agentLog.url({ thread: thread.id, agent: agent.id }), entryId: null, headline: agentTitle(agent) });
    const changesCount = diff?.filesCount ?? 0;
    useBoardRefresh(thread.id, loadedBoard, liveChildren);
    /** A sub-thread opens beside its parent from 900 px and as a page below; inside the frame and the phone's web view it is the page. */
    const openSubThread = (threadId: string) => {
        if (!showsChrome || !canOpenBesideParent()) {
            router.visit(showThread.url(threadId));

            return;
        }
        selectDock(subThreadPanelId(threadId));
    };
    const boardInConversation =
        board === null
            ? null
            : {
                  card: <ThreadBoardCard key={thread.id} board={board} threadId={thread.id} canDrive={canDrive} models={composer.models} liveChildren={liveChildren} onOpenBeside={showsChrome && isDesktop ? openSubThread : undefined} />,
                  anchorSequence: board.anchorSequence,
                  threadIds: board.rows.flatMap((row) => (row.threadId === null ? [] : [row.threadId])),
              };
    /** Opens a view on the thread that has what to check; the phone's app is told which one only when it is another thread. */
    const openPanel = (panel: 'preview' | 'files', threadId: string) => {
        const otherThreadId = threadId === thread.id ? undefined : threadId;
        if (panel === 'files') {
            openChanges(undefined, otherThreadId);

            return;
        }
        previewRequestCounter.current += 1;
        ideaPage.pick('app');
        setPreviewRequest({ target: otherThreadId === undefined ? 'app' : `thread:${otherThreadId}`, noteNumber: null, id: previewRequestCounter.current });
        selectDock('preview', filesMode, otherThreadId);
        setPhoneTab('preview');
    };
    const canManageQueued = canDrive && composer.state !== 'readonly' && composer.state !== 'disabled_closed' && composer.state !== 'legacy';
    const editLatestQueued = (): boolean => {
        const latest = latestEditable(queuedMessages);
        setEditingQueuedId(latest?.id ?? null);

        return latest !== undefined;
    };
    const renderQueued = (arriving: UnsentMessage[]) => (
        <QueuedMessages
            // The sub-thread board is a sibling with the thread's own id as its key.
            key={`queued-${thread.id}`}
            threadId={thread.id}
            messages={queuedMessages}
            arriving={arriving}
            viewer={{ name: myName }}
            // The waiting card already says what the queue waits for.
            queue={queue?.pause?.reason === 'blocked' && notice !== null ? { ...queue, pause: null } : queue}
            isWorking={composer.state === 'working'}
            isOnComputer={teleport.state === 'on_device'}
            canManage={canManageQueued}
            canRaiseDecision={isShared && queue?.pause?.reason !== 'decision'}
            editingId={editingQueuedId}
            onEditingChange={setEditingQueuedId}
        />
    );
    const workCards = (
        <>
            {composer.state === 'working' && steps.length > 0 && walkthrough?.isRecording !== true && <StepsCard steps={steps} />}
            <ChecklistCard items={checklist} threadId={thread.id} canTick={canDrive} showsNames={hasSharedWork} onOpenPanel={openPanel} />
        </>
    );

    // The note says what changed at the latest move to Yak.
    const noteSwitch = [...teleport.environmentSwitches].reverse().find((entry) => entry.to === 'Yak');

    const [notesVersion, setNotesVersion] = useState(0);
    const [apiRequestsVersion, setApiRequestsVersion] = useState(0);
    const notesWanted = !isEmbed && (activeDock !== null || comparedDecision !== null || messages.some((message) => message.noteSet));
    const notes = useThreadNotes(thread.id, notesWanted, notesVersion);
    const { isLayerOn } = useMultiplayer(thread);
    // A closed Preview stays loaded, so what it reports counts only while it shows.
    const variantsOnScreen = comparedDecision !== null || activeDock?.id === 'preview' ? shownVariants : null;
    /** Opens the pinned lines: a note on a removed line opens the diff, any other the file at its line. */
    const showNotePin = (number: number) => {
        const note = notes.notes.find((known) => known.number === number);

        if (note !== undefined && isSharedFileNote(note)) {
            openSharedFile(note.anchor.artifactId, number);

            return;
        }
        if (note !== undefined && isAppNote(note)) {
            openRunningApp(note.anchor.path, number, note.anchor.app);

            return;
        }
        if (note !== undefined && isApiResponseNote(note)) {
            if (note.anchor.requestId !== null) {
                openApiRequest(note.anchor.requestId, note.anchor.responseId, note.anchor.threadId ?? undefined, note.anchor.app ?? undefined);
            }

            return;
        }
        if (note === undefined || !isCodeNote(note)) {
            return;
        }
        if (note.anchor.side === 'old') {
            openChanges(note.anchor.path);

            return;
        }
        openFile(note.anchor.path, note.anchor.startLine);
    };

    const live = useLiveSnapshot();
    const joinChip = isEmbed || following !== null || live.threadId !== thread.id ? null : joinChipOf(live.state, members, myId, live.mine);
    // Following opens what the teammate has open whenever it changes, and ends when they leave the thread or every output.
    const followed = following === null || live.threadId !== thread.id ? null : followedSpot(live.state, members, following);
    const followedKey = followed === null || followed === 'gone' ? null : `${followed.spot.target}|${followed.spot.path ?? ''}|${followed.spot.app ?? ''}`;
    const isFollowedGone = followed === 'gone';
    const openedByFollow = useRef<string | null>(null);
    const followedPerson = following === null ? null : (members.find((member) => member.id === following) ?? null);
    useEffect(() => {
        if (following === null) {
            openedByFollow.current = null;

            return;
        }
        if (isFollowedGone) {
            setFollowing(null);

            return;
        }
        if (followed === null || followedKey === openedByFollow.current) {
            return;
        }
        openedByFollow.current = followedKey;
        if (isSameSpot(live.mine, followed.spot)) {
            return;
        }
        isFollowOpening.current = true;
        try {
            openSpot(followed.spot);
        } finally {
            isFollowOpening.current = false;
        }
        // The effect runs when the followed output changes; the closures it reads are the latest render's.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [following, followedKey, isFollowedGone]);
    const followPerson = (person: PersonRef): void => {
        openedByFollow.current = null;
        setFollowing((current) => (current === person.id ? null : (person.id as number)));
    };
    const joinPlaces = {
        threadId: thread.id,
        files: (sharedFiles ?? []).map((file) => ({ id: file.id, name: file.name })),
        subThreads: thread.preview.targets.map((target) => ({ threadId: target.threadId, title: target.title })),
    };

    const { only: onlyPullRequest, isFamily, threadIdOf, withoutPullRequest } = headerPullRequests;
    const isRecording = walkthrough?.isRecording ?? false;
    const reviewBar = hasReviewBar ? (
        <BarMergeMenu
            family={isFamily ? { pullRequests: familyPullRequests, threadIdOf, withoutPullRequest, address: reviews?.address } : null}
            only={onlyPullRequest === null ? null : { thread, pullRequest: onlyPullRequest, isRecording, canRecord: pullRequest !== null, subThreadId: pullRequest === null ? threadIdOf(onlyPullRequest.url) : undefined }}
        >
            <ReviewBar threadId={thread.id} reviews={reviews} onOpenReview={openReview} canDrive={canDrive} mergeAllMenuId={isDesktop || isIdea ? BAR_MENU : PHONE_PULL_REQUEST_MENU} />
        </BarMergeMenu>
    ) : null;
    const showConversation = () => {
        if (pane !== null) {
            openThreadInMain(thread.id);

            return;
        }
        selectDock(null);
        setPhoneTab('chat');
    };
    const panelProps: PanelProps = {
        thread,
        activeDockId: dockId,
        isIdea,
        notes,
        onShowNotePin: showNotePin,
        canDrive,
        notice,
        sharedFiles,
        decisions,
        shownVariants: variantsOnScreen,
        onShownVariantsChange: setShownVariants,
        onCompareVariants: isEmbed ? undefined : compareVariants,
        comparedDecisionId: comparedDecision?.id ?? null,
        walkthrough,
        researchReport,
        reviews,
        earlierWalkthroughCount: earlierWalkthroughs.length,
        request,
        board,
        coOwner,
        runDetails,
        milestones,
        runs,
        composerState: composer.state,
        composer,
        modelLabels,
        capacity,
        accountName: composer.accountName,
        environmentSwitch: teleport.environmentSwitches.at(-1) ?? null,
        stack,
        reloadStack,
        diff,
        isDiffLoading,
        filesMode,
        onFilesModeChange: changeFilesMode,
        focusRequest,
        changesOf,
        reviewFocus,
        reviewTarget,
        onOpenChanges: openChanges,
        onOpenFile: openFile,
        previewRequest,
        apiRequestsVersion,
        onAskYak: showsComposer && pane === null && !(isIdea && composer.state === 'readonly') ? (text) => { setHidesThread(false); setRestoredDraft({ text }); if (isPhone) { setPhoneTab('chat'); } } : undefined,
        appNotes: isEmbed ? null : (appNotes ?? null),
        onOpenSharedFile: isEmbed ? undefined : openSharedFile,
        onSelectView: (id) => selectDock(id),
        onShowConversation: showConversation,
        onCloseRail: isDesktop && isOverlayRail ? () => setIsRailOpen(false) : undefined,
        onAddSubThread: canAddSubThread ? () => setIsAddingSubThread(true) : undefined,
        follow: followedPerson === null || followed === null || followed === 'gone' ? null : { person: followedPerson, scrollY: followed.scrollY, onStop: () => setFollowing(null) },
        onPersonNavigate: (target, isPinned) => {
            setFollowing(null);
            if (target !== undefined) {
                ideaPage.pick(target, isPinned);
            }
        },
    };

    const handlers: ShowActionOptions['handlers'] = {
        selectView: (id) => selectDock(id),
        openChanges: () => openChanges(),
        showConversation,
        toggleOverview: () => (isDesktop ? setIsRailOpen((value) => !value) : openOverview()),
        addSubThread: () => setIsAddingSubThread(true),
        teleport: () => setIsTeleportOpen(true),
        openFile,
    };
    const pageHandlers = useRef(handlers);
    pageHandlers.current = handlers;
    const parent = breadcrumbParent(thread, stackParent);
    const labelOfPane = (id: string) => phoneTabs(DOCK_TAB_IDS).find((tab) => tab.id === id)?.label ?? 'View';
    const paneLabel = labelOfPane(pane ?? '');
    // The reviews of a thread come after the page, and its Review pane with them.
    const missingPane = pane === null || activeDock !== null || dockId === null || dockId === 'overview' || (dockId === 'review' && reviews === undefined) ? null : dockId;
    const teleportLabel = canTeleportThread(teleport) ? teleportLabelFor(teleport) : null;
    const previewTargets = thread.preview.targets.map((target) => ({ title: target.title, url: target.url }));
    const previewTargetsKey = JSON.stringify(previewTargets);
    const familyKey = JSON.stringify(familyPullRequests.map(({ url, state }) => ({ url, state })));
    const dockPanelKey = dockPanelIds.join(',');
    const hasChanges = diffTotals !== null;
    const parentId = parent?.id ?? null;
    const parentTitle = parent?.title ?? null;
    const boardCanStart = board?.canStart;
    const threadActions = useMemo(
        () => [
            ...threadDataActions({ id: thread.id, branch: thread.branch, previewUrl: thread.preview.url, previewTargets: JSON.parse(previewTargetsKey), pullRequestUrl: pullRequest?.url ?? null, familyPullRequests: JSON.parse(familyKey), board: boardCanStart === undefined ? null : { canStart: boardCanStart } }),
            ...showActions({
                threadId: thread.id,
                dockPanelIds: dockPanelKey === '' ? [] : dockPanelKey.split(','),
                hasChanges,
                parent: parentId === null || parentTitle === null ? null : { id: parentId, title: parentTitle },
                canAddSubThread,
                teleportLabel,
                hasOverview: !isIdea,
                handlers: {
                    selectView: (id) => pageHandlers.current.selectView(id),
                    openChanges: () => pageHandlers.current.openChanges(),
                    showConversation: () => pageHandlers.current.showConversation(),
                    toggleOverview: () => pageHandlers.current.toggleOverview(),
                    addSubThread: () => pageHandlers.current.addSubThread(),
                    teleport: () => pageHandlers.current.teleport(),
                    openFile: (path) => pageHandlers.current.openFile(path),
                },
            }),
        ],
        [thread.id, thread.branch, thread.preview.url, previewTargetsKey, pullRequest?.url, dockPanelKey, hasChanges, parentId, parentTitle, canAddSubThread, teleportLabel, familyKey, boardCanStart, isIdea],
    );
    useCommandPaletteActions(THREAD_GROUP, threadActions);

    const shownAutomation = automationCard && (automationCard.isActive || automationCard.canTurnOn) ? automationCard : null;
    // An empty draft puts the keyboard in the message field and leaves what is typed there.
    const automation = shownAutomation && (
        <div id={AUTOMATION_ID}>
            <AutomationCard key={shownAutomation.id} card={shownAutomation} onAskForChanges={canAddDetails && teleport.state !== 'on_device' ? () => setRestoredDraft({ text: '' }) : null} onFailedChange={setHasAutomationFailed} />
        </div>
    );
    const threadCards: Omit<ComponentProps<typeof ThreadCards>, 'part'> = {
        reviewBar,
        failedStartBar,
        connectionRequests,
        page: { thread, composer, question, card, repositoryQuestion, earlyWarning, coOwner, stopped, actions, isExpiredCoOwnerStop, request, ciChecks, claudeWait, canDrive, existingWorkRun, linearIssueCheck },
        automation: isLegacy ? automation : null,
        onOpenChanges: () => openChanges(),
        onMove: () => setIsMoving(true),
        onShowLog: latestRun === undefined ? null : () => setLogTarget({ kind: 'run', id: latestRun.runId, entryId: null, headline: thread.title }),
    };
    const restCards = <ThreadCards {...threadCards} part="rest" isInline={areCardsInline} />;
    const siblingTabs = showsChrome && thread.parentThreadId !== null && <SiblingTabs stack={stack} currentId={thread.id} className={isLeadInline ? '-mx-3' : undefined} />;
    const briefCard = brief !== null && stackParent !== null && <ChildBriefCard key={`brief-${thread.id}`} brief={brief} parentTitle={stackParent.title} modelLabel={brief.model === null ? null : (modelLabels[brief.model] ?? brief.model)} isInline={isLeadInline} />;
    const questionCards = hasQuestions && (
        <QuestionCards key={thread.id} isPinned={isQuestionPinned} onPinChange={isPhone || isLegacy ? null : setPinChoice} hasPictures={isQuestionOpen && hasPictures(question?.questions ?? [])} hasBoth={hasQuestionCard && openQuestions.length > 0}>
            <ThreadCards {...threadCards} part="question" onFormStatusChange={setFormStatus} />
            {openQuestionCards}
        </QuestionCards>
    );
    const lineWords = answerLineWords({ questions: isQuestionOpen ? (question?.questions ?? []) : [], status: formStatus, repositoryQuestion: hasQuestionCard ? repositoryQuestion : null, openQuestions, automation: shownAutomation === null || shownAutomation.isActive ? null : { name: shownAutomation.name, hasFailed: hasAutomationFailed } });
    const lineCardId = hasQuestions ? QUESTIONS_ID : AUTOMATION_ID;

    return (
        <LinearMentions mentions={linearMentions ?? null} threadId={thread.id}>
        <OpenSubThreadContext.Provider value={openSubThread}>
        <OpenApiRequestContext.Provider value={openApiRequest}>
        <OpenPreviewPageContext.Provider value={isEmbed ? null : openPreviewPage}>
        <ReviewCodeProvider value={reviewCodeActions}>
        <ThreadReviewsProvider value={reviews}>
        <PullRequestFlowProvider thread={thread} links={familyPullRequests.length > 0 ? familyPullRequests : pullRequest === null ? [] : [pullRequest]}>
        <AgentsProvider threadId={thread.id} canDrive={canDrive} loaded={agents} live={liveAgents} feed={agentFeed} liveChildren={liveChildren} selectedId={selectedAgentId} onSelect={setSelectedAgentId} openPanel={openAgentsPanel} openFullLog={openAgentLog}>
            <Head title={thread.title} />
            {isEmbed && <EmbedAgentsReporter />}
            {isFrame && <PanelFrameBridge threadId={thread.id} onBack={activeDock === null ? null : showConversation} />}
            {isFrame && <PanelFrameHeader thread={thread} stack={stack} parentTitle={stackParent?.title ?? null} takenOver={takenOver} onBack={activeDock === null ? null : showConversation} following={following} onFollow={followPerson} />}

            {pane !== null && <PaneWindowHeader
                threadId={thread.id}
                title={thread.title}
                label={activeDock?.label ?? labelOfPane(missingPane ?? pane)}
                back={dockId === null || dockId === pane ? null : { label: paneLabel, onBack: () => dock.setActiveId(pane === 'overview' ? null : pane) }}
                isOffline={linkKind === 'offline'}
            />}
            {showsChrome && <ThreadHeader
                page={{ thread, canDrive, diffTotals, pullRequest, publishWarning, walkthrough, notice, composer, stackParent, request, actions, coOwner, stopped, familyPullRequests, reviews, familyLinearIssues, board, openQuestions, question, hasFailed, isPausedForUpdate, teleport }}
                dockPanels={dockPanels}
                activeDock={activeDock}
                diff={diff}
                subThreadCount={subThreadCount}
                isRailOpen={isRailOpen}
                onSelectDock={(id) => selectDock(id)}
                onToggleRail={() => setIsRailOpen((value) => !value)}
                onOpenChanges={() => openChanges()}
                onMove={() => setIsMoving(true)}
                onTeleport={() => setIsTeleportOpen(true)}
                isQueued={isQueued}
                ownRequest={ownState?.state === 'merged' ? null : ownRequest}
                takenOver={takenOver}
                failedStepLabel={failedStepReason(progress?.steps.find((step) => step.state === 'failed')?.label ?? null)}
                isLegacy={isLegacy}
                isIdea={isIdea}
                hasIdeaPage={isIdea && ideaPageOf(sharedFiles) !== null}
                following={following}
                onFollow={followPerson}
            />}
            {pane === null && <FailedStepStrip notice={notice} threadId={thread.id} readonly={composer.state === 'readonly'} />}
            {pane === null && <AccessRequestCard threadId={thread.id} accessRequests={accessRequests} />}
            {isEmbed && <ChildParentBanner thread={thread} parent={stackParent} />}
            {!isLeadInline && siblingTabs}
            {showsChrome && !isComposerFocused && <ThreadPhoneTabs registeredDockIds={dockPanelIds} active={phoneTab} isWorking={thread.runnerState === 'busy'} changesCount={changesCount} isIdea={isIdea} hasNewPage={ideaPage.hasNewPage} onSelect={selectPhoneTab} />}
            {showsChrome && isPhoneDockVisible && <ClaudeWorkingStrip thread={thread} onOpenChat={() => setPhoneTab('chat')} />}

            {/* Clipped, not hidden: a hidden row still scrolls sideways to the closed rail when something in it is brought into view. */}
            <div ref={splitRow} className="group/split relative flex min-h-0 min-w-0 flex-1 lg:overflow-clip" style={{ '--conversation-width': conversationWidthCss(showsChrome ? conversationWidth : DEFAULT_CONVERSATION, railWidth) } as CSSProperties}>
                {pane === 'overview' && activeDock === null && missingPane === null && (
                    <div className="min-w-0 flex-1 overflow-y-auto bg-app" data-testid="pane-window-overview">
                        <div className="mx-auto w-full max-w-[640px]"><Overview {...panelProps} /></div>
                    </div>
                )}
                {missingPane !== null && <PaneWindowEmpty threadId={thread.id} label={labelOfPane(missingPane)} />}
                <div
                    className={pane !== null ? 'hidden' : cn('min-w-0 flex-1 flex-col bg-app lg:flex', isEmbed || shownTab === 'chat' ? 'flex' : 'hidden', !isEmbed && 'lg:flex-[1_1_0px] lg:transition-[flex-grow,flex-basis,margin] lg:duration-280 lg:ease-(--ease-out-quart) lg:motion-reduce:transition-none', !isEmbed && activeDock !== null && 'lg:flex-[0_0_var(--conversation-width)] lg:group-data-resizing/split:transition-none', isThreadHidden && 'lg:-ml-[var(--conversation-width)]')}
                    inert={isThreadHidden}
                    data-testid="thread-conversation"
                >
                    {!isLeadInline && briefCard}
                    <div className="px-4 py-3 empty:hidden sm:px-8">
                        <ContinuedFromNotice teleport={teleport} />
                    </div>
                    {isLegacy ? <LegacyConversation messages={messages} answers={legacyAnswers} milestones={milestones} onOpenLog={(taskId) => setLogTarget({ kind: 'task', id: taskId, entryId: null, headline: thread.title })} /> : <Conversation lead={isLeadInline && <>{siblingTabs}{briefCard}</>} holds={holds} canAddDetails={canAddDetails} sandboxState={thread.sandboxState} isWaitingForRepository={card === 'repository_question'} runs={runs} milestones={milestones} walkthroughStartAt={walkthroughStartAt} walkthroughStartNumber={walkthroughStartNumber} onOpenRunLog={(runId) => setLogTarget({ kind: 'run', id: runId, entryId: null, headline: thread.title })} working={composer.state === 'working'} isClaudeWaiting={claudeWait !== null} isQueued={isQueued} modelLabels={modelLabels} threadId={thread.id} title={thread.title} repo={thread.repo} branch={thread.branch} messages={conversation} serverMessages={messages} lastReadSequence={lastReadSequence} walkthrough={walkthrough} earlierWalkthroughs={earlierWalkthroughs} researchReport={researchReport} sharedFiles={sharedFiles} isTeamThread={thread.visibility === 'team'} canShareFiles={canDrive && (thread.visibility === 'team' || thread.isOwner)} localTurns={localTurnStints} notice={notice} readonly={composer.state === 'readonly'} environmentNote={noteSwitch === undefined || teleport.environmentNote === null ? null : { text: teleport.environmentNote, ...noteSwitch }} environmentSwitches={teleport.environmentSwitches} pullRequestCount={thread.pullRequestCount} reviewEvents={reviews?.events} reviewAddress={reviews?.address} lastActivityAt={thread.lastActivityAt} onLinkChange={setLinkKind} onAgentsChange={(agents, children, feed) => { setLiveAgents(agents); setLiveChildren(children); setAgentFeed(feed); }} onLiveStepsChange={setLiveSteps} onEditUnsent={(text) => setRestoredDraft({ text })} onOpenChanges={openChanges} unread={latchedRecap !== null && latchedRecap.afterSequence !== null && latchedRecap.since !== null ? { afterSequence: latchedRecap.afterSequence, since: latchedRecap.since } : null} onUnreadLineChange={setIsUnreadLineShown} onNotesChange={setNotesVersion} onApiRequestsChange={setApiRequestsVersion} onDecisionsChange={setDecisions} shownVariants={variantsOnScreen} onCompareVariants={isEmbed ? undefined : compareVariants} canAnswerDecisions={!isEmbed} board={boardInConversation} work={<>{workCards}{automation}</>} renderQueued={isEmbed ? undefined : renderQueued} notes={notes.notes} isLayerOn={isLayerOn && !isEmbed} onShowNotePin={isEmbed ? undefined : showNotePin} onOpenSharedFile={isEmbed ? undefined : openSharedFile} onOpenIdeaPage={isIdea ? (fileId, version) => openSharedFile(fileId, undefined, version) : undefined} onSuggestionsChange={hasChips ? setSuggestions : undefined} isFooterPinned={isQuestionPinned} footerLine={lineWords !== null && <AnswerLine key={`${thread.id}:${isPhone}`} words={lineWords} cardId={lineCardId} />} footer={<>{areCardsInline && <div className="flow-root" data-rests-at-top={opensAtRecap ? '' : undefined}>{recapCard !== null && <div className={cn('mx-auto my-3 max-w-[760px]', !isPhone && 'flex max-h-44 flex-col')}>{recapCard}</div>}{restCards}</div>}{questionCards}</>} />}
                    {/* An older thread has no scrolling conversation to hold the questions, so they stand above the composer. */}
                    {isLegacy && hasQuestions && <div className="max-h-[60dvh] shrink-0 overflow-y-auto px-4 pb-3 sm:px-8">{questionCards}</div>}
                    {!areCardsInline && restCards}
                    {/* The recap shrinks to its smallest height before the cards above it lose any room: their buttons matter more. */}
                    {!areCardsInline && recapCard !== null && (
                        <div className="flex max-h-[max(40dvh,11rem)] min-h-44 shrink-[9999] flex-col px-4 pb-2 sm:px-8">
                            <div className="mx-auto flex min-h-0 w-full max-w-[760px] flex-col">{recapCard}</div>
                        </div>
                    )}
                    {!isEmbed && closedInfo !== null && (
                        <div className="px-4 pb-4 sm:px-8">
                            <ClosedCard threadId={thread.id} closedInfo={closedInfo} isMerged={familyPullRequests.length > 0 ? familyPullRequests.every((link) => link.state === 'merged') : pullRequest?.state === 'merged'} />
                        </div>
                    )}
                    {settingsStop !== null && settingsStop !== undefined && (
                        <div className="px-4 sm:px-8">
                            <p className="mx-auto mt-0 mb-2 flex max-w-[760px] items-center gap-1.5 px-1 text-[12px] leading-4 text-muted" data-testid="settings-stopped-line">
                                <span className="size-1.5 shrink-0 rounded-full bg-fail" aria-hidden />
                                Yak is stopped: Claude’s settings changed.
                            </p>
                        </div>
                    )}
                    <div className="mx-auto w-full max-w-[884px] px-4 pb-2 empty:hidden max-lg:px-3.5 lg:px-8">
                        <TeleportNotice thread={thread} teleport={teleport} onShowCommand={() => setIsTeleportOpen(true)} />
                    </div>
                    {showsComposer && <ThreadProjectNotices threadId={thread.id} canSend={canDrive && composer.state === 'idle' && teleport.state !== 'on_device'} canDrive={canDrive} />}
                    {hasChips && <SuggestionChips suggestions={suggestions} onPick={(text) => setRestoredDraft({ text })} />}
                    {teleport.state === 'on_device' ? <TeleportCard teleport={teleport} onTeleport={() => setIsTeleportOpen(true)} /> : showsComposer && <ThreadComposer onBeforeFocus={revealThread} isSlim={isQuestionOpen || isShortWindow} onFocusChange={setIsComposerFocused} joinChip={joinChip === null ? null : <JoinThemChip people={joinChip.people} place={placeOf(joinChip.target, joinPlaces)} onJoin={() => openSpot(live.state.where[joinChip.people[0].id as number].spot as Spot)} />} stopRequester={runs.filter((run) => run.isActive).at(-1)?.requester ?? null} liveSteps={liveSteps} slashCommands={slashCommands} isWaitingForRepository={card === 'repository_question'} thread={thread} composer={composer} queuedCount={waitingCount} onEditLatestQueued={canManageQueued ? editLatestQueued : undefined} isAnsweringQuestion={isQuestionOpen} queue={queue} notice={notice} teleportState={teleport.state} isOffline={linkKind === 'offline'} restoredDraft={restoredDraft} request={request} onAddSubThread={canAddSubThread ? () => setIsAddingSubThread(true) : undefined} />}
                </div>

                {!isEmbed && <ThreadDockPanel active={activeDock} isPhoneVisible={isPhoneDockVisible} panelProps={{ ...panelProps, sharedFiles: ideaPage.previewFiles }} onClose={isIdea && activeDock?.id === 'preview' ? closePicture : () => selectDock(null)} closeLabel={isIdea && activeDock?.id !== 'preview' && !isPictureClosed ? 'Back to the picture' : undefined} closedPicture={isIdea && isDesktop ? { hasNew: ideaPage.hasNewPage, onShow: reopenPicture } : null} isThreadHidden={isThreadHidden} isAlone={pane !== null} needsYou={request.status.key === 'needs_you' || question !== null || (ownRequest !== null && ownState?.state !== 'merged') || openQuestions.some(({ forName }) => forName === null) || board?.rows.some(({ state }) => state === 'needs_you') === true} onHideThread={setHidesThread} resizeHandle={showsChrome && isDesktop && !isThreadHidden && <ConversationResizeHandle row={splitRow} width={conversationWidth} beside={railWidth} onChange={chooseConversationWidth} />} />}

                {showsChrome && !isIdea && <aside
                    aria-label="Overview"
                    aria-hidden={isRailHidden || undefined}
                    inert={isRailHidden}
                    className={cn(
                        'w-full shrink-0 flex-col bg-app',
                        phoneTab === 'overview' ? 'flex' : 'hidden',
                        // An opening view starts to grow after the conversation starts to shrink; the margin takes the room in between, so the rail stays at the edge.
                        'lg:ml-auto',
                        'lg:flex lg:overflow-hidden lg:transition-[width,opacity,transform,box-shadow] lg:duration-280 lg:ease-(--ease-out-quart) lg:motion-reduce:transition-none',
                        isOverlayRail
                            ? 'lg:absolute lg:inset-y-0 lg:right-0 lg:z-20 lg:w-[312px]'
                            : isRailOpen
                              ? 'lg:w-[312px]'
                              : 'lg:w-0',
                        isOverlayRail && isRailOpen && 'lg:shadow-[-14px_0_30px_-18px_rgb(0_0_0/0.35)]',
                        isRailOpen ? 'lg:translate-x-0 lg:opacity-100' : isOverlayRail ? 'lg:translate-x-full lg:opacity-0' : 'lg:opacity-0',
                    )}
                    data-testid="thread-sidebar"
                    data-open={isRailOpen}
                >
                    <div className="flex min-h-0 w-full flex-1 flex-col overflow-y-auto lg:w-[312px] lg:shrink-0 lg:border-l lg:border-hair">
                        <Overview {...panelProps} />
                    </div>
                </aside>}
            </div>

            <MoveRepositoryDialog threadId={thread.id} targets={actions.moveTargets} open={isMoving} onOpenChange={setIsMoving} />
            <RunLogOverlay threadId={thread.id} target={logTarget} runs={runLogs} onSelectRun={setLogTarget} isLive={logTarget?.kind === 'run' && runs.find((run) => run.runId === logTarget.id)?.isActive === true} onClose={() => setLogTarget(null)} />
            {!isEmbed && isAddingSubThread && stack !== null && (
                <AddChildDialog threadId={thread.id} parentTitle={thread.title} stack={{ models: stack.models, parentAccountName: stack.parentAccountName, maxChildren: stack.maxChildren, awake: stack.limit.awake, limit: stack.limit.current, childCount: stack.children.length }} onClose={() => setIsAddingSubThread(false)} onAdded={() => { reloadStack(); openOverview(); }} />
            )}
            {comparedDecision !== null && <CompareWindow thread={thread} decision={comparedDecision} sharedFiles={sharedFiles} notes={notes} isLayerOn={isLayerOn} isWorking={composer.state === 'working'} onShownChange={setShownVariants} onClose={() => setComparedDecisionId(null)} />}
            <TeleportDialog thread={thread} teleport={teleport} open={isTeleportOpen} onOpenChange={setIsTeleportOpen} />
        </AgentsProvider>
        </PullRequestFlowProvider>
        </ThreadReviewsProvider>
        </ReviewCodeProvider>
        </OpenPreviewPageContext.Provider>
        </OpenApiRequestContext.Provider>
        </OpenSubThreadContext.Provider>
        </LinearMentions>
    );
}

Show.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
