import { Link, router, usePage } from '@inertiajs/react';
import { ConfirmDialog, cn } from '@geocodio/console-ui';
import { AlarmClock, ChevronRight, Hammer, Star, Sun, Trash2 } from 'lucide-react';
import { useEffect, useState, type CSSProperties } from 'react';
import { Fold } from '@/components/Fold';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { formatTime } from '@/components/shell/formatTime';
import { pullRequestsAtTheEnd, threadLine } from '@/components/shell/threadLine';
import { buildsRest, familyRests, rowsUnder } from '@/components/shell/threadRowState';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { DEFAULT_ARRANGEMENT, STATE_LABELS, stateOf } from '@/components/shell/threadStates';
import { ThreadStatusDot } from '@/components/shell/ThreadStatusDot';
import { ThreadTip } from '@/components/shell/ThreadTip';
import { ClaimButton, useClaimThread } from '@/components/threads/claim/ClaimButton';
import { stateWord } from '@/components/threads/board/boardWords';
import { pullRequestLook } from '@/components/threads/board/PullRequestNumber';
import { readableName } from '@/components/threads/conversation/stackLine';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { SnoozeButton } from '@/components/threads/snooze/SnoozeMenu';
import { PresenceStack } from '@/components/threads/people/PresenceStack';
import { SMALL_MARK, WORK_TYPES, sourceIcon } from '@/components/threads/threadMarks';
import { isRepositorySlug } from '@/threads/workspaceRepository';
import { namesSentence, othersOf } from '@/threads/presence/people';
import { useThreadPresence } from '@/threads/presence/threadPresence';
import { pullRequestStateText } from '@/lib/pullRequests';
import { wakeThread } from '@/lib/threadSnooze';
import { refreshThreadList, toggleStar } from '@/lib/threadStar';
import { destroy, show } from '@/routes/threads';
import type { SharedProps } from '@/types/shared';
import type { ThreadListRow, ThreadRowDetail } from '@/types/shell';

const LINE_TONE = { accent: 'text-accent-text', fail: 'text-fail' } as const;
const PILL = 'ml-auto inline-flex h-[18px] shrink-0 items-center rounded-pill px-1.5 text-[11px] font-medium';
const HOVER_BUTTON = 'flex size-5 shrink-0 items-center justify-center rounded-control text-muted hover:bg-panel hover:text-body';
/** The width of one of the buttons above, and of the control that folds the sub-threads. */
const [BUTTON_WIDTH, TOGGLE_WIDTH] = [20, 36];

/** A bold title says it to the eye. */
function Unread({ id }: { id: string }) {
    return <span className="sr-only" data-testid={`thread-unread-${id}`}>Unread</span>;
}

function PullRequestNumber({ row, className }: { row: ThreadListRow; className?: string }) {
    const [pullRequest] = row.pullRequests;

    return (
        <span className={cn('tnum shrink-0', className)} data-testid={`thread-pull-requests-${row.id}`}>
            <span className="sr-only">Pull request </span>#{pullRequest.number}
            <span className="sr-only"> {pullRequestLook(pullRequest).words}</span>
        </span>
    );
}

/** Each pull request of the row, for a screen reader where the eye gets no number or only how many there are. */
const pullRequestsInWords = (row: ThreadListRow): string => `Pull requests: ${row.pullRequests.map((pullRequest) => `#${pullRequest.number} ${pullRequestStateText(pullRequest).toLowerCase()}`).join(', ')}`;

/** A sub-thread in one line: its state, the name of its part, and its pull request or what it needs. The full title and the rest are in the tooltip. */
function SubThreadRow({ row, active }: { row: ThreadListRow; active: boolean }) {
    const state = row.state ?? 'waiting';
    const word = stateWord({ state, stateText: row.stateText ?? '' });
    const isUnread = row.isUnread && !active;

    return (
        <div data-testid={`thread-row-${row.id}`}>
            <ThreadTip row={row}>
                <Link
                    href={show.url(row.id)}
                    aria-current={active ? 'page' : undefined}
                    className={cn('flex h-7 min-w-0 items-center gap-2 rounded-control pr-2.5 pl-2 text-[12.5px] text-body hover:bg-panel-2 focus-visible:-outline-offset-2 max-md:h-10', active ? 'bg-brand-soft hover:bg-brand-soft' : ['merged', 'done', 'closed'].includes(state) && 'text-muted')}
                >
                    <StateIcon state={state} size={14} />
                    {/* `relative` lets the cut-off title clip its screen-reader text too, which would make the list scroll sideways. */}
                    <span className={cn('relative truncate', isUnread && 'font-semibold')} data-testid={`thread-title-${row.id}`}>
                        {row.name === undefined ? row.title : readableName(row.name)}
                        <span className="sr-only">, {word.toLowerCase()}</span>
                    </span>
                    {isUnread ? <Unread id={row.id} /> : null}
                    {state === 'needs_you' ? (
                        <span aria-hidden className={cn(PILL, 'bg-accent-soft text-accent-text')}>{word}</span>
                    ) : row.pullRequests.length > 0 ? (
                        <PullRequestNumber row={row} className="ml-auto text-[12px] text-muted" />
                    ) : state === 'failed' ? (
                        <span aria-hidden className={cn(PILL, 'bg-fail-soft text-fail')} data-testid={`thread-failed-${row.id}`}>Failed</span>
                    ) : null}
                </Link>
            </ThreadTip>
        </div>
    );
}

const UNDER_ROW = 'ml-[17px] flex flex-col gap-px border-l border-hair-strong pl-1.5';

/** A build of an idea in one line. It is a main thread, so it has the icon of one, and its own sub-threads stand under it. */
function BuildRow({ row, activeThreadId }: { row: ThreadListRow; activeThreadId: string | null }) {
    const state = stateOf(row);
    const active = row.id === activeThreadId;
    const isUnread = row.isUnread && !active;

    return (
        <li data-testid={`thread-row-${row.id}`} data-thread-row={row.id}>
            <ThreadTip row={row}>
                <Link
                    href={show.url(row.id)}
                    aria-current={active ? 'page' : undefined}
                    className={cn('flex h-7 min-w-0 items-center gap-2 rounded-control pr-2.5 pl-2 text-[12.5px] text-body hover:bg-panel-2 focus-visible:-outline-offset-2 max-md:h-10', active ? 'bg-brand-soft hover:bg-brand-soft' : (row.isDusty || state === 'merged' || state === 'closed') && 'text-muted')}
                >
                    <ThreadStateIcon id={row.id} state={state} isFailed={row.isFailed} isQueued={row.isQueued === true} isDusty={row.isDusty === true} />
                    <span className={cn('relative truncate', isUnread && 'font-semibold')} data-testid={`thread-title-${row.id}`}>{row.title}</span>
                    {isUnread ? <Unread id={row.id} /> : null}
                    {row.isFailed ? (
                        <span aria-hidden className={cn(PILL, 'bg-fail-soft text-fail')} data-testid={`thread-failed-${row.id}`}>Failed</span>
                    ) : state === 'needs_you' ? (
                        <span aria-hidden className={cn(PILL, 'bg-accent-soft text-accent-text')}>{STATE_LABELS.needs_you}</span>
                    ) : row.pullRequests.length > 0 ? (
                        <PullRequestNumber row={row} className="ml-auto text-[12px] text-muted" />
                    ) : null}
                </Link>
            </ThreadTip>
            {row.children.length === 0 ? null : (
                <div className={UNDER_ROW} data-testid={`thread-children-${row.id}`}>
                    {row.children.map((child) => <SubThreadRow key={child.id} row={child} active={child.id === activeThreadId} />)}
                </div>
            )}
        </li>
    );
}

/** The icons of what the thread is for and where it came from. The tooltip shows the same icons beside their names. */
function RowMarks({ row }: { row: ThreadListRow }) {
    const type = row.workType ? WORK_TYPES[row.workType] : null;
    const Source = sourceIcon(row.source.key);

    return (
        <span className="flex h-[17px] shrink-0 items-center gap-1.5">
            {type === null ? null : (
                <span className="relative inline-flex" data-testid={`thread-type-${row.id}`}>
                    <type.icon {...SMALL_MARK} />
                    <span className="sr-only">{type.label}</span>
                </span>
            )}
            <span className="relative inline-flex" data-testid={`thread-source-${row.id}`}>
                <Source {...SMALL_MARK} />
                <span className="sr-only">{row.source.label}</span>
            </span>
        </span>
    );
}

/**
 * A main thread in the list: its title, and under it what happens now or what it asks of the person. A thread that ended
 * is one line. The tooltip has everything else, and the person can bring parts of that back into the row.
 */
export function ThreadRow({ row, active = false, activeThreadId = null, isClaimable = false, details = DEFAULT_ARRANGEMENT.details, repoName, hidesProject = false }: { row: ThreadListRow; active?: boolean; activeThreadId?: string | null; isClaimable?: boolean; details?: readonly ThreadRowDetail[]; repoName: (slug: string) => string; hidesProject?: boolean }) {
    const shows = (detail: ThreadRowDetail) => details.includes(detail);
    const state = stateOf(row);
    const claim = useClaimThread(row.id);
    const builds = row.builds ?? [];
    const holdsActiveChild = activeThreadId !== null && rowsUnder(row).some((under) => under.id === activeThreadId);
    const [isUnfolded, setIsUnfolded] = useState<boolean | null>(holdsActiveChild || null);
    // An open sub-thread or build is never hidden by a collapsed parent.
    useEffect(() => {
        if (holdsActiveChild) {
            setIsUnfolded(true);
        }
    }, [holdsActiveChild]);
    const isExpanded = isUnfolded ?? !(familyRests(row.children) && buildsRest(builds));
    const [isConfirmingDelete, setIsConfirmingDelete] = useState(false);
    const presence = useThreadPresence();
    const myId = usePage<SharedProps>().props.auth.user?.id ?? null;
    // Only the open row shows who is here, and only while someone else is.
    const others = active && presence.threadId === row.id ? othersOf(presence.members, myId) : [];
    // Your own face on every row says nothing; somebody else's does.
    const isStartedByMe = row.starter.key === `user:${myId}`;
    const underCount = row.children.length + builds.length;
    const hasChildren = underCount > 0;
    const underWords = [row.children.length > 0 && 'sub-threads', builds.length > 0 && 'builds'].filter(Boolean).join(' and ');
    const isClosed = row.status === 'closed';
    const isSnoozed = row.snoozedUntil !== undefined;
    const isDusty = row.isDusty === true;
    // An idea has its own rest, and a thread without an owner is claimed first.
    const canSnooze = !isClosed && !isClaimable && row.workType !== 'idea';
    const needsStep = state === 'needs_you' && !isClaimable && !isDusty && !isSnoozed;
    const isQuiet = !active && (isDusty || state === 'merged' || state === 'closed');
    const isUnread = row.isUnread && !active;
    const pullRequests = shows('pull_request') ? row.pullRequests : [];
    const line = shows('status') || isSnoozed ? threadLine(row, shows('pull_request'), isClaimable) : null;
    const pullRequestsAtEnd = line === null ? pullRequestsAtTheEnd(pullRequests) : null;
    const repository = !shows('repo') ? null : isRepositorySlug(row.repo) ? repoName(row.repo) : line === null ? 'No repository' : null;
    const project = hidesProject ? undefined : row.project;
    // The claim stands on the second line, so it stays while a row has one.
    const hasSecondLine = line !== null || repository !== null || project !== undefined || shows('source') || isClaimable;

    // A question may take two lines, which leaves no room for a name beside it.
    const hasOwnLine = needsStep && line !== null && (project !== undefined || repository !== null);
    const hasWordsBeside = claim.hasFailed || (line !== null && !hasOwnLine);
    const stateWords = (
        <>
            {row.statePerson !== undefined && line !== null && line.text === row.stateLine && !claim.hasFailed && <span className="mr-1 shrink-0 self-start" data-testid={`thread-state-person-${row.id}`}><PersonAvatar name={row.statePerson.name} avatarUrl={row.statePerson.avatarUrl} size={16} /></span>}
            {claim.hasFailed ? (
                <span className="truncate text-fail" role="alert">Could not claim</span>
            ) : line === null ? null : (
                <span className={cn(project === undefined && !hasOwnLine ? 'max-w-full shrink-0' : 'min-w-0', needsStep ? 'line-clamp-2 [overflow-wrap:anywhere]' : 'truncate', line.tone !== null && !(isClaimable && line.tone === 'accent') && LINE_TONE[line.tone])} data-testid={`thread-state-line-${row.id}`}>
                    {line.number === null ? null : <><span className="tnum" data-testid={`thread-pull-requests-${row.id}`}>#{line.number}</span>, </>}
                    {line.text}
                </span>
            )}
        </>
    );

    const person =
        others.length > 0 ? (
            <span className="-my-1 flex shrink-0"><PresenceStack members={presence.members} myId={myId} variant="row" testId={`thread-row-presence-${row.id}`} /></span>
        ) : isStartedByMe || isClaimable || !shows('starter') ? null : (
            <span className="flex shrink-0" data-testid={`thread-starter-${row.id}`}>
                {row.starter.key === 'yak' ? <YakAvatar className="size-4 rounded-[5px] [&>*]:size-3.5" /> : <PersonAvatar name={row.starter.name} avatarUrl={row.starter.avatarUrl} size={16} />}
            </span>
        );

    const foldToggle = hasChildren ? (
        <button
            type="button"
            aria-label={`${isExpanded ? 'Collapse' : 'Expand'} ${underWords}`}
            aria-expanded={isExpanded}
            data-testid={`thread-toggle-${row.id}`}
            onClick={() => setIsUnfolded(!isExpanded)}
            className={cn('tnum relative -mr-1 flex h-5 shrink-0 items-center gap-0.5 rounded-pill px-1.5 text-[11px] text-muted hover:bg-panel hover:text-body after:absolute after:-inset-x-1 after:-inset-y-2', !hasSecondLine && 'opacity-0 group-hover/row:opacity-100 focus-visible:opacity-100 pointer-coarse:opacity-100')}
        >
            {underCount}
            <ChevronRight size={11} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isExpanded && 'rotate-90')} />
        </button>
    ) : null;
    const isToggleAtEnd = hasChildren && !hasSecondLine;
    const buttonCount = 1 + Number(canSnooze) + Number(isSnoozed) + Number(isClosed && row.canDelete);

    return (
        <div className="rounded-control" data-testid={`thread-row-${row.id}`} data-thread-row={row.id} data-list-part={`row:${row.id}`}>
            <div className="group/row relative" style={{ '--buttons': `${buttonCount * BUTTON_WIDTH + (isToggleAtEnd ? TOGGLE_WIDTH : 0)}px` } as CSSProperties}>
                <ThreadTip row={row} here={namesSentence(others)} isClaimable={isClaimable}>
                    <Link
                        href={show.url(row.id)}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            'flex min-w-0 flex-col justify-center rounded-control px-2.5 focus-visible:-outline-offset-2',
                            hasSecondLine ? 'py-1.5 max-md:py-2.5' : 'py-[5px] max-md:min-h-11',
                            active ? 'bg-brand-soft' : needsStep ? (row.isFailed ? 'bg-fail-soft' : 'bg-accent-soft') : 'hover:bg-panel-2',
                        )}
                        data-dusty={isDusty || undefined}
                    >
                        {/* Under a pointer the title keeps clear of the buttons, which take the place of what stands at its end. */}
                        <span className={cn('flex items-center gap-2.5 group-hover/row:pr-(--buttons) group-has-[[data-popup-open]]/row:pr-(--buttons)', isToggleAtEnd && 'pointer-coarse:pr-9')}>
                            {row.viewerState !== undefined ? <ThreadStateIcon id={row.id} state={row.viewerState} isFailed={row.isFailed} isQueued={row.isQueued === true} isDusty={isDusty} isClaimable={isClaimable} /> : <span className="flex w-3.5 shrink-0 justify-center"><ThreadStatusDot row={row} /></span>}
                            <span className={cn('min-w-0 flex-1 truncate text-[13px]/[19px]', isQuiet ? 'text-muted' : 'text-body', (isUnread || needsStep) && 'font-semibold')} data-testid={`thread-title-${row.id}`}>{row.title}</span>
                            {isUnread ? <Unread id={row.id} /> : null}
                            <span className={cn('flex shrink-0 items-center gap-2 text-[12px]/[19px] text-muted empty:hidden group-hover/row:hidden group-has-[[data-popup-open]]/row:hidden', isToggleAtEnd && 'group-has-[button:focus-visible]/row:hidden')}>
                                {row.failureCount > 1 ? (
                                    <span className="tnum text-fail" data-testid={`thread-failure-count-${row.id}`}>
                                        ×{row.failureCount}
                                        <span className="sr-only"> threads with this title failed</span>
                                    </span>
                                ) : null}
                                {pullRequestsAtEnd === null ? null : pullRequests.length === 1 ? (
                                    <PullRequestNumber row={row} />
                                ) : (
                                    <span data-testid={`thread-pull-requests-${row.id}`}>
                                        <span aria-hidden>{pullRequestsAtEnd}</span>
                                        <span className="sr-only">{pullRequestsInWords(row)}</span>
                                    </span>
                                )}
                                {isDusty && row.idleDays != null ? (
                                    <span className="tnum" data-testid={`thread-idle-${row.id}`}>
                                        {row.idleDays}d<span className="sr-only"> idle</span>
                                    </span>
                                ) : shows('time') ? (
                                    <span className="tnum">{formatTime(row.lastActivityAt)}</span>
                                ) : null}
                                {hasSecondLine ? null : person}
                            </span>
                        </span>
                        {hasSecondLine ? (
                            <span className={cn('flex min-h-[17px] items-start gap-2 pl-6 text-[12px]/[17px] text-muted', hasChildren && 'pr-9', isClaimable && (claim.hasFailed ? 'pr-[68px]' : 'pr-[52px]'), isClaimable && hasChildren && (claim.hasFailed ? 'pr-[104px]' : 'pr-[88px]'))}>
                                {shows('source') ? <RowMarks row={row} /> : null}
                                <span className="flex min-w-0 flex-1 overflow-hidden">
                                    {project === undefined ? null : (
                                        <span className={cn('flex min-w-0 shrink-0 items-center gap-1.5 after:content-[\'\']', repository !== null || hasWordsBeside ? 'max-w-[55%]' : 'max-w-full')} data-testid={`thread-project-${row.id}`}>
                                            <ProjectMark tone={project.tone} size={13} />
                                            <span className="relative truncate text-body"><span className="sr-only">Project </span>{project.name}</span>
                                            {repository !== null || hasWordsBeside ? <span className="text-faint" aria-hidden>·</span> : null}
                                        </span>
                                    )}
                                    {repository === null ? null : (
                                        // The repository, the dot and the space after them give all their room to the words when they must.
                                        <span className="flex min-w-0 items-center gap-1.5 overflow-hidden after:content-['']">
                                            <span className={cn('truncate', isRepositorySlug(row.repo) && 'font-mono text-[11px]')} data-testid={`thread-repo-${row.id}`}>{repository}</span>
                                            {row.isPublic ? <PublicRepoBadge iconOnly className="size-auto bg-transparent text-muted" /> : null}
                                            {line === null || hasOwnLine ? null : <span className="text-faint" aria-hidden>·</span>}
                                        </span>
                                    )}
                                    {hasOwnLine ? null : stateWords}
                                </span>
                                {line !== null && line.number === null && pullRequests.length > 0 ? <span className="sr-only" data-testid={`thread-pull-requests-${row.id}`}>{pullRequestsInWords(row)}</span> : null}
                                {person}
                            </span>
                        ) : null}
                        {hasOwnLine ? <span className="mt-0.5 flex min-w-0 pl-6 text-[12px]/[17px] text-muted">{stateWords}</span> : null}
                    </Link>
                </ThreadTip>
                <span className={cn('absolute right-1.5 flex items-center', hasSecondLine ? 'top-1.5 h-[19px] max-md:top-2.5' : 'inset-y-0')}>
                    <span className="hidden items-center group-hover/row:flex has-[[data-popup-open]]:flex">
                        {isClosed && row.canDelete ? (
                            <button type="button" aria-label="Delete thread" title="Delete thread" data-testid={`thread-delete-${row.id}`} onClick={() => setIsConfirmingDelete(true)} className={HOVER_BUTTON}>
                                <Trash2 size={13} aria-hidden />
                            </button>
                        ) : null}
                        {row.snoozedUntil !== undefined ? (
                            <button type="button" aria-label="Wake now" title="Wake now" data-testid={`thread-wake-${row.id}`} onClick={() => wakeThread(row.id, row.snoozedUntil)} className={HOVER_BUTTON}>
                                <Sun size={13} aria-hidden />
                            </button>
                        ) : null}
                        {canSnooze ? (
                            <SnoozeButton threadId={row.id} snoozedUntil={row.snoozedUntil} label={isSnoozed ? 'Change the day' : 'Snooze'} testId={`thread-snooze-${row.id}`} className={cn(HOVER_BUTTON, 'data-[popup-open]:bg-panel data-[popup-open]:text-body')}>
                                <AlarmClock size={13} aria-hidden />
                            </SnoozeButton>
                        ) : null}
                        <button type="button" aria-label={row.isStarred ? 'Remove star' : 'Star thread'} aria-pressed={row.isStarred} title={row.isStarred ? 'Remove star' : 'Star thread'} data-testid={`thread-star-${row.id}`} onClick={() => toggleStar(row.id)} className={HOVER_BUTTON}>
                            <Star size={13} className={cn(row.isStarred && 'fill-warn text-warn')} aria-hidden />
                        </button>
                    </span>
                    {isToggleAtEnd ? foldToggle : null}
                </span>
                {hasSecondLine && (isClaimable || hasChildren) ? (
                    <span className="absolute top-[25px] right-1.5 flex h-[17px] items-center gap-1 max-md:top-[29px]">
                        {isClaimable ? <ClaimButton claim={claim} title={row.title} testId={`thread-claim-${row.id}`} className="relative h-5 px-1.5 text-[11px] after:absolute after:-inset-x-1 after:-inset-y-2" /> : null}
                        {foldToggle}
                    </span>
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
            <Fold isOpen={hasChildren && isExpanded}>
                {row.children.length > 0 ? (
                    <div className={cn(UNDER_ROW, 'mt-0.5', builds.length === 0 && 'mb-1')} data-testid={`thread-children-${row.id}`}>
                        {row.children.map((child) => (
                            <SubThreadRow key={child.id} row={child} active={child.id === activeThreadId} />
                        ))}
                    </div>
                ) : null}
                {builds.length > 0 ? (
                    <div className={cn(UNDER_ROW, 'mt-0.5 mb-1 border-dashed')} data-testid={`thread-builds-${row.id}`}>
                        <span aria-hidden className="flex items-center gap-1.5 px-2 pt-1 pb-0.5 text-[11px] text-muted"><Hammer size={12} />Builds</span>
                        <ul aria-label={`Builds of ${row.title}`} className="m-0 flex list-none flex-col gap-px p-0">
                            {builds.map((build) => <BuildRow key={build.id} row={build} activeThreadId={activeThreadId} />)}
                        </ul>
                    </div>
                ) : null}
            </Fold>
        </div>
    );
}
