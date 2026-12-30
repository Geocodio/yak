import { Badge, Button, Skeleton, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { GitPullRequest, GitPullRequestDraft, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { formatAgo } from '@/lib/format';
import { YAK_REVIEWS, type ReviewSection } from '@/lib/reviewList';
import type { ReviewRow } from '@/types/reviewList';

const ROWS_SHOWN = 4;
const GRID = 'grid grid-cols-[16px_minmax(0,1fr)_auto] items-start gap-x-3 px-4 py-2.5 @2xl:grid-cols-[16px_minmax(0,1fr)_150px_110px_90px_36px] @2xl:items-center @2xl:px-5';
const DOTS: Record<ReviewRow['yakReview'], string> = { ok: 'bg-ok', notes: 'bg-warn', none: 'bg-faint' };

function YakReview({ review, className }: { review: ReviewRow['yakReview']; className?: string }) {
    return (
        <span className={cn('items-center gap-1.5 whitespace-nowrap', className)}>
            <span className={cn('size-2 shrink-0 rounded-full', DOTS[review])} aria-hidden />
            {YAK_REVIEWS[review]}
        </span>
    );
}

function Row({ row }: { row: ReviewRow }) {
    const Icon = row.isDraft ? GitPullRequestDraft : GitPullRequest;
    const author = row.author.isYou ? 'You' : row.author.name;
    const age = row.openedAt === null ? '' : formatAgo(row.openedAt).replace(' ago', '');

    return (
        <li>
            <Link href={row.href} className={cn(GRID, 'rounded-control hover:bg-panel-2 focus-visible:bg-panel-2')} data-testid={`review-row-${row.repo}-${row.number}`}>
                <Icon size={16} className={cn('mt-0.5 @2xl:mt-0', row.isDraft ? 'text-muted' : 'text-ok')} aria-label={row.isDraft ? 'Draft pull request' : 'Open pull request'} />
                <span className="min-w-0">
                    <span className="block text-[14px] font-medium text-body @2xl:truncate">{row.title}</span>
                    <span className="mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] text-muted">
                        <span className="min-w-0 truncate font-mono">
                            {row.repo} #{row.number}
                        </span>
                        {row.isDraft && <Badge>Draft</Badge>}
                        {row.since !== null && (
                            <Badge>
                                <RefreshCw size={11} className="mr-1 inline" aria-hidden />
                                {row.since}
                            </Badge>
                        )}
                        {row.issues.length > 0 && <span className="truncate">{row.issues.join(', ')}</span>}
                        <span className="@2xl:hidden">{author}</span>
                        <YakReview review={row.yakReview} className="inline-flex @2xl:hidden" />
                        {row.unsentComments > 0 && (
                            <span title="Also on GitHub, only you see it">
                                <Badge tone="warn">
                                    {row.unsentComments} {row.unsentComments === 1 ? 'comment' : 'comments'} not sent
                                </Badge>
                            </span>
                        )}
                        {row.approvedBy.length > 0 && <span className="truncate">Approved by {row.approvedBy.join(', ')}</span>}
                    </span>
                </span>
                <YakReview review={row.yakReview} className="hidden text-[12px] text-muted @2xl:flex" />
                <span className="hidden min-w-0 items-center gap-2 text-[12px] text-muted @2xl:flex">
                    {row.author.isYak ? <YakAvatar /> : <PersonAvatar name={row.author.name} />}
                    <span className="truncate">{author}</span>
                </span>
                <span className="tnum hidden text-[12px] whitespace-nowrap @2xl:block">
                    <span className="text-ok">+{row.additions}</span> <span className="text-fail">-{row.deletions}</span>
                </span>
                <span className="tnum text-right text-[12px] text-muted" title="Open for">
                    {age}
                </span>
            </Link>
        </li>
    );
}

/** A long group shows its first rows, with the rest one click away. */
function Block({ title, rows, isLong }: { title: string | null; rows: ReviewRow[]; isLong: boolean }) {
    const [isOpen, setIsOpen] = useState(false);
    const shown = isLong && !isOpen ? rows.slice(0, ROWS_SHOWN) : rows;

    return (
        <>
            {title !== null && (
                <h3 className="px-4 pt-4 pb-1 text-[12px] font-semibold text-muted @2xl:px-5">
                    {title} <span className="tnum font-normal text-faint">{rows.length}</span>
                </h3>
            )}
            <ul>
                {shown.map((row) => (
                    <Row key={row.id} row={row} />
                ))}
            </ul>
            {shown.length < rows.length && (
                <div className="px-4 py-1 @2xl:px-12">
                    <Button variant="tertiary" onClick={() => setIsOpen(true)} data-testid="review-show-more">
                        Show more ({rows.length - shown.length})
                    </Button>
                </div>
            )}
        </>
    );
}

export function ReviewSections({ sections }: { sections: ReviewSection[] }) {
    return (
        <div className="pb-8">
            {sections.map((section) => (
                <section key={section.key} data-testid={`review-section-${section.key}`}>
                    {section.title !== null && (
                        <header className="flex flex-wrap items-baseline gap-x-2.5 px-4 pt-5 pb-1 @2xl:px-5">
                            <h2 className="text-[15px] font-semibold tracking-tight">{section.title}</h2>
                            <span className="text-[12px] text-muted">{section.count ?? section.note}</span>
                        </header>
                    )}
                    {section.blocks.map((block) => (
                        <Block key={block.key} title={block.title} rows={block.rows} isLong={block.title !== null || section.title !== null} />
                    ))}
                </section>
            ))}
        </div>
    );
}

export function ReviewListSkeleton() {
    return (
        <div role="status" aria-label="Loading pull requests" className="pt-3" data-testid="review-loading">
            {['62%', '48%', '70%', '40%', '55%'].map((width) => (
                <div key={width} className={GRID}>
                    <Skeleton className="size-3.5" />
                    <div className="space-y-2">
                        <div style={{ width }}>
                            <Skeleton className="h-3.5 w-full" />
                        </div>
                        <Skeleton className="h-2.5 w-1/4" />
                    </div>
                    {[0, 1, 2].map((column) => (
                        <Skeleton key={column} className="hidden h-2.5 w-2/3 @2xl:block" />
                    ))}
                </div>
            ))}
        </div>
    );
}

export function ReviewListEmpty({ title, body, action, testId }: { title: string; body?: string; action?: ReactNode; testId: string }) {
    return (
        <div className="flex flex-col items-center gap-2 px-6 py-24 text-center" data-testid={testId} role={testId === 'review-unreachable' ? 'alert' : undefined}>
            <YakAvatar className="size-12 rounded-[14px] [&_svg]:size-9" />
            <h2 className="mt-2 text-[15px] font-semibold">{title}</h2>
            {body !== undefined && <p className="max-w-[46ch] text-[13px] text-muted">{body}</p>}
            {action !== undefined && <div className="mt-2">{action}</div>}
        </div>
    );
}
