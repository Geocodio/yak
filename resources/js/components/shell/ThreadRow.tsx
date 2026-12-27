import { Link, router, usePage } from '@inertiajs/react';
import { ConfirmDialog, cn } from '@geocodio/console-ui';
import { AlarmClock, ChevronRight, CircleAlert, Star, Sun, Trash2 } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { formatTime } from '@/components/shell/formatTime';
import { shortLine } from '@/components/shell/shortLine';
import { familyState } from '@/components/shell/threadRowState';
import { ThreadStateIcon, useChange } from '@/components/shell/ThreadStateIcon';
import { useArrival } from '@/components/shell/useListLayout';
import { DEFAULT_ARRANGEMENT, STATE_LINE_TONE } from '@/components/shell/threadStates';
import { ThreadStatusDot } from '@/components/shell/ThreadStatusDot';
import { ThreadTip } from '@/components/shell/ThreadTip';
import { ClaimButton, useClaimThread } from '@/components/threads/claim/ClaimButton';
import { stateWord } from '@/components/threads/board/boardWords';
import { pullRequestLook } from '@/components/threads/board/PullRequestNumber';
import { readableName } from '@/components/threads/conversation/stackLine';
import { ReviewGlyphChip } from '@/components/threads/reviews/ReviewGlyphChip';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { SnoozeButton } from '@/components/threads/snooze/SnoozeMenu';
import { PresenceStack } from '@/components/threads/people/PresenceStack';
import { SMALL_MARK, WORK_TYPES, sourceIcon } from '@/components/threads/threadMarks';
import { isRepositorySlug } from '@/threads/workspaceRepository';
import { namesSentence, othersOf } from '@/threads/presence/people';
import { useThreadPresence } from '@/threads/presence/threadPresence';
import { pullRequestStateText } from '@/lib/pullRequests';
import { snoozeDay } from '@/lib/snoozeDays';
import { wakeThread } from '@/lib/threadSnooze';
import { refreshThreadList, toggleStar } from '@/lib/threadStar';
import { destroy, show } from '@/routes/threads';
import type { SharedProps } from '@/types/shared';
import type { ThreadListRow, ThreadRowDetail } from '@/types/shell';

/** How many sub-thread dots a collapsed row draws. */
const DOTS_SHOWN = 5;

const STATUS_TEXT: Record<ThreadListRow['status'], string> = {
    running: 'Working',
    blocked: 'Blocked',
    paused: 'Paused',
    stopped: 'Stopped',
    closed: 'Closed',
    waiting_for_repository: 'Waiting for repository setup',
};

/** The number of the row's pull request, with the icon and the colours it has on the board. */
function PullRequestNumber({ row }: { row: ThreadListRow }) {
    const pullRequest = row.pullRequests[0];
    const { icon: Icon, tone, words } = pullRequestLook(pullRequest);

    return (
        <span className="ml-auto flex shrink-0 items-center gap-1">
            <span
                className={cn('tnum inline-flex h-[18px] shrink-0 items-center gap-1 rounded-chip px-1.5 font-mono text-[11px] font-medium', tone)}
                data-testid={`thread-pull-requests-${row.id}`}
            >
                <span className="sr-only">Pull request </span>
                <Icon size={10} aria-hidden />#{pullRequest.number}
                <span className="sr-only"> {words}</span>
            </span>
            <ReviewGlyphChip glyph={pullRequest.review} testId={`thread-review-glyph-${row.id}`} />
        </span>
    );
}

const PILL = 'ml-auto inline-flex h-[18px] shrink-0 items-center rounded-pill px-1.5 text-[11px] font-medium';

/** A sub-thread in one line: its state, the name of its part, and its pull request or what it needs. The full title and the rest are in the tooltip. */
function SubThreadRow({ row, active }: { row: ThreadListRow; active: boolean }) {
    const state = row.state ?? 'waiting';
    const stateText = row.stateText ?? '';
    const word = stateWord({ state, stateText });
    const isUnread = row.isUnread && !active;

    return (
        <div data-testid={`thread-row-${row.id}`}>
            <ThreadTip row={row}>
                <Link
                    href={show.url(row.id)}
                    aria-current={active ? 'page' : undefined}
                    className={cn('flex h-7 min-w-0 items-center gap-2 rounded-control pr-1.5 pl-2 text-[12.5px] text-body hover:bg-panel-2 max-md:h-10', active && 'bg-brand-soft font-medium hover:bg-brand-soft', state === 'closed' && 'opacity-70')}
                >
                    <StateIcon state={state} size={14} />
                    {/* `relative` lets the cut-off title clip its screen-reader text too, which would make the list scroll sideways. */}
                    <span className={cn('relative truncate', isUnread && 'font-semibold')} data-testid={`thread-title-${row.id}`}>
                        {row.name === undefined ? row.title : readableName(row.name)}
                        <span className="sr-only">, {word.toLowerCase()}</span>
                    </span>
                    {isUnread ? <UnreadDot id={row.id} /> : null}
                    {state === 'needs_you' ? (
                        <span aria-hidden className={cn(PILL, 'bg-accent-soft text-accent-text')}>{word}</span>
                    ) : row.pullRequests.length > 0 ? (
                        <PullRequestNumber row={row} />
                    ) : state === 'failed' ? (
                        <span aria-hidden className={cn(PILL, 'bg-fail-soft text-fail')} data-testid={`thread-failed-${row.id}`}>Failed</span>
                    ) : null}
                </Link>
            </ThreadTip>
        </div>
    );
}

function UnreadDot({ id }: { id: string }) {
    return <span role="img" aria-label="Unread" data-testid={`thread-unread-${id}`} className="size-1.5 shrink-0 rounded-full bg-info" />;
}

/** What a main row says about its state, in a word or two: what it needs first, then what its family does. Null when it has nothing to say. */
function statusOf(row: ThreadListRow, isQuiet: boolean): ReactNode {
    // It never shrinks beside the repository, and ends in an ellipsis only when it is wider than the whole space.
    const line = (text: string, tone?: string | false | null, testId?: string) => <span className={cn('max-w-full shrink-0 truncate', tone)} data-testid={testId}>{shortLine(text)}</span>;

    if (row.snoozedUntil !== undefined) {
        return line(`Until ${snoozeDay(new Date(row.snoozedUntil))}`, null, `thread-snoozed-until-${row.id}`);
    }
    if (row.viewerState !== undefined && row.stateLine) {
        return line(row.stateLine, row.isDusty ? null : row.viewerState === 'needs_you' && row.isFailed ? 'text-fail' : !isQuiet && STATE_LINE_TONE[row.viewerState], `thread-state-line-${row.id}`);
    }
    if (row.needsYouLabel) {
        return line(row.needsYouLabel, row.needsYouReason === 'blocked' ? 'text-fail' : 'text-accent-text');
    }
    if (row.isFailed) {
        return (
            <span className="inline-flex shrink-0 items-center gap-1 text-fail" data-testid={`thread-failed-${row.id}`}>
                <CircleAlert size={11} aria-hidden />
                Failed
            </span>
        );
    }
    if (row.isPausedForUpdate) {
        return line('Paused for update', 'text-warn', `thread-paused-update-${row.id}`);
    }
    if (row.status === 'waiting_for_repository') {
        return line(STATUS_TEXT[row.status], null, `thread-waiting-repository-${row.id}`);
    }
    if (row.isQueued === true) {
        return line('Waits for a free place');
    }

    const family = familyState(row);

    return family === null ? null : line(family.text, family.tone === 'fail' ? 'text-fail' : family.tone === 'accent' && 'text-accent-text');
}

/** The icons of what the thread is for and where it came from. The tooltip shows the same icons beside their names. */
function RowMarks({ row, showsSource }: { row: ThreadListRow; showsSource: boolean }) {
    const type = row.workType ? WORK_TYPES[row.workType] : null;
    const Source = sourceIcon(row.source.key);

    return (
        <span className="flex shrink-0 items-center gap-1.5 empty:hidden">
            {type === null ? null : (
                <span className="relative inline-flex" data-testid={`thread-type-${row.id}`}>
                    <type.icon {...SMALL_MARK} />
                    <span className="sr-only">{type.label}</span>
                </span>
            )}
            {showsSource ? (
                <span className="relative inline-flex" data-testid={`thread-source-${row.id}`}>
                    <Source {...SMALL_MARK} />
                    <span className="sr-only">{row.source.label}</span>
                </span>
            ) : null}
        </span>
    );
}

export function ThreadRow({ row, active = false, activeThreadId = null, isClaimable = false, details = DEFAULT_ARRANGEMENT.details, repoName }: { row: ThreadListRow; active?: boolean; activeThreadId?: string | null; isClaimable?: boolean; details?: readonly ThreadRowDetail[]; repoName: (slug: string) => string }) {
    const shows = (detail: ThreadRowDetail) => details.includes(detail);
    // The claim and the sub-thread controls stand on the second line, so it stays while a row has one.
    const hasSecondLine = isClaimable || row.children.length > 0 || shows('source') || shows('status') || shows('repo') || row.snoozedUntil !== undefined;
    const [isExpanded, setIsExpanded] = useState(true);
    const claim = useClaimThread(row.id);
    const holdsActiveChild = activeThreadId !== null && row.children.some((child) => child.id === activeThreadId);
    // An open sub-thread is never hidden by a collapsed parent.
    useEffect(() => {
        if (holdsActiveChild) {
            setIsExpanded(true);
        }
    }, [holdsActiveChild]);
    const [isConfirmingDelete, setIsConfirmingDelete] = useState(false);
    const presence = useThreadPresence();
    const myId = usePage<SharedProps>().props.auth.user?.id ?? null;
    // Only the open row shows who is here, and only while someone else is.
    const others = active && presence.threadId === row.id ? othersOf(presence.members, myId) : [];
    // Your own face on every row says nothing; somebody else's does.
    const isStartedByMe = row.starter.key === `user:${myId}`;
    const hasChildren = row.children.length > 0;
    const isClosed = row.status === 'closed';
    // An idea has its own rest, and a thread without an owner is claimed first.
    const canSnooze = !isClosed && !isClaimable && row.workType !== 'idea';
    const isSnoozed = row.snoozedUntil !== undefined;
    const isUnread = row.isUnread && !active;
    const hasState = row.viewerState !== undefined;
    const isDusty = row.isDusty === true;
    const [isNewlyNeeded, settleFlash] = useChange(`row:${row.id}`, row.viewerState ?? '');
    const [isArriving, settleArrival] = useArrival(row.id);
    const status = claim.hasFailed ? <span className="truncate text-fail" role="alert">Could not claim</span> : shows('status') || row.snoozedUntil !== undefined ? statusOf(row, isClaimable) : null;
    // A row without a state to name says where it works instead.
    const showsRepository = !claim.hasFailed && (shows('repo') || (shows('status') && status === null));
    const repository = repoName(row.repo);
    // The title keeps its own room for the buttons where there is more than the star.
    const hiddenOnHover = canSnooze ? 'group-hover/row:hidden' : 'group-hover/row:invisible';
    const hoverControl = 'absolute top-1.5 hidden size-5 items-center justify-center rounded-control text-faint hover:bg-panel hover:text-body focus-visible:flex group-hover/row:flex';

    return (
        // The name lets a row that changes group slide there; see `useListMotion`.
        <div data-testid={`thread-row-${row.id}`} data-thread-row={row.id} style={hasState ? { viewTransitionName: `thread-row-${row.id}` } : undefined}>
            <div className="group/row relative">
                <ThreadTip row={row} here={namesSentence(others)} isClaimable={isClaimable}>
                    <Link
                        href={show.url(row.id)}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            'flex min-w-0 flex-col gap-0.5 rounded-control px-2 py-1.5 text-muted hover:bg-panel-2 max-md:py-2.5',
                            active && 'bg-brand-soft text-body hover:bg-brand-soft',
                            isClosed && 'opacity-70',
                            isNewlyNeeded && row.viewerState === 'needs_you' && 'thread-row-flash',
                            isArriving && 'thread-row-arrive',
                        )}
                        onAnimationEnd={(event) => {
                            if (event.target === event.currentTarget) {
                                settleFlash();
                                settleArrival();
                            }
                        }}
                        data-dusty={isDusty || undefined}
                    >
                        <span className="flex items-center gap-2">
                            {row.viewerState !== undefined ? <ThreadStateIcon id={row.id} state={row.viewerState} isFailed={row.isFailed} isQueued={row.isQueued === true} isDusty={isDusty} isClaimable={isClaimable} /> : <ThreadStatusDot row={row} />}
                            <span className={cn('flex min-w-0 flex-1 items-center gap-1 text-[13px]', isDusty && !active ? 'text-muted' : 'text-body', active && 'font-medium', isUnread && 'font-semibold', isSnoozed ? 'group-hover/row:pr-15' : canSnooze && 'group-hover/row:pr-10')} data-testid={`thread-title-${row.id}`}>
                                <span className="truncate">{row.title}</span>
                            </span>
                            {row.isStarred ? <Star size={11} className="shrink-0 fill-warn text-warn group-hover/row:hidden" aria-hidden data-testid={`thread-starred-${row.id}`} /> : null}
                            {isUnread ? <UnreadDot id={row.id} /> : null}
                            {isDusty && row.idleDays != null ? (
                                <span className={cn('tnum shrink-0 text-[11px] text-faint', hiddenOnHover)} data-testid={`thread-idle-${row.id}`}>
                                    {row.idleDays}d<span className="sr-only"> idle</span>
                                </span>
                            ) : shows('time') ? (
                                <span className={cn('tnum shrink-0 text-[11px] text-faint', hiddenOnHover)}>{formatTime(row.lastActivityAt)}</span>
                            ) : null}
                        </span>
                        <span className={cn('flex items-center gap-2 text-[11.5px]', hasSecondLine ? 'min-h-5' : 'empty:hidden', hasState ? 'pl-[22px]' : 'pl-4', hasChildren && 'pr-10', isClaimable && (claim.hasFailed ? 'pr-[68px]' : 'pr-[52px]'), isClaimable && hasChildren && (claim.hasFailed ? 'pr-[104px]' : 'pr-[88px]'))}>
                            {hasSecondLine ? <RowMarks row={row} showsSource={shows('source')} /> : null}
                            <span className="flex min-w-0 items-center overflow-hidden empty:hidden">
                                {/* The repository, its globe, the dot and the space after them give all their room to the state when they must. */}
                                <span className="flex min-w-0 items-center gap-1.5 overflow-hidden after:content-[''] empty:hidden">
                                    {!showsRepository ? null : isRepositorySlug(row.repo) ? (
                                        <span className="truncate font-mono text-[11px] text-body" data-testid={`thread-repo-${row.id}`}>{repository}</span>
                                    ) : status === null ? (
                                        <span className="truncate">{row.repo === '' ? STATUS_TEXT[row.status] : 'No repository'}</span>
                                    ) : null}
                                    {row.isPublic ? <PublicRepoBadge iconOnly className="size-auto bg-transparent text-muted" /> : null}
                                    {status !== null && showsRepository && isRepositorySlug(row.repo) ? <span className="text-faint" aria-hidden>·</span> : null}
                                </span>
                                {status}
                            </span>
                            {row.failureCount > 1 ? (
                                <span className="tnum shrink-0 rounded-pill bg-fail-soft px-1.5 text-[10.5px] text-fail" data-testid={`thread-failure-count-${row.id}`}>
                                    ×{row.failureCount}
                                    <span className="sr-only"> threads with this title failed</span>
                                </span>
                            ) : null}
                            {!shows('pull_request') ? null : row.pullRequests.length === 1 && !hasChildren && !claim.hasFailed ? (
                                <PullRequestNumber row={row} />
                            ) : row.pullRequests.length > 0 ? (
                                <span className="sr-only" data-testid={`thread-pull-requests-${row.id}`}>
                                    Pull requests: {row.pullRequests.map((pullRequest) => `#${pullRequest.number} ${pullRequestStateText(pullRequest).toLowerCase()}`).join(', ')}
                                </span>
                            ) : null}
                            {hasChildren && !isExpanded ? (
                                <span className="flex shrink-0 items-center gap-1" data-testid={`thread-dots-${row.id}`}>
                                    {row.children.slice(0, DOTS_SHOWN).map((child) => (
                                        <ThreadStatusDot key={child.id} row={child} />
                                    ))}
                                </span>
                            ) : null}
                            {others.length > 0 ? (
                                <span className="ml-auto flex shrink-0 [.ml-auto+&]:ml-0">
                                    <PresenceStack members={presence.members} myId={myId} variant="row" testId={`thread-row-presence-${row.id}`} />
                                </span>
                            ) : isStartedByMe || isClaimable || !shows('starter') ? null : (
                                <span className="ml-auto flex shrink-0 [.ml-auto+&]:ml-0" data-testid={`thread-starter-${row.id}`}>
                                    {row.starter.key === 'yak' ? <YakAvatar className="size-5" /> : <PersonAvatar name={row.starter.name} avatarUrl={row.starter.avatarUrl} />}
                                </span>
                            )}
                        </span>
                    </Link>
                </ThreadTip>
                {isClosed && row.canDelete ? (
                    <button type="button" aria-label="Delete thread" title="Delete thread" data-testid={`thread-delete-${row.id}`} onClick={() => setIsConfirmingDelete(true)} className={cn(hoverControl, 'right-7')}>
                        <Trash2 size={12} aria-hidden />
                    </button>
                ) : null}
                {row.snoozedUntil !== undefined ? (
                    <button type="button" aria-label="Wake now" title="Wake now" data-testid={`thread-wake-${row.id}`} onClick={() => wakeThread(row.id, row.snoozedUntil)} className={cn(hoverControl, 'right-12')}>
                        <Sun size={12} aria-hidden />
                    </button>
                ) : null}
                {canSnooze ? (
                    <SnoozeButton threadId={row.id} snoozedUntil={row.snoozedUntil} label={isSnoozed ? 'Change the day' : 'Snooze'} testId={`thread-snooze-${row.id}`} className={cn(hoverControl, 'right-[26px] data-[popup-open]:flex data-[popup-open]:bg-panel data-[popup-open]:text-body')}>
                        <AlarmClock size={12} aria-hidden />
                    </SnoozeButton>
                ) : null}
                <button type="button" aria-label={row.isStarred ? 'Remove star' : 'Star thread'} aria-pressed={row.isStarred} title={row.isStarred ? 'Remove star' : 'Star thread'} data-testid={`thread-star-${row.id}`} onClick={() => toggleStar(row.id)} className={cn(hoverControl, 'right-1.5')}>
                    <Star size={12} className={cn(row.isStarred && 'fill-warn text-warn')} aria-hidden />
                </button>
                {isClaimable ? <ClaimButton claim={claim} title={row.title} testId={`thread-claim-${row.id}`} className={cn('absolute top-[28px] h-5 px-1.5 text-[11px] after:absolute after:-inset-x-1 after:-inset-y-2 max-md:top-[32px]', hasChildren ? 'right-11' : 'right-2')} /> : null}
                {hasChildren ? (
                    <button
                        type="button"
                        aria-label={isExpanded ? 'Collapse sub-threads' : 'Expand sub-threads'}
                        aria-expanded={isExpanded}
                        data-testid={`thread-toggle-${row.id}`}
                        onClick={() => setIsExpanded((value) => !value)}
                        className="tnum absolute top-[29px] right-1 flex h-5 items-center gap-0.5 rounded-pill px-1.5 text-[11px] text-muted hover:bg-panel hover:text-body after:absolute after:-inset-x-1 after:-inset-y-2 max-md:top-[35px]"
                    >
                        {row.children.length}
                        <ChevronRight size={11} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isExpanded && 'rotate-90')} />
                    </button>
                ) : null}
            </div>
            <ConfirmDialog
                open={isConfirmingDelete}
                onOpenChange={setIsConfirmingDelete}
                title="Delete this thread?"
                body="Messages, files and sub-threads are removed for good. The branch and any pull request on GitHub stay."
                confirmLabel="Delete thread"
                confirmTestId={`thread-delete-confirm-${row.id}`}
                onConfirm={() => {
                    setIsConfirmingDelete(false);
                    router.delete(destroy.url(row.id), { preserveScroll: true, onFinish: refreshThreadList });
                }}
            />
            {hasChildren && isExpanded ? (
                <div className={cn('mt-0.5 mb-1 flex flex-col gap-px border-l border-hair-strong pl-1.5', hasState ? 'ml-[14px]' : 'ml-[11px]')} data-testid={`thread-children-${row.id}`}>
                    {row.children.map((child) => (
                        <SubThreadRow key={child.id} row={child} active={child.id === activeThreadId} />
                    ))}
                </div>
            ) : null}
        </div>
    );
}
