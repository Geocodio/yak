import { createContext, useContext, useState } from 'react';
import { cn } from '@geocodio/console-ui';
import { ChevronDown, ChevronUp, CornerDownLeft, FileText, GitCommitHorizontal, MessageCircle } from 'lucide-react';
import { Prose } from '@/components/Prose';
import type { RunSummary } from '@/types/thread-events';
import type { ThreadReview } from '@/types/threads';

export type ReviewComment = ThreadReview['comments'][number];

/** The review comments of the thread's messages by id, so a reply in a run summary names the comment it answers. */
export const ReviewCommentsContext = createContext<Map<number, ReviewComment>>(new Map());

/** How many changes the folded card shows. */
const FOLDED_CHANGES = 3;

/** A follow-up run's summary as one card: its changes, folded to the first few, its replies to review comments, and the PR description it wrote, folded. */
export function RunSummaryCard({ summary }: { summary: RunSummary }) {
    const [isOpen, setIsOpen] = useState(false);
    const [isDescriptionOpen, setIsDescriptionOpen] = useState(false);
    const comments = useContext(ReviewCommentsContext);
    const shownChanges = isOpen ? summary.changes : summary.changes.slice(0, FOLDED_CHANGES);
    const hiddenCount = summary.changes.length - shownChanges.length;
    // Changes are clipped to one line while folded, so any change, reply or intro gives the card something to open.
    const canOpen = summary.changes.length > 0 || summary.replies.length > 0 || summary.introHtml !== '';

    return (
        <section className="mt-1.5 overflow-hidden rounded-xl border border-hair bg-panel" aria-label="Run summary" data-testid="run-summary">
            <div className="flex items-center gap-2.5 border-b border-hair px-4 py-2.5">
                <GitCommitHorizontal className="size-4 text-muted" aria-hidden />
                <span className="text-[13.5px] font-semibold text-body">What changed in this run</span>
                {summary.changes.length > 0 && <span className="text-[12.5px] text-muted">{summary.changes.length === 1 ? '1 change' : `${summary.changes.length} changes`}</span>}
            </div>

            {isOpen && summary.introHtml !== '' && <Prose html={summary.introHtml} className="px-4 pt-3" />}

            {shownChanges.length > 0 && (
                <ul className="flex flex-col gap-2 px-4 pt-3 pb-1.5" data-testid="run-summary-changes">
                    {shownChanges.map((html, index) => (
                        <li key={index} className="flex gap-2.5">
                            <span className="mt-[9px] size-[5px] shrink-0 rounded-pill bg-faint" aria-hidden />
                            <Prose html={html} className={cn('min-w-0 flex-1 [&_p]:m-0', !isOpen && 'line-clamp-1')} />
                        </li>
                    ))}
                    {hiddenCount > 0 && (
                        <li className="flex gap-2.5 text-[13px] text-muted">
                            <span className="mt-[9px] size-[5px] shrink-0 rounded-pill bg-hair-strong" aria-hidden />
                            and {hiddenCount} more
                        </li>
                    )}
                </ul>
            )}

            {summary.replies.length > 0 && (
                <div className="mx-4 mt-2 border-t border-hair py-2.5" data-testid="run-summary-replies">
                    <div className="flex items-center gap-2.5 text-[13px] text-body">
                        <MessageCircle className="size-4 text-muted" aria-hidden />
                        <span>
                            Replied to <span className="font-medium">{summary.replies.length === 1 ? '1 review comment' : `${summary.replies.length} review comments`}</span>
                        </span>
                        {!isOpen && summary.replies.length === 1 && <CommentLink comment={comments.get(summary.replies[0].commentId)} className="ml-auto" />}
                    </div>
                    {isOpen && (
                        <div className="mt-2 flex flex-col gap-2 pl-6.5">
                            {summary.replies.map((reply) => {
                                const comment = comments.get(reply.commentId);

                                return (
                                    <div key={reply.commentId} className="flex flex-col gap-2 rounded-lg border border-hair bg-panel-2/50 px-3.5 py-3" data-testid="run-summary-reply">
                                        <div className="flex flex-wrap items-center gap-1.5 text-[12px] text-muted">
                                            {comment?.author && <span className="font-medium text-body">{comment.author}</span>}
                                            <CommentLink comment={comment} prefix={comment?.author ? 'on' : undefined} />
                                        </div>
                                        {comment && <Prose html={comment.bodyHtml} className="text-muted [&_p]:m-0" />}
                                        <div className="flex items-start gap-2">
                                            <CornerDownLeft className="mt-1 size-3.5 shrink-0 text-faint" aria-hidden />
                                            <Prose html={reply.html} className="min-w-0 flex-1 [&_p]:m-0" />
                                        </div>
                                    </div>
                                );
                            })}
                        </div>
                    )}
                </div>
            )}

            {summary.descriptionHtml !== null && (
                <div className="mx-4 border-t border-hair py-2.5" data-testid="run-summary-description">
                    <div className="flex items-center gap-2.5 text-[13px] text-body">
                        <FileText className="size-4 text-muted" aria-hidden />
                        <span>
                            Updated the <span className="font-medium">PR description</span>
                        </span>
                        <button type="button" onClick={() => setIsDescriptionOpen(!isDescriptionOpen)} aria-expanded={isDescriptionOpen} className="ml-auto inline-flex cursor-pointer items-center gap-1 text-[12.5px] text-accent-text hover:underline" data-testid="run-summary-description-toggle">
                            {isDescriptionOpen ? 'Hide' : 'Show'}
                            {isDescriptionOpen ? <ChevronUp className="size-3" aria-hidden /> : <ChevronDown className="size-3" aria-hidden />}
                        </button>
                    </div>
                    {isDescriptionOpen && <Prose html={summary.descriptionHtml} className="mt-2 rounded-lg border border-hair px-4 py-3" />}
                </div>
            )}

            {canOpen && (
                <button
                    type="button"
                    onClick={() => setIsOpen(!isOpen)}
                    aria-expanded={isOpen}
                    className="flex min-h-11 w-full cursor-pointer items-center justify-center gap-1.5 border-t border-hair bg-panel-2/50 text-[12.5px] text-body hover:bg-panel-2"
                    data-testid="run-summary-toggle"
                >
                    {isOpen ? 'Show less' : 'Show the full summary'}
                    {isOpen ? <ChevronUp className="size-3.5" aria-hidden /> : <ChevronDown className="size-3.5" aria-hidden />}
                </button>
            )}
        </section>
    );
}

/** Where a review comment sits, linked to it on GitHub. */
function CommentLink({ comment, prefix, className }: { comment: ReviewComment | undefined; prefix?: string; className?: string }) {
    if (comment === undefined) {
        return <span className={cn('text-[12.5px] text-muted', className)}>a review comment</span>;
    }

    const place = comment.file === null ? 'the pull request' : comment.line === null ? comment.file : `${comment.file}:${comment.line}`;

    return (
        <span className={cn('inline-flex min-w-0 items-center gap-1.5 text-[12.5px]', className)}>
            {prefix && <span className="text-muted">{prefix}</span>}
            {comment.url ? (
                <a href={comment.url} target="_blank" rel="noreferrer" className="truncate text-accent-text hover:underline">
                    {place}
                </a>
            ) : (
                <span className="truncate text-muted">{place}</span>
            )}
        </span>
    );
}
