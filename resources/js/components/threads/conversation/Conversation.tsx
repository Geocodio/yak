import { router, usePage, usePoll } from '@inertiajs/react';
import { ArrowDown } from 'lucide-react';
import { cn } from '@geocodio/console-ui';
import { ConversationSkeleton } from '@/components/threads/conversation/ConversationSkeleton';
import { Fragment, memo, useCallback, useEffect, useMemo, useRef, useState, type ComponentProps, type ReactNode } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { TerrainFieldHost, TerrainFieldLayer } from '@/components/terrain/TerrainField';
import type { ActionRun } from '@/types/async';
import type { MediaItem } from '@/types/tasks';
import type { PersonRef } from '@/types/people';
import { placeByTime } from '@/components/threads/reviews/reviewWords';
import type { AddressPlan, AddressRound, ReviewAddress, ReviewEvent, ReviewTab } from '@/types/reviews';
import type { FeedbackEvent } from '@/types/feedback';
import type { EarlierWalkthrough, LocalTurnsData, ResearchReport, SettingsStop, SharedFile, StepHold, ThreadMessage, ThreadMilestone, ThreadNotice as ThreadNoticeData, ThreadResearchReport, ThreadRunSummary, ThreadWalkthrough } from '@/types/threads';
import { useEmbed, useEmbedMessage, useEmbedUnsent } from '@/embed/useEmbed';
import { visibleOutbox } from '@/embed/outboxSource';
import type { UnsentMessage as UnsentMessageData } from '@/threads/outbox/outbox';
import { useSame, useSameCallback } from '@/lib/useSame';
import { outbox, useUnsentMessages } from '@/threads/outbox/useOutbox';
import type { LinkState } from '@/threads/realtime/catchUpRunner';
import { AgentContinuedRow, AgentItemCard } from './AgentCard';
import { ChildCard } from './ChildCard';
import { ActionRow } from './ActionRow';
import { CommentMessage } from './CommentMessage';
import { ArmedMergeCard } from './ArmedMergeCard';
import { PublicLimitCard } from './PublicLimitCard';
import { DecisionCard, DecisionOutcomeRow, VariantsCard } from './DecisionCard';
import { chooseDecision, pickVariant, refusalOf, withdrawDecision } from '@/threads/decisions/decisionsApi';
import { variantFiles } from '@/threads/decisions/decisionWords';
import type { DecisionChoiceKey, ShownVariants, ThreadDecision, VariantKey } from '@/types/thread-decisions';
import { ChildResultRow } from './ChildResultRow';
import { SeparateThreadCard } from './SeparateThreadCard';
import { StackMessageRow } from './StackMessageRow';
import { StepsLine } from './StepsLine';
import { useFoldedEntries } from './useFoldedEntries';
import { nextStreamingLatch } from './nextStreamingLatch';
import { shouldShowWaitingRow, WAITING_ROW_DELAY_MS } from './shouldShowWaitingRow';
import { threadSetup, WAITING_ROW_AFTER_SENT_MS, waitingView } from './threadStart';
import { ThreadSetupBand } from './ThreadSetupBand';
import { ConnectionStrip } from './ConnectionStrip';
import { LocalTurnsFold } from './LocalTurnsFold';
import { SendFailure } from './SendFailure';
import { ClaudeBackRow } from './ClaudeBackRow';
import { retryingWords } from './claudeApiWords';
import { CollapsingWaitingRow, type WaitingRowView } from './WaitingRow';
import { UnsentMessage } from './UnsentMessage';
import { useStickToBottom } from './useStickToBottom';
import { ask as askRepositoryAccess, check as checkRepositoryAccess } from '@/routes/threads/repository-access';
import { useMissingRequests } from '@/threads/api-requests/useMissingRequests';
import { ApiRequestsCard } from './ApiRequestsCard';
import { RepositoryCard } from './RepositoryCard';
import { ClaudeMessage } from './ClaudeMessage';
import { ReviewCommentsContext } from './RunSummaryCard';
import { SharedImagesContext } from '@/components/Prose';
import { DayDivider } from './DayDivider';
import { UnreadDivider } from './UnreadDivider';
import { unreadPosition } from '@/threads/recap/unreadPosition';
import { EditsBlock } from './EditsBlock';
import type { ConversationEntry } from './mergeConversation';
import { useConversation } from './useConversation';
import { PersonMessage } from './PersonMessage';
import { decisionTextOf } from '@/components/projects/thread/decisionText';
import { KeepAsDecision } from '@/components/projects/thread/KeepAsDecision';
import { AllowancesEndedRow } from '../holds/AllowancesEndedRow';
import { AutoModeOffRow } from '../holds/AutoModeOffRow';
import { SettingsStopCard } from '../holds/SettingsStopCard';
import { HeldStep } from '../holds/HeldStepCard';
import { ReviewTurnMessage } from './ReviewTurnMessage';
import { reviewTurnsOf } from './reviewTurns';
import { useThreadReviews } from '@/threads/panels/review/reviewFocus';
import { PinnedRequest } from './PinnedRequest';
import { endsPinnedRequest, isPinnableRequest } from './pinnedRequestRules';
import { SandboxMemoryNotice } from './SandboxMemoryNotice';
import { PullRequestChips } from './PullRequestChip';
import { MilestoneRow } from './MilestoneRow';
import { RunFooter } from './RunFooter';
import { RunLogButton } from './RunLogButton';
import { runOfReply } from './runOfReply';
import { latestEntryKey } from './latestEntryKey';
import { placeRunFooters } from './placeRunFooters';
import { EnvironmentNoteCard } from './EnvironmentNoteCard';
import { FeedbackAnnouncer, FeedbackEntry } from './FeedbackEntry';
import { AddressPlanLine, AddressRoundLine, ReviewEventLine } from './ReviewEventLine';
import { ReviewResultCard } from './review/ReviewResultCard';
import { useReviewCards } from './review/useReviewCards';
import { SideSwitchDivider } from './SideSwitchDivider';
import { CompactionDivider } from './CompactionDivider';
import { switchPosition } from './switchPosition';
import { ThreadNotice } from './ThreadNotice';
import { ToolSteps } from './ToolSteps';
import { EarlierWalkthroughCard, WalkthroughCard, WalkthroughRecordingRow } from './WalkthroughCard';
import { placeWalkthroughs } from './placeWalkthroughs';
import { ResearchReportCard } from './ResearchReportCard';
import { SharedFilesCard, SharedFileUpdates } from './SharedFilesCard';
import { IdeaPageLine } from '@/components/ideas/screen/IdeaPageLine';
import { suggestionsOf } from '@/components/ideas/screen/ideaScreen';
import { placeFileUpdates, placeSharedFiles, type FileUpdate } from '@/components/threads/files/sharedFiles';
import type { ConversationItem } from './conversationItem';
import { placeContinuedRows } from './placeContinuedRows';
import type { AgentFeed } from '@/threads/panels/agents/buildAgentConversation';
import { useAgents } from '@/threads/panels/agents/AgentsContext';
import { continuedByRun } from '@/threads/panels/agents/agentsState';
import type { ThreadAgent } from '@/types/thread-agents';
import type { ThreadEventState } from '@/types/thread-events';
import type { SharedProps } from '@/types/shared';
import type { ThreadNote } from '@/types/thread-notes';

/** What the decision rows of the conversation need from the page: the files, who may answer, and the answers themselves. */
type DecisionRows = {
    canAnswer: boolean;
    /** False while one person works alone; names are left out then. */
    isShared: boolean;
    isWorking: boolean;
    sharedFiles: SharedFile[];
    choose: (decision: ThreadDecision, choice: DecisionChoiceKey) => Promise<string | null>;
    withdraw: (decision: ThreadDecision) => Promise<string | null>;
    pick: (decision: ThreadDecision, kind: VariantKey | 'mix', text?: string) => Promise<string | null>;
    onShowVariant?: (fileId: string) => void;
    shown: ShownVariants | null;
    onCompare?: (decision: ThreadDecision) => void;
    viewVariant: (decision: ThreadDecision, variant: VariantKey) => void;
};

/** Rows between this thread and its sub-threads; one right after another sits closer. */
const isLiveLine = (entry: ConversationEntry): boolean => entry.type === 'event' && entry.item.isLive === true;
const isStackRow = (entry: ConversationEntry | undefined): boolean => entry?.type === 'event' && (entry.item.kind === 'stackMessage' || entry.item.kind === 'childResult');

/** One array for a page without held steps, so the projection is not run again for a new empty one. */
const NO_HOLDS: StepHold[] = [];

/** Memoized, as every row below: a live event comes many times a second and changes one row. Its props must keep their identity. */
const EventRow = memo(function EventRow({ missingRequests = null, canAddDetails = true, isAnnounced = false, isLastMove = false, item, canDrive, isLast, threadId, modelLabels, onOpenChanges, requester = null, decisions = null, isStacked = false, showsModel = false, onToggle }: { missingRequests?: Set<string> | null; canAddDetails?: boolean; isAnnounced?: boolean; isLastMove?: boolean; isStacked?: boolean; showsModel?: boolean; onToggle?: (key: string) => void; decisions?: DecisionRows | null; requester?: PersonRef | null; onOpenChanges?: (path?: string) => void; modelLabels: Record<string, string>; item: ConversationItem; canDrive: boolean; isLast: boolean; threadId: string }) {
    if (item.kind === 'child') {
        return <ChildCard item={item} canDrive={canDrive} />;
    }

    if (item.kind === 'action') {
        return item.action && item.at ? <ActionRow action={item.action} at={item.at} isLastMove={isLastMove} /> : null;
    }

    if (item.kind === 'compaction') {
        return item.compaction ? <CompactionDivider compaction={item.compaction} /> : null;
    }

    if (item.kind === 'claudeBack') {
        return item.claudeBack ? <ClaudeBackRow back={item.claudeBack} at={item.at ?? null} /> : null;
    }

    // A compaction that runs and a new try of Claude Code show in the waiting row.
    if (item.kind === 'compacting' || item.kind === 'apiRetry') {
        return null;
    }

    if (item.decision !== undefined && decisions !== null && (item.kind === 'decision' || item.kind === 'decisionVariants' || item.kind === 'decisionOutcome')) {
        const decision = item.decision;

        if (item.kind === 'decision') {
            return <DecisionCard decision={decision} canAnswer={decisions.canAnswer} onChoose={(choice) => decisions.choose(decision, choice)} onWithdraw={() => decisions.withdraw(decision)} />;
        }

        if (item.kind === 'decisionVariants') {
            return <VariantsCard decision={decision} files={variantFiles(decision, decisions.sharedFiles)} canAnswer={decisions.canAnswer} isWorking={decisions.isWorking} onPick={(kind, text) => decisions.pick(decision, kind, text)} onShowVariant={decisions.onShowVariant} shown={decisions.shown} onCompare={decisions.onCompare === undefined ? undefined : () => decisions.onCompare?.(decision)} />;
        }

        return <DecisionOutcomeRow decision={decision} isShared={decisions.isShared} onView={(variant) => decisions.viewVariant(decision, variant)} />;
    }

    if (item.kind === 'armedMerge') {
        return item.armedMerge ? <ArmedMergeCard armed={item.armedMerge} threadId={threadId} canAct={canDrive} /> : null;
    }

    if (item.kind === 'allowancesEnded') {
        return item.allowancesEnded ? <AllowancesEndedRow ended={item.allowancesEnded} at={item.at ?? null} /> : null;
    }

    if (item.kind === 'autoModeOff') {
        return item.autoModeOff ? <AutoModeOffRow off={item.autoModeOff} at={item.at ?? null} /> : null;
    }

    if (item.kind === 'hold') {
        return item.hold ? <HeldStep hold={item.hold} otherHolds={item.otherHolds} threadId={threadId} isAnnounced={isAnnounced} /> : null;
    }

    if (item.kind === 'separateThread') {
        return item.separateThread ? <SeparateThreadCard card={item.separateThread} /> : null;
    }

    if (item.kind === 'publicLimit') {
        return item.publicLimit ? <PublicLimitCard limit={item.publicLimit} canAnswer={canDrive && canAddDetails && item.isLatest === true} isAnnounced={isAnnounced} /> : null;
    }

    if (item.kind === 'comment') {
        return item.comment && item.at ? <CommentMessage comment={item.comment} at={item.at} /> : null;
    }

    if (item.kind === 'childResult') {
        return <ChildResultRow item={item} isStacked={isStacked} />;
    }

    if (item.kind === 'stackMessage') {
        return <StackMessageRow item={item} isStacked={isStacked} />;
    }

    if (item.kind === 'apiRequests') {
        return item.apiRequests ? <ApiRequestsCard card={item.apiRequests} threadId={threadId} missing={missingRequests} /> : null;
    }

    if (item.kind === 'repository') {
        const repositoryId = item.repository?.id ?? null;
        const send = (method: 'patch' | 'post', suffix: string, data: Record<string, string>) =>
            router[method](`/threads/${threadId}/repositories/${repositoryId}${suffix}`, data, { preserveScroll: true, preserveState: true });
        const canAct = canDrive && repositoryId !== null;

        // No Remove: the backend has no destroy route for a thread repository.
        return (
            <RepositoryCard
                item={item}
                threadId={threadId}
                onAsk={canDrive ? (repo) => router.post(askRepositoryAccess.url(threadId), { repo }, { preserveScroll: true, preserveState: true }) : undefined}
                onCheckAgain={canDrive ? (repo) => router.post(checkRepositoryAccess.url(threadId), { repo }, { preserveScroll: true, preserveState: true }) : undefined}
                onRetrySetup={canAct ? () => send('post', '/retry', {}) : undefined}
                onMakeContextOnly={canAct ? () => send('patch', '', { role: 'context' }) : undefined}
            />
        );
    }

    if (item.kind === 'agent' && item.toolUseId !== undefined) {
        return <AgentItemCard toolUseId={item.toolUseId} fallbackTitle={item.text ?? 'Agent'} />;
    }

    if (item.kind === 'tools') {
        return <ToolSteps item={item} live={item.running === true && isLast} />;
    }

    return item.kind === 'edits' ? <EditsBlock item={item} onOpenChanges={onOpenChanges} /> : <ClaudeMessage item={item} showsModel={showsModel} modelLabels={modelLabels} requester={requester} onToggle={onToggle === undefined ? undefined : () => onToggle(item.key)} />;
});

/** The steps of one turn as one line, with the footer of its run inside it. `runningLog` is there only for the live line. */
const StepsRow = memo(function StepsRow({ item, run, retryNumber, modelLabels, canDrive, threadId, onToggle, onOpenChanges, onOpenRunLog, runningLog }: { item: ConversationItem; run?: ThreadRunSummary; retryNumber?: number; modelLabels: Record<string, string>; canDrive: boolean; threadId: string; onToggle: (key: string) => void; onOpenChanges?: (path?: string) => void; onOpenRunLog?: (runId: string) => void; runningLog: ReactNode }) {
    return (
        <StepsLine
            item={item}
            prefix={retryNumber === undefined ? '' : `Retry ${retryNumber} · `}
            onToggle={() => onToggle(item.key)}
            renderMember={(member, isLast) => <EventRow item={member} isLast={isLast && item.isLive === true} modelLabels={modelLabels} canDrive={canDrive} threadId={threadId} onOpenChanges={onOpenChanges} />}
        >
            {run !== undefined && onOpenRunLog !== undefined && <RunFooter modelLabels={modelLabels} summary={run} milestones={[]} isInLine onOpenLog={() => onOpenRunLog(run.runId)} />}
            {runningLog}
        </StepsLine>
    );
});

const PersonRow = memo(function PersonRow({ threadId, isNewestToKeep, ...message }: Omit<ComponentProps<typeof PersonMessage>, 'footer'> & { threadId: string; isNewestToKeep: boolean }) {
    return <PersonMessage {...message} footer={<KeepAsDecision message={message.message} threadId={threadId} isNewest={isNewestToKeep} />} />;
});

const RunFooterRow = memo(function RunFooterRow({ run, onOpenRunLog, ...footer }: { run: ThreadRunSummary; onOpenRunLog?: (runId: string) => void } & Pick<ComponentProps<typeof RunFooter>, 'modelLabels' | 'retryNumber' | 'milestones'>) {
    return <RunFooter {...footer} summary={run} onOpenLog={() => onOpenRunLog?.(run.runId)} />;
});

const NO_MILESTONES: ThreadMilestone[] = [];

/** Items Claude writes: the first of them ends a thread's setup. */
const claudeKinds = new Set<ConversationItem['kind']>(['text', 'thinking', 'tools', 'edits', 'agent', 'steps']);

/** A review event, or the plan or a round of addressing the feedback, placed in the conversation by its time. */
type ConversationReviewEntry = ReviewEvent | { kind: 'address_plan'; key: string; at: string; plan: AddressPlan } | { kind: 'address_round'; key: string; at: string; round: AddressRound } | { kind: 'feedback'; key: string; at: string; event: FeedbackEvent; tab: ReviewTab };

export function Conversation({ lead = null, holds = NO_HOLDS, canAddDetails = true, working = false, isClaudeWaiting = false, isQueued = false, modelLabels: loadedModelLabels = {}, threadId, repo, branch, messages: loadedMessages, walkthrough = null, earlierWalkthroughs = [], researchReport = null, sharedFiles: loadedSharedFiles = [], isTeamThread = false, canShareFiles = false, localTurns = [], notice, readonly, pullRequestCount = 0, reviewEvents = [], reviewAddress, lastActivityAt = null, environmentNote = null, environmentSwitches = [], lastReadSequence = null, runs: loadedRuns = [], milestones: loadedMilestones = [], walkthroughStartAt = null, walkthroughStartNumber = null, onOpenRunLog: openRunLog, onLinkChange, onAgentsChange, onLiveStepsChange, onEditUnsent, onOpenChanges: openChanges, footer = null, isFooterPinned = false, footerLine = null, isWaitingForRepository = false, unread = null, onUnreadLineChange, serverMessages = loadedMessages, onNotesChange, onApiRequestsChange, onShowNotePin: showNotePin, onOpenSharedFile, notes = [], isLayerOn = false, onDecisionsChange, canAnswerDecisions = false, board = null, work = null, renderQueued, sandboxState = null, onOpenIdeaPage, onSuggestionsChange, shownVariants = null, onCompareVariants }: { /** Stands above the first message and scrolls away with it. */ lead?: ReactNode; /** Which variants of a decision are on screen beside the conversation. */ shownVariants?: ShownVariants | null; onCompareVariants?: (decision: ThreadDecision) => void; /** The talk about an idea: each page is one line, and this opens a version of it. */ onOpenIdeaPage?: (fileId: string, version: number) => void; /** What the newest reply offers to do next; while it is asked for, the reply shows without that list. */ onSuggestionsChange?: (suggestions: string[]) => void; /** The thread's held steps, oldest first; each sits at the end of the turn that made it. */ holds?: StepHold[]; /** The sandbox's state as the page loaded it; the live one wins. */ sandboxState?: string | null; canAddDetails?: boolean; board?: { card: ReactNode; anchorSequence: number | null; threadIds: string[] } | null; work?: ReactNode; /** The messages Yak has not read, after everything else; it takes the person's own ones on their way to the queue. */ renderQueued?: (arriving: UnsentMessageData[]) => ReactNode; /** The newest event this person had read before this visit; null on a first visit, which shows everything. */ lastReadSequence?: number | null; onDecisionsChange?: (decisions: ThreadDecision[]) => void; canAnswerDecisions?: boolean; onOpenSharedFile?: (fileId: string) => void; onNotesChange?: (version: number) => void; onApiRequestsChange?: (version: number) => void; onShowNotePin?: (number: number) => void; notes?: ThreadNote[]; isLayerOn?: boolean; unread?: { afterSequence: number; since: string } | null; onUnreadLineChange?: (isShown: boolean) => void; serverMessages?: { sendKey: string | null }[]; isWaitingForRepository?: boolean; footer?: ReactNode; /** The footer stays in view above the composer while the thread scrolls behind it. */ isFooterPinned?: boolean; /** Lies over the end of the view while the footer is out of view. */ footerLine?: ReactNode; runs?: ThreadRunSummary[]; milestones?: ThreadMilestone[]; walkthroughStartAt?: number | null; walkthroughStartNumber?: number | null; onOpenRunLog?: (runId: string) => void; working?: boolean; /** The request waits for a worker, such as right after a retry. */ /** The turn waits because Claude's API does not answer. */ isClaudeWaiting?: boolean; isQueued?: boolean; onOpenChanges?: (path?: string) => void; modelLabels?: Record<string, string>; onLinkChange?: (kind: LinkState['kind']) => void; onAgentsChange?: (agents: Record<string, ThreadAgent>, children: ThreadEventState['children'], feed: AgentFeed) => void; onLiveStepsChange?: (steps: number) => void; onEditUnsent?: (text: string) => void; title?: string | null; environmentNote?: { text: string; from: string; to: string; at: string } | null; environmentSwitches?: { from: string; to: string; at: string }[]; threadId: string; repo: string; branch: string | null; messages: ThreadMessage[]; walkthrough?: ThreadWalkthrough | null; earlierWalkthroughs?: EarlierWalkthrough[]; researchReport?: ThreadResearchReport | null; sharedFiles?: SharedFile[]; isTeamThread?: boolean; canShareFiles?: boolean; localTurns?: LocalTurnsData[]; notice: ThreadNoticeData | null; readonly: boolean; pullRequestCount?: number; /** What happened in the reviews of the thread's pull requests; each is placed by its time. */ reviewEvents?: ReviewEvent[]; /** Addressing the review feedback: the live plan and the finished rounds. */ reviewAddress?: ReviewAddress; lastActivityAt?: string | null }) {
    // A reload brings every prop again, and the page makes its callbacks again in every render. The rows get them with one identity.
    const messages = useSame(loadedMessages);
    const runs = useSame(loadedRuns);
    const milestones = useSame(loadedMilestones);
    const sharedFiles = useSame(loadedSharedFiles);
    const modelLabels = useSame(loadedModelLabels);
    const onOpenRunLog = useSameCallback(openRunLog);
    const onOpenChanges = useSameCallback(openChanges);
    const onShowNotePin = useSameCallback(showNotePin);
    // The feed knows where the turn started; the run before the active one is the fallback.
    const { entries: allEntries, liveSteps, lastSequence, connection, link, agents: liveAgents, children: liveChildren, notesVersion, apiRequestsVersion, decisions, setup: setupEvents, sandboxState: liveSandboxState, transcript, agentFeed } = useConversation(threadId, messages, runs.at(-2)?.afterSequence ?? 0, holds);
    const agents = useAgents();
    // A limit card and a held step are announced to a screen reader only when they arrive after the history has loaded.
    const missingRequests = useMissingRequests(threadId, [...new Set(allEntries.flatMap((entry) => (entry.type === 'event' ? (entry.item.apiRequests?.lines.map((line) => line.requestId) ?? []) : [])))], apiRequestsVersion);
    const limitKeys = allEntries.flatMap((entry) => (entry.type === 'event' && (entry.item.kind === 'publicLimit' || (entry.item.kind === 'hold' && entry.item.hold?.answer === null)) ? [entry.item.key] : []));
    const limitKey = limitKeys.join();
    const [baselineLimitKeys, setBaselineLimitKeys] = useState<Set<string> | null>(null);
    useEffect(() => {
        if (baselineLimitKeys === null && connection === 'live') {
            setBaselineLimitKeys(new Set(limitKeys));
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the joined keys, the array is new every render
    }, [baselineLimitKeys, connection, limitKey]);
    const liveLimitKeys = new Set(baselineLimitKeys === null ? [] : limitKeys.filter((key) => !baselineLimitKeys.has(key)));
    // A sub-thread with a row on the board has no card of its own.
    const isOnBoard = (item: ConversationItem) => item.child !== undefined && board !== null && board.threadIds.includes(item.child.childThreadId);
    const isSettled = connection === 'live' || connection === 'offline';
    const { entries: foldedEntries, toggle } = useFoldedEntries({ threadId, entries: allEntries, runs, isWorking: working, lastReadSequence, leftAt: unread?.afterSequence ?? null, helpers: agents?.rows ?? [] });
    const newestWords = foldedEntries.filter((entry) => entry.type === 'person' || entry.item.kind === 'text' || entry.item.kind === 'result').at(-1);
    const offer = onSuggestionsChange === undefined || working || newestWords?.type !== 'event' || newestWords.item.streaming === true || !newestWords.item.html ? null : suggestionsOf(newestWords.item.html);
    const entries = useSame(foldedEntries.filter((entry) => entry.type === 'person' || !isOnBoard(entry.item)).map((entry) => (offer !== null && offer.suggestions.length > 0 && entry === newestWords && entry.type === 'event' ? { ...entry, item: { ...entry.item, html: offer.rest } } : entry)));
    const suggestionsKey = JSON.stringify(offer?.suggestions ?? []);
    useEffect(() => onSuggestionsChange?.(JSON.parse(suggestionsKey)), [suggestionsKey, onSuggestionsChange]);
    const embed = useEmbed();
    const webUnsent = visibleOutbox(useUnsentMessages(threadId), serverMessages);
    const embedUnsent = useEmbedUnsent(threadId, serverMessages);
    const unsent = embed === null ? webUnsent : embedUnsent;
    // A message for after the turn joins the queue at once; one in trouble says so in a row of its own, and stays there while it is sent again.
    const arriving = renderQueued === undefined ? [] : unsent.filter((message) => message.delivery === 'after_turn' && message.isRetry !== true && (message.status === 'queued' || message.status === 'sending'));
    const latestKey = `${latestEntryKey(entries)}:${unsent.length}`;
    // Once text has streamed in a running turn the follow keeps its ease through the gaps between blocks, so a block ending never snaps the view.
    const isStreamingNow = entries.some((entry) => entry.type === 'event' && entry.item.streaming === true);
    const [latch, setLatch] = useState({ threadId, isOn: false });
    useEffect(() => {
        setLatch((previous) => ({ threadId, isOn: nextStreamingLatch({ previous: previous.isOn, threadChanged: previous.threadId !== threadId, working, anyStreaming: isStreamingNow }) }));
    }, [threadId, working, isStreamingNow]);
    const isStreaming = isStreamingNow || (latch.isOn && latch.threadId === threadId);
    const { scroller, content, footer: footerRef, hasNew, jumpToNewest, leaveBottom } = useStickToBottom(threadId, true, latestKey, isStreaming);

    useEmbedMessage('scrollToBottom', jumpToNewest);
    useEffect(() => onLinkChange?.(link.kind), [link.kind, onLinkChange]);
    useEffect(() => onAgentsChange?.(liveAgents, liveChildren, agentFeed), [liveAgents, liveChildren, agentFeed, onAgentsChange]);
    useEffect(() => onLiveStepsChange?.(liveSteps), [liveSteps, onLiveStepsChange]);
    useEffect(() => onNotesChange?.(notesVersion), [notesVersion, onNotesChange]);
    useEffect(() => onApiRequestsChange?.(apiRequestsVersion), [apiRequestsVersion, onApiRequestsChange]);
    useEffect(() => onDecisionsChange?.(decisions), [decisions, onDecisionsChange]);
    // The person's own message always comes into view, also after they scrolled up.
    useEffect(() => {
        if (unsent.length > 0) {
            jumpToNewest();
        }
    }, [unsent.length, jumpToNewest]);
    // New files arrive after a turn ends; the card appears without a reload.
    usePoll(10_000, { only: ['sharedFiles'] });
    const isWalkthroughWorking = walkthrough?.isRecording === true || walkthrough?.isRendering === true;
    const walkthroughPoll = usePoll(4000, { only: ['walkthrough', 'earlierWalkthroughs'] }, { autoStart: false });

    // Polls only while Claude records or the video renders; a finished video is left alone so it can play.
    useEffect(() => {
        if (isWalkthroughWorking) {
            walkthroughPoll.start();
        } else {
            walkthroughPoll.stop();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [isWalkthroughWorking]);

    const latestWalkthrough = walkthrough !== null && (walkthrough.recordedAt !== null || walkthrough.isRenderFailed) ? walkthrough : null;
    const walkthroughVersions: ({ earlier: EarlierWalkthrough; anchorSequence: number | null } | { latest: ThreadWalkthrough; anchorSequence: number | null })[] = [
        ...earlierWalkthroughs.map((earlier) => ({ earlier, anchorSequence: earlier.anchorSequence })),
        ...(latestWalkthrough === null ? [] : [{ latest: latestWalkthrough, anchorSequence: latestWalkthrough.anchorSequence }]),
    ];
    const { after: walkthroughsAfter, trailing: trailingWalkthroughs } = placeWalkthroughs(entries, walkthroughVersions);
    const startAtFor = (number: number, isLatest: boolean) => (walkthroughStartNumber === null ? isLatest : walkthroughStartNumber === number) ? walkthroughStartAt : null;
    // The wrapper answers `#walkthrough-latest` links, so they open whichever version is newest.
    const renderWalkthrough = (version: (typeof walkthroughVersions)[number]) => 'earlier' in version
        ? <EarlierWalkthroughCard key={`walkthrough-${version.earlier.number}`} walkthrough={version.earlier} threadId={threadId} startAt={startAtFor(version.earlier.number, false)} />
        : (
            <div key={`walkthrough-${version.latest.number}`} id="walkthrough-latest" className="rounded-[10px]">
                <WalkthroughCard walkthrough={version.latest} threadId={threadId} canRetryRender={!readonly} canRecordAgain={!readonly && !working} startAt={startAtFor(version.latest.number, true)} />
            </div>
        );
    // The two pages of a choice stand on its card, so they have no file card of their own.
    // Which files belong to a choice is known once the feed is read, so a file card never shows and goes away again.
    const choiceFileIds = new Set(decisions.filter((decision) => decision.kind === 'choice').flatMap((decision) => Object.values(variantFiles(decision, sharedFiles)).flatMap((file) => (file === null ? [] : [file.id]))));
    const { after: filesAfter, trailing: trailingFiles } = placeSharedFiles(entries, isSettled ? sharedFiles.filter((file) => !choiceFileIds.has(file.id)) : []);
    const { after: updatesAfter, trailing: trailingUpdates } = placeFileUpdates(entries, sharedFiles);
    const renderFiles = (group: SharedFile[]) => onOpenIdeaPage !== undefined
        ? group.map((file) => <IdeaPageLine key={file.id} file={file} version={1} onOpen={onOpenIdeaPage} />)
        : <SharedFilesCard key={group[0].id} files={group} threadId={threadId} canShare={canShareFiles} isTeamThread={isTeamThread} onOpenSharedFile={onOpenSharedFile} />;
    // The compact row names only the newest version of a file, and the talk about an idea opens each version by itself.
    const renderUpdates = (updates: FileUpdate[]) => onOpenIdeaPage !== undefined
        ? updates.map(({ file, version }) => <IdeaPageLine key={`${file.id}-v${version.version}`} file={file} version={version.version} onOpen={onOpenIdeaPage} />)
        : <SharedFileUpdates updates={updates} onOpenSharedFile={onOpenSharedFile} />;
    const continuedBefore = placeContinuedRows(entries, runs, continuedByRun(agents?.rows ?? []));
    const { after: reportAfter, trailing: trailingReport } = placeWalkthroughs(entries, researchReport === null ? [] : [...researchReport.earlier, researchReport].map((report) => ({ report, anchorSequence: report.afterSequence })));
    // The wrapper is where "Show in thread" scrolls to, so it opens the newest report.
    const renderReport = (report: ResearchReport) => (
        <div key={`report-${report.url}`} id={report === researchReport ? 'research-report-latest' : undefined}>
            <ResearchReportCard report={report} />
        </div>
    );
    const { after: boardAfter, trailing: trailingBoard } = placeWalkthroughs(entries, board === null ? [] : [board]);
    const footersAfter = placeRunFooters(entries, onOpenRunLog === undefined ? [] : runs);
    // A turn with a steps line keeps its footer inside that line: the line already says how long it took.
    const stepsLineRuns = new Map<string, ThreadRunSummary>();
    const lineOfRun = new Map<string, string>();
    entries.forEach((entry) => {
        const run = entry.type === 'event' && entry.item.kind === 'steps' ? runOfReply(runs, entry.item.sequence) : undefined;

        if (entry.type === 'event' && run !== undefined && !run.isActive) {
            stepsLineRuns.delete(lineOfRun.get(run.runId) ?? '');
            stepsLineRuns.set(entry.item.key, run);
            lineOfRun.set(run.runId, entry.item.key);
        }
    });
    // Every reply of a run whose work is marked says who the run was for.
    const requesterAt = new Map<number, PersonRef>();
    // A reply names its model when the one before it was written by another, and a message when it asks for another one.
    const modelShownAt = new Set<number>();
    let previousModel: string | undefined;
    let previousAskedModel = '';
    entries.forEach((entry, at) => {
        if (entry.type === 'event' && entry.item.model !== undefined && entry.item.model !== previousModel) {
            modelShownAt.add(at);
            previousModel = entry.item.model;
        }
        if (entry.type === 'person' && entry.message.model) {
            if (previousAskedModel !== '' && `${entry.message.model} ${entry.message.effort}` !== previousAskedModel) {
                modelShownAt.add(at);
            }
            previousAskedModel = `${entry.message.model} ${entry.message.effort}`;
        }

        const run = entry.type === 'event' && entry.item.kind === 'text' ? runOfReply(runs, entry.item.sequence) : undefined;

        if (run?.showsAttribution && run.requester) {
            requesterAt.set(at, run.requester);
        }
    });
    const retryNumbers = new Map<string, number>();
    runs.filter((run) => run.isRetry).forEach((run, position) => retryNumbers.set(run.runId, position + 1));
    const milestonesOf = useMemo(() => {
        const grouped = new Map<string, ThreadMilestone[]>();
        milestones.forEach((milestone) => grouped.set(milestone.runId, [...(grouped.get(milestone.runId) ?? []), milestone]));

        return grouped;
    }, [milestones]);
    const [lightboxMedia, setLightboxMedia] = useState<MediaItem[] | null>(null);
    const [lightboxIndex, setLightboxIndex] = useState(0);
    const openMedia = useCallback((media: MediaItem[], index: number) => {
        setLightboxMedia(media);
        setLightboxIndex(index);
    }, []);
    const viewerId = usePage<SharedProps>().props.auth.user?.id ?? null;
    const firstPerson = entries.find((entry) => entry.type === 'person');
    const lastMove = entries.filter((entry) => entry.type === 'event' && entry.item.action !== undefined && /^project\.(moved|left|made|followed|unfollowed)$/.test(entry.item.action.kind)).at(-1);
    const newestToKeep = entries.filter((entry) => entry.type === 'person' && decisionTextOf(entry.message, viewerId) !== null).at(-1);
    const pinnableRequests = useMemo(() => entries.flatMap((entry) => (entry.type === 'person' && (isPinnableRequest(entry.message) || endsPinnedRequest(entry.message)) ? [entry.message] : [])), [entries]);
    const unreadIndex = unread === null ? null : unreadPosition(entries, unread.afterSequence, unread.since);
    const isUnreadLineShown = unreadIndex !== null;
    useEffect(() => onUnreadLineChange?.(isUnreadLineShown), [isUnreadLineShown, onUnreadLineChange]);
    // A conversation that began today starts with its first message.
    const today = new Date().toDateString();
    let previousDay = '';
    const runningRun = working ? runs.find((run) => run.isActive) : undefined;
    const runningLog = runningRun !== undefined && onOpenRunLog !== undefined && (
        <div className="ml-9">
            <RunLogButton testId="run-log-button-running" onOpen={() => onOpenRunLog(runningRun.runId)} />
        </div>
    );
    const firstAnswer = allEntries.find((entry) => entry.type === 'event' && claudeKinds.has(entry.item.kind));
    const answeredAt = firstAnswer?.type === 'event' ? (firstAnswer.item.at ?? null) : null;
    const last = entries.at(-1);
    const pendingLast = last?.type === 'person' && last.pending ? last : null;
    const [, setWaitingTick] = useState(0);
    const sendStatus = usePage<{ sendRun?: ActionRun | null }>().props.sendRun?.status ?? null;
    const now = Date.now();
    const wantedView = waitingView({
        hasEntries: last !== undefined,
        pending: pendingLast === null ? null : { sentAt: pendingLast.message.sentAt },
        hasAnswer: firstAnswer !== undefined,
        isOpeningRequest: allEntries.filter((entry) => entry.type === 'person').length <= 1,
        working,
        isQueued,
        otherwiseShown: unsent.length > 0 || notice !== null || isWaitingForRepository,
        isLive: entries.some(isLiveLine) || (last?.type === 'event' && (last.item.streaming === true || (last.item.kind === 'tools' && last.item.running === true))),
        // While Yak prepares a message its turn is active but runs nothing yet, so no message waits behind it.
        runningSince: sendStatus === 'pending' ? null : (runs.find((run) => run.isActive)?.startedAt ?? null),
        sandboxState: liveSandboxState ?? sandboxState,
        lastPersonSentAt: last?.type === 'person' ? last.message.sentAt : null,
        now,
    });
    const rowDueAt = wantedView?.kind === 'sent' ? Date.parse(wantedView.since ?? '') + WAITING_ROW_AFTER_SENT_MS : null;
    useEffect(() => {
        if (rowDueAt === null) {
            return;
        }
        const timer = window.setTimeout(() => setWaitingTick((tick) => tick + 1), Math.max(0, rowDueAt - Date.now()) + 5);

        return () => window.clearTimeout(timer);
    }, [rowDueAt]);
    // Until the feed has caught up, a thread that already answered would look like one that sets up.
    const isSettingUp = wantedView?.kind === 'setup' && isSettled;
    const wantedWaiting = wantedView === null || wantedView.kind === 'setup' ? null : wantedView;
    const setup = isSettingUp || (firstAnswer !== undefined && setupEvents.length > 0) ? threadSetup({ events: setupEvents, requestSentAt: firstPerson?.type === 'person' ? firstPerson.message.sentAt : null, isRequestRead: firstPerson?.type === 'person' && !firstPerson.pending, isAnswered: firstAnswer !== undefined, answeredAt, fallbackBranch: branch }) : null;
    const setupBand = setup === null ? null : <ThreadSetupBand key="thread-setup" setup={setup} />;
    // The row that follows a streamed block waits a moment: the next block usually arrives first. The person's own message is never delayed.
    const wasStreaming = useRef(false);
    const streamEndedAt = useRef<number | null>(null);
    if (wasStreaming.current && !isStreamingNow) {
        streamEndedAt.current = Date.now();
    }
    wasStreaming.current = isStreamingNow;
    const isDelayable = wantedWaiting !== null && wantedWaiting.kind === 'thinking' && entries.at(-1)?.type === 'event';
    const compactingRow: WaitingRowView | null = working && last?.type === 'event' && last.item.kind === 'compacting' ? { kind: 'compacting', since: last.item.at ?? null } : null;
    const retryingRow: WaitingRowView | null = working && last?.type === 'event' && last.item.apiRetry !== undefined ? { kind: 'retrying', since: last.item.at ?? null, label: retryingWords(last.item.apiRetry) } : null;
    // The card above the message box tells about the wait, so no row says that Claude thinks.
    const waiting = isClaudeWaiting ? null : retryingRow ?? compactingRow ?? (wantedWaiting !== null && wantedWaiting.kind !== 'sent' && shouldShowWaitingRow({ wantsRow: true, lastStreamEndedAt: isDelayable ? streamEndedAt.current : null, now: Date.now() }) ? wantedWaiting : null);
    const isHeldBack = wantedWaiting !== null && waiting === null;
    useEffect(() => {
        if (!isHeldBack || streamEndedAt.current === null) {
            return;
        }

        const timer = window.setTimeout(() => setWaitingTick((tick) => tick + 1), Math.max(0, WAITING_ROW_DELAY_MS - (Date.now() - (streamEndedAt.current ?? 0))) + 5);

        return () => window.clearTimeout(timer);
    }, [isHeldBack]);
    // Each move gets its divider before the first message of the new side; the computer stretch that began at a
    // move follows its divider, and the stretch the thread began with opens the conversation.
    const switchBlocks = new Map<number, React.ReactNode[]>();
    environmentSwitches.forEach((switched) => {
        const index = switchPosition(entries, switched.at);
        const stints = localTurns.filter((stint) => stint.movedAt === switched.at);

        switchBlocks.set(index, [
            ...(switchBlocks.get(index) ?? []),
            <Fragment key={`environment-switch-${switched.at}`}>
                <SideSwitchDivider {...switched} />
                {stints.map((stint) => (
                    <LocalTurnsFold key={stint.stintId} threadId={threadId} localTurns={stint} modelLabels={modelLabels} />
                ))}
                {environmentNote?.at === switched.at && <EnvironmentNoteCard threadId={threadId} text={environmentNote.text} from={environmentNote.from} to={environmentNote.to} />}
            </Fragment>,
        ]);
    });
    const movedAts = new Set(environmentSwitches.map((switched) => switched.at));
    const openingStints = localTurns.filter((stint) => stint.movedAt === null || !movedAts.has(stint.movedAt));
    const reviewComments = useMemo(() => new Map(messages.flatMap((message) => message.review?.comments ?? []).flatMap((comment) => (comment.id === null ? [] : [[comment.id, comment] as const]))), [messages]);

    const threadReviews = useThreadReviews();
    const reviewCards = useReviewCards(threadReviews);
    const reviewTurns = useMemo(() => reviewTurnsOf(messages, reviewEvents, reviewAddress, (threadReviews?.pullRequests ?? []).map((review) => ({ number: review.pullRequest.number, status: review.status, teammates: review.teammates }))), [messages, reviewEvents, reviewAddress, threadReviews]);
    const toldByTurns = new Set([...reviewTurns.values()].flatMap((turn) => turn.claims));

    // Each review event stands where its time puts it: after the last entry at or before it. The plan and the rounds of
    // addressing the feedback are placed the same way.
    const feedbackEntries = (threadReviews?.tabs ?? []).flatMap((tab) => (tab.feedback?.events ?? []).map((event) => ({ kind: 'feedback' as const, key: event.key, at: event.at, event, tab })));
    const reviewsAfter = new Map<number, ConversationReviewEntry[]>();
    const leadingReviews: ConversationReviewEntry[] = [];
    const reviewEntries: ConversationReviewEntry[] = [
        ...reviewEvents,
        ...(reviewAddress?.plan ? [{ kind: 'address_plan' as const, key: `plan-${reviewAddress.plan.runId}`, at: reviewAddress.plan.at, plan: reviewAddress.plan }] : []),
        ...(reviewAddress?.rounds ?? []).map((round) => ({ kind: 'address_round' as const, key: `round-${round.id}`, at: round.at, round })),
        ...feedbackEntries,
    ];
    const entryTimes = useMemo(() => entries.map((entry) => { const at = entry.type === 'event' ? entry.item.at : entry.message.sentAt; return at === undefined ? null : Date.parse(at); }), [entries]);
    reviewEntries.filter((event) => !toldByTurns.has(event.key)).forEach((event) => {
        const index = placeByTime(entryTimes, (time) => time, event.at);

        if (index === -1) {
            leadingReviews.push(event);
        } else {
            reviewsAfter.set(index, [...(reviewsAfter.get(index) ?? []), event]);
        }
    });
    const isOnlyPullRequest = (threadReviews?.pullRequests.length ?? 0) < 2;
    const renderReviewEvents = (events: ConversationReviewEntry[]) =>
        events.map((event) => {
            switch (event.kind) {
                case 'address_plan':
                    return <AddressPlanLine key={event.key} plan={event.plan} />;
                case 'address_round':
                    return <AddressRoundLine key={event.key} round={event.round} />;
                case 'feedback':
                    return <FeedbackEntry key={event.key} event={event.event} tab={event.tab} />;
                case 'review_posted': {
                    // The newest clean review is a card; every other review is one line of history.
                    const card = reviewCards.get(event.key);

                    return card === undefined ? <ReviewEventLine key={event.key} event={event} isOnlyPullRequest={isOnlyPullRequest} /> : <ReviewResultCard key={event.key} eventKey={event.key} {...card} threadId={threadId} canDrive={!readonly} />;
                }
                default:
                    return <ReviewEventLine key={event.key} event={event} isOnlyPullRequest={isOnlyPullRequest} />;
            }
        });

    const decisionRows: DecisionRows = {
        canAnswer: canAnswerDecisions && !readonly,
        isShared: isLayerOn,
        isWorking: working,
        sharedFiles,
        choose: async (decision, choice) => refusalOf(await chooseDecision(threadId, decision.id, choice)),
        withdraw: async (decision) => refusalOf(await withdrawDecision(threadId, decision.id)),
        pick: async (decision, kind, text) => refusalOf(await pickVariant(threadId, decision.id, kind, text)),
        onShowVariant: onOpenSharedFile,
        shown: shownVariants,
        onCompare: onCompareVariants,
        viewVariant: (decision, variant) => {
            const file = variantFiles(decision, sharedFiles)[variant];

            if (file !== null) {
                onOpenSharedFile?.(file.id);
            }
        },
    };

    const renderSteps = (item: ConversationItem) => {
        const run = stepsLineRuns.get(item.key);

        return <StepsRow item={item} run={run} retryNumber={run === undefined ? undefined : retryNumbers.get(run.runId)} modelLabels={modelLabels} canDrive={!readonly} threadId={threadId} onToggle={toggle} onOpenChanges={onOpenChanges} onOpenRunLog={onOpenRunLog} runningLog={item.isLive === true ? runningLog : null} />;
    };

    // The settings check stopped the thread: its card takes the place of the newest line about it.
    const { settingsStop = null } = usePage<{ settingsStop?: SettingsStop | null }>().props;
    const isStopLine = (item: ConversationItem): boolean => item.kind === 'autoModeOff' && item.isLatest === true;
    const showStep = (toolUseId: string) => {
        const isStep = (item: ConversationItem): boolean => item.toolUseIds?.includes(toolUseId) === true || item.steps?.some((step) => step.key === `tool:${toolUseId}`) === true;
        const target = entries.find((entry) => entry.type === 'event' && (isStep(entry.item) || entry.item.members?.some(isStep) === true));

        if (target?.type !== 'event') {
            return;
        }

        if (target.item.kind === 'steps' && target.item.isOpen !== true) {
            toggle(target.item.key);
        }

        const key = target.item.key;
        // The row opens in the next frame; its wrapper has no box, so the row itself scrolls into view.
        window.requestAnimationFrame(() => document.querySelector(`[data-step-anchor="${CSS.escape(key)}"]`)?.firstElementChild?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block: 'center' }));
    };
    const stopCard = settingsStop === null ? null : <SettingsStopCard key={settingsStop.at ?? 'stop'} stop={settingsStop} threadId={threadId} holds={holds} entries={transcript} onShowStep={showStep} />;
    const hasStopLine = entries.some((entry) => entry.type === 'event' && isStopLine(entry.item));

    // It stands above a pinned footer, and above the line that stands in for a footer out of view.
    const jumpButton = hasNew && (
        <button type="button" onClick={jumpToNewest} data-testid="thread-jump-to-newest" className={cn('z-[2] flex w-fit cursor-pointer items-center gap-1.5 rounded-pill border border-hair bg-panel px-3 py-1.5 text-[12px] font-medium text-body shadow-card', isFooterPinned ? 'absolute inset-x-0 bottom-full mx-auto mb-1' : 'sticky bottom-1 mx-auto mt-3 transition-[bottom] duration-200 ease-(--ease-out-quart) peer-data-[shown=true]:bottom-11 motion-reduce:transition-none')}>
            <ArrowDown size={13} aria-hidden />
            New reply
        </button>
    );

    const [fieldHost, setFieldHost] = useState<HTMLDivElement | null>(null);
    const sharedImages = useMemo(() => new Map(sharedFiles.map((file) => [file.name, file])), [sharedFiles]);

    return (
        <SharedImagesContext.Provider value={sharedImages}>
        <ReviewCommentsContext.Provider value={reviewComments}>
        <TerrainFieldHost value={fieldHost}>
        <div ref={scroller} tabIndex={0} aria-busy={!isSettled} className="thread-scroller relative min-h-0 flex-1 overflow-x-hidden overflow-y-auto px-4 py-5 outline-none sm:px-8" data-footer-pinned={isFooterPinned || undefined} data-testid="thread-conversation-scroller">
            <TerrainFieldLayer onHost={setFieldHost} />
            {threadReviews !== undefined && <FeedbackAnnouncer events={feedbackEntries.map(({ event }) => event)} />}
            <PinnedRequest scroller={scroller} requests={pinnableRequests} onLeaveBottom={leaveBottom} />
            {!isSettled && <ConversationSkeleton />}
            {/* The history arrives in several pages; it shows once all have landed, already at the newest message, so nothing jumps while it loads. Each thread gets its own element, so it fades in on every move. */}
            <div key={threadId} ref={content} className={cn('thread-content @container relative z-[1] mx-auto max-w-[760px] flex-col gap-4', isSettled ? 'dock-view-enter flex' : 'hidden')}>
                {isSettled && lead}
                {openingStints.map((stint) => (
                    <LocalTurnsFold key={stint.stintId} threadId={threadId} localTurns={stint} modelLabels={modelLabels} />
                ))}
                {renderReviewEvents(leadingReviews)}
                {entries.map((entry, index) => {
                    // The pick or the mix a decision sent to Claude stands behind its outcome line.
                    if (entry.type === 'person' && (entry.message.decision?.role === 'pick' || entry.message.decision?.role === 'mix')) {
                        return <Fragment key={entry.message.uuid ?? entry.message.id}>{renderReviewEvents(reviewsAfter.get(index) ?? [])}</Fragment>;
                    }

                    const at = entry.type === 'event' ? entry.item.at : entry.message.sentAt;
                    const day = at === undefined ? previousDay : new Date(at).toDateString();
                    const dayDivider = day !== previousDay && at !== undefined && !(previousDay === '' && day === today) ? <DayDivider iso={at} /> : null;
                    previousDay = day;
                    const before = (
                        <>
                            {switchBlocks.get(index)}
                            {unread !== null && unreadIndex === index && <UnreadDivider since={unread.since} />}
                            {dayDivider}
                        </>
                    );

                    if (entry.type === 'event') {
                        return (
                            <Fragment key={entry.item.key}>
                                {before}
                                {(continuedBefore.get(index) ?? []).map((group) => (
                                    <AgentContinuedRow key={`agent-continued-${group[0].id}`} agents={group} />
                                ))}
                                {stopCard !== null && isStopLine(entry.item) ? stopCard : <div className="contents" data-step-anchor={entry.item.key}>{entry.item.kind === 'steps' ? renderSteps(entry.item) : <EventRow missingRequests={missingRequests} canAddDetails={canAddDetails} isAnnounced={liveLimitKeys.has(entry.item.key)} isLastMove={entry === lastMove} decisions={entry.item.decision === undefined ? null : decisionRows} requester={requesterAt.get(index) ?? null} modelLabels={modelLabels} key={entry.item.key} item={entry.item} canDrive={!readonly} isLast={index === entries.length - 1} threadId={threadId} onOpenChanges={onOpenChanges} isStacked={isStackRow(entry) && isStackRow(entries[index - 1]) && [boardAfter, reportAfter, footersAfter, filesAfter, updatesAfter, walkthroughsAfter].every((placed) => !placed.has(index - 1))} onToggle={toggle} showsModel={modelShownAt.has(index)} />}</div>}
                                {(boardAfter.get(index) ?? []).map(({ card }) => (
                                    <Fragment key="board">{card}</Fragment>
                                ))}
                                {(reportAfter.get(index) ?? []).map(({ report }) => renderReport(report))}
                                {(footersAfter.get(index) ?? []).map((run) => {
                                    const reached = milestonesOf.get(run.runId) ?? NO_MILESTONES;

                                    return lineOfRun.has(run.runId) ? (
                                        reached.length > 0 && (
                                            <div key={`run-footer-${run.runId}`} className="ml-9">
                                                <MilestoneRow milestones={reached} />
                                            </div>
                                        )
                                    ) : (
                                        <RunFooterRow key={`run-footer-${run.runId}`} modelLabels={modelLabels} run={run} retryNumber={retryNumbers.get(run.runId) ?? null} milestones={reached} onOpenRunLog={onOpenRunLog} />
                                    );
                                })}
                                {(filesAfter.get(index) ?? []).map(renderFiles)}
                                {updatesAfter.has(index) && renderUpdates(updatesAfter.get(index)!)}
                                {(walkthroughsAfter.get(index) ?? []).map(renderWalkthrough)}
                                {renderReviewEvents(reviewsAfter.get(index) ?? [])}
                            </Fragment>
                        );
                    }

                    if (entry.message.sandboxMemory) {
                        return (
                            <Fragment key={entry.message.id}>
                                {before}
                                <SandboxMemoryNotice notice={entry.message.sandboxMemory} />
                                {renderReviewEvents(reviewsAfter.get(index) ?? [])}
                            </Fragment>
                        );
                    }

                    const reviewTurn = reviewTurns.get(entry.message.id);

                    return (
                        <Fragment key={entry.message.uuid ?? entry.message.id}>
                            {before}
                            {reviewTurn !== undefined ? <ReviewTurnMessage message={entry.message} turn={reviewTurn} /> : <PersonRow
                                message={entry.message}
                                pending={entry.pending && !isWaitingForRepository && !isSettingUp && (wantedWaiting === null || wantedWaiting.kind === 'queued' || entry !== last)}
                                isRequest={entry === firstPerson}
                                showsModel={modelShownAt.has(index)}
                                modelLabels={modelLabels}
                                threadId={threadId}
                                isNewestToKeep={entry === newestToKeep}
                                notes={entry.message.noteSet ? notes : undefined}
                                isLayerOn={isLayerOn}
                                onShowNotePin={onShowNotePin}
                                onOpenMedia={openMedia}
                            />}
                            {entry === firstPerson && setupBand}
                            {renderReviewEvents(reviewsAfter.get(index) ?? [])}
                        </Fragment>
                    );
                })}
                {firstPerson === undefined && setupBand}
                {unsent.filter((message) => !arriving.includes(message)).map((message) => (
                    <UnsentMessage
                        key={message.key}
                        message={message}
                        onRetry={() => (embed === null ? outbox.retry(threadId, message.key) : embed.post({ type: 'unsentAction', key: message.key, action: 'retry' }))}
                        onEdit={() => (embed === null ? onEditUnsent?.(outbox.cancel(threadId, message.key)) : embed.post({ type: 'unsentAction', key: message.key, action: 'edit' }))}
                        onDiscard={embed === null ? undefined : () => embed.post({ type: 'unsentAction', key: message.key, action: 'discard' })}
                    />
                ))}
                <SendFailure threadId={threadId} onEdit={onEditUnsent} />
                {trailingBoard.length > 0 && board?.card}
                {trailingReport.filter(({ report }) => report === researchReport).map(({ report }) => renderReport(report))}
                {stopCard !== null && !hasStopLine && stopCard}
                {trailingWalkthroughs.map(renderWalkthrough)}
                {walkthrough?.isRecording === true && <WalkthroughRecordingRow walkthrough={walkthrough} threadId={threadId} canDrive={!readonly} />}
                {trailingFiles.length > 0 && renderFiles(trailingFiles)}
                {trailingUpdates.length > 0 && renderUpdates(trailingUpdates)}
                {work}
                <CollapsingWaitingRow waiting={sendStatus === 'failed' ? null : waiting} />
                {!entries.some(isLiveLine) && runningLog}
                {switchBlocks.get(entries.length)}
                {pullRequestCount > 1 && <PullRequestChips threadId={threadId} lastActivityAt={lastActivityAt} />}
                <span
                    hidden
                    data-testid="thread-event-state"
                    data-last-sequence={lastSequence}
                    data-status={connection}
                    data-item-keys={allEntries.flatMap((entry) => (entry.type === 'event' ? [entry.item.key] : [])).join(',')}
                />
                {notice && <ThreadNotice notice={notice} threadId={threadId} repo={repo} branch={branch} readonly={readonly} />}
                {renderQueued?.(arriving)}
            </div>
            <div ref={footerRef} data-thread-footer className={cn('z-[1]', isFooterPinned ? 'thread-footer-pinned sticky -bottom-5 -mx-4 -mb-5 bg-app px-4 pb-3 sm:-mx-8 sm:px-8' : 'relative')}>
                {isFooterPinned && jumpButton}
                {footer}
            </div>
            {isSettled && footerLine}
            {!isFooterPinned && jumpButton}
            <MediaLightbox media={lightboxMedia} index={lightboxIndex} onOpenChange={(open) => !open && setLightboxMedia(null)} onIndexChange={setLightboxIndex} />
        </div>
        </TerrainFieldHost>
        <ConnectionStrip link={link} />
        </ReviewCommentsContext.Provider>
        </SharedImagesContext.Provider>
    );
}
