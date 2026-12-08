import { Link, router, usePage } from '@inertiajs/react';
import { Badge, ConfirmDialog, Tooltip, cn } from '@geocodio/console-ui';
import { Check, ChevronRight, Lock, Star, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { formatTime } from '@/components/shell/formatTime';
import { ThreadStatusDot } from '@/components/shell/ThreadStatusDot';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { PresenceStack } from '@/components/threads/people/PresenceStack';
import { namesSentence, othersOf } from '@/threads/presence/people';
import { useThreadPresence } from '@/threads/presence/threadPresence';
import { refreshThreadList, toggleStar } from '@/lib/threadStar';
import { destroy, show } from '@/routes/threads';
import type { SharedProps } from '@/types/shared';
import type { ThreadListRow, ThreadReviewSummary } from '@/types/shell';

const STATUS_TEXT: Record<ThreadListRow['status'], string> = {
    running: 'Working',
    blocked: 'Blocked',
    paused: 'Paused',
    stopped: 'Stopped',
    closed: 'Closed',
    waiting_for_repository: 'Waiting for repository setup',
};

function ReviewLine({ review }: { review: ThreadReviewSummary }) {
    const hasSeveralRepositories = new Set(review.pullRequests.map((pullRequest) => pullRequest.repo)).size > 1;
    const isDraft = review.pullRequests.some((pullRequest) => pullRequest.isDraft);

    return (
        <span className="flex flex-wrap items-center gap-1.5 pl-4 text-[11.5px]" data-testid="thread-row-pr">
            <span className="tnum font-mono text-muted">
                {review.pullRequests.map((pullRequest) => (hasSeveralRepositories ? `${pullRequest.repo}#${pullRequest.number}` : `#${pullRequest.number}`)).join(', ')}
            </span>
            <Badge tone={isDraft ? 'neutral' : 'info'}>{isDraft ? 'Draft' : 'Ready'}</Badge>
            {review.blockedLabel ? (
                <Badge tone="fail">{review.blockedLabel}</Badge>
            ) : review.isCiPassing ? (
                <Check size={12} className="text-ok" aria-label="CI passing" />
            ) : null}
            {review.hasNewCommitsSinceApproval ? <Badge tone="warn">New commits since approval</Badge> : null}
            {review.otherApprovals > 0 ? (
                <span className="inline-flex items-center gap-0.5 text-ok">
                    <Check size={11} aria-hidden /> {review.otherApprovals} {review.otherApprovals === 1 ? 'other' : 'others'}
                </span>
            ) : null}
        </span>
    );
}

export function ThreadRow({ row, nested = false, active = false }: { row: ThreadListRow; nested?: boolean; active?: boolean }) {
    const [isExpanded, setIsExpanded] = useState(true);
    const [isConfirmingDelete, setIsConfirmingDelete] = useState(false);
    const presence = useThreadPresence();
    const myId = usePage<SharedProps>().props.auth.user?.id ?? null;
    // Only the open top-level row shows who is here, and only while someone else is.
    const others = active && !nested && presence.threadId === row.id ? othersOf(presence.members, myId) : [];
    const hasChildren = row.children.length > 0;
    const isClosed = row.status === 'closed';
    const isUnread = row.isUnread && !active;
    const hoverControl = 'absolute top-1.5 hidden size-5 items-center justify-center rounded-control text-faint hover:bg-panel hover:text-body focus-visible:flex group-hover/row:flex';

    return (
        <div data-testid={`thread-row-${row.id}`}>
            <div className="group/row relative flex items-start">
                {nested ? <span className="w-4 shrink-0" /> : null}
                <Link
                    href={show.url(row.id)}
                    aria-current={active ? 'page' : undefined}
                    className={cn(
                        'flex min-w-0 flex-1 flex-col gap-0.5 rounded-control px-2 py-1.5 text-muted hover:bg-panel-2',
                        active && 'bg-brand-soft text-body hover:bg-brand-soft',
                        isClosed && 'opacity-70',
                    )}
                >
                    <span className="flex items-center gap-2">
                        <ThreadStatusDot row={row} />
                        <span className={cn('flex min-w-0 flex-1 items-center gap-1 text-[13px] text-body', nested && 'text-[12.5px]', isUnread && 'font-semibold')} data-testid={`thread-title-${row.id}`}>
                            {row.isPrivate ? <Lock size={11} className="shrink-0 text-faint" aria-hidden /> : null}
                            <span className="truncate">{row.title}</span>
                        </span>
                        {row.isStarred ? <Star size={11} className="shrink-0 fill-warn text-warn group-hover/row:hidden" aria-hidden data-testid={`thread-starred-${row.id}`} /> : null}
                        {isUnread ? <span role="img" aria-label="Unread" data-testid={`thread-unread-${row.id}`} className="size-1.5 shrink-0 rounded-full bg-info" /> : null}
                        <span className="tnum shrink-0 text-[11px] text-faint group-hover/row:invisible">{formatTime(row.lastActivityAt)}</span>
                    </span>
                    <span className="flex items-center gap-2 pl-4 text-[11.5px]">
                        {nested ? null : (
                            <span className="shrink-0 rounded bg-panel-2 px-1 text-[10.5px] text-body" data-testid={`thread-source-${row.id}`}>
                                {row.source.label}
                            </span>
                        )}
                        {row.needsYouLabel ? (
                            <span className={cn('truncate', row.needsYouReason === 'blocked' ? 'text-fail' : 'text-brand')} title={row.needsYouDetail ?? undefined}>
                                {row.needsYouLabel}
                            </span>
                        ) : row.status === 'waiting_for_repository' ? (
                            <span className="truncate text-muted" data-testid={`thread-waiting-repository-${row.id}`}>{STATUS_TEXT[row.status]}</span>
                        ) : row.repo ? (
                            <span className="truncate font-mono">{row.repo}</span>
                        ) : (
                            <span className="truncate">{STATUS_TEXT[row.status]}</span>
                        )}
                        {row.isPrivate ? <Badge tone="neutral" data-testid={`thread-visibility-${row.id}`}>{row.isShared ? 'Shared' : 'Private'}</Badge> : null}
                        {hasChildren && !isExpanded ? (
                            <span className="flex shrink-0 items-center gap-1" data-testid={`thread-dots-${row.id}`}>
                                {row.children.map((child) => (
                                    <ThreadStatusDot key={child.id} row={child} />
                                ))}
                            </span>
                        ) : null}
                        {nested ? null : others.length > 0 ? (
                            <Tooltip label={`${namesSentence(others)} ${others.length === 1 ? 'is' : 'are'} here`}>
                                <span className="ml-auto flex shrink-0">
                                    <PresenceStack members={presence.members} myId={myId} variant="row" testId={`thread-row-presence-${row.id}`} />
                                </span>
                            </Tooltip>
                        ) : (
                            <Tooltip label={`Started by ${row.starter.name}`}>
                                <span className="ml-auto flex shrink-0" data-testid={`thread-starter-${row.id}`}>
                                    {row.starter.key === 'yak' ? <YakAvatar className="size-5" /> : <PersonAvatar name={row.starter.name} avatarUrl={row.starter.avatarUrl} />}
                                </span>
                            </Tooltip>
                        )}
                    </span>
                    {row.review ? <ReviewLine review={row.review} /> : null}
                </Link>
                {nested ? null : (
                    <>
                        {isClosed && row.canDelete ? (
                            <button type="button" aria-label="Delete thread" title="Delete thread" data-testid={`thread-delete-${row.id}`} onClick={() => setIsConfirmingDelete(true)} className={cn(hoverControl, hasChildren ? 'right-[3.75rem]' : 'right-7')}>
                                <Trash2 size={12} aria-hidden />
                            </button>
                        ) : null}
                        <button type="button" aria-label={row.isStarred ? 'Remove star' : 'Star thread'} aria-pressed={row.isStarred} title={row.isStarred ? 'Remove star' : 'Star thread'} data-testid={`thread-star-${row.id}`} onClick={() => toggleStar(row.id)} className={cn(hoverControl, hasChildren ? 'right-9' : 'right-1.5')}>
                            <Star size={12} className={cn(row.isStarred && 'fill-warn text-warn')} aria-hidden />
                        </button>
                    </>
                )}
                {hasChildren ? (
                    <button
                        type="button"
                        aria-label={isExpanded ? 'Collapse sub-threads' : 'Expand sub-threads'}
                        aria-expanded={isExpanded}
                        data-testid={`thread-toggle-${row.id}`}
                        onClick={() => setIsExpanded((value) => !value)}
                        className="mt-2 mr-1 flex h-5 shrink-0 items-center gap-0.5 rounded-pill bg-panel-2 px-1.5 text-[11px] text-muted hover:text-body"
                    >
                        {row.children.length}
                        <ChevronRight size={10} className={cn('transition-transform', isExpanded && 'rotate-90')} />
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
                <div className="ml-2 border-l border-hair pl-1" data-testid={`thread-children-${row.id}`}>
                    {row.children.map((child) => (
                        <ThreadRow key={child.id} row={child} nested />
                    ))}
                </div>
            ) : null}
        </div>
    );
}
