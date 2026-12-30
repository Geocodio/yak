import { Button, IconButton, Spinner, cn, toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Pencil, X } from 'lucide-react';
import { useState } from 'react';
import { Prose } from '@/components/Prose';
import { SEVERITY_DOT, severityLabel } from '@/components/threads/reviews/reviewWords';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { ChangeDiff } from '@/threads/panels/review/FindingParts';
import { rating } from '@/routes/review-findings';
import { formatAgoLong } from '@/lib/format';
import type { DraftComment, ReviewThread, YakFinding } from '@/types/review-page';
import { CommentEditor, suggestionBlock } from './CommentEditor';
import type { ShownComment } from './draftChanges';
import { codePlace, parsePlace } from './place';
import { useReview } from './ReviewContext';

const CARD = 'rounded-card border border-hair bg-panel p-3 font-sans text-[13px] leading-normal text-body';

/** Where a comment of the pending review is now. */
export function draftCommentState({ state, place }: Pick<DraftComment, 'state' | 'place'>, isAuthor: boolean): string {
    if (state === 'saving') {
        return 'Saving';
    }
    if (state === 'failed') {
        return 'Not saved';
    }
    if (state === 'delete_failed') {
        return 'Not deleted';
    }
    if (isAuthor) {
        return 'Only you see it';
    }

    return state === 'saved' ? 'Also in your draft on GitHub' : parsePlace(place).kind === 'code' ? 'In the text of your review, because GitHub cannot show it on this line' : 'In the text of your review';
}

/** A comment of the person that nobody else sees yet. */
export function DraftCard({ comment, label }: { comment: ShownComment; label?: string }) {
    const { draft, headSha, pull } = useReview();
    const [isEditing, setIsEditing] = useState(false);
    const hasFailed = comment.state === 'failed' || comment.state === 'delete_failed';
    const tryAgain = () => {
        if (comment.state === 'delete_failed') {
            draft.removeComment(comment);
        } else if (draft.refused > 0) {
            draft.retry();
        } else {
            draft.changeComment(comment, comment.body, headSha);
        }
    };

    return (
        <article className={cn(CARD, hasFailed && 'bg-fail-soft')} aria-label="Your comment" data-testid="review-draft-comment" data-state={comment.state}>
            <header className="flex items-center gap-2 text-[12px] text-muted">
                {comment.state === 'saving' && <Spinner size="sm" />}
                <span className="min-w-0 flex-1">{label !== undefined && <><span className="font-medium">{label}</span> · </>}{draftCommentState(comment, pull.isAuthor)}</span>
                {!isEditing && (
                    <IconButton label="Change this comment" onClick={() => setIsEditing(true)}>
                        <Pencil size={13} aria-hidden />
                    </IconButton>
                )}
                <IconButton label="Delete this comment" onClick={() => draft.removeComment(comment)}>
                    <X size={14} aria-hidden />
                </IconButton>
            </header>
            {isEditing ? (
                <div className="mt-2">
                    <CommentEditor
                        initialText={comment.body}
                        saveLabel="Save"
                        suggestFrom={null}
                        onSave={(body) => {
                            draft.changeComment(comment, body, headSha);
                            setIsEditing(false);
                        }}
                        onCancel={() => setIsEditing(false)}
                    />
                </div>
            ) : (
                <p className="m-0 mt-1 whitespace-pre-wrap wrap-anywhere">{comment.body}</p>
            )}
            {hasFailed && !isEditing && (
                <div className="mt-2 flex flex-wrap items-center gap-2" role="alert">
                    <span className="min-w-0 flex-1 text-fail">{comment.error ?? 'GitHub did not take this comment.'}</span>
                    <Button onClick={tryAgain}>Try again</Button>
                </div>
            )}
        </article>
    );
}

/** A conversation on a line that is on GitHub already. */
export function ThreadCard({ thread }: { thread: ReviewThread }) {
    const [isOpen, setIsOpen] = useState(!thread.isResolved);
    const first = thread.comments[0];

    if (!isOpen) {
        return (
            <button type="button" className={cn(CARD, 'flex w-full cursor-pointer items-center gap-2 text-left text-muted hover:bg-panel-2')} onClick={() => setIsOpen(true)} data-testid="review-thread">
                <PersonAvatar name={first.author.name} avatarUrl={first.author.avatarUrl} size={18} />
                <span>Resolved: {thread.comments.length} {thread.comments.length === 1 ? 'comment' : 'comments'}</span>
            </button>
        );
    }

    return (
        <article className={cn(CARD, 'flex flex-col gap-3')} aria-label={`Comments of ${first.author.name}`} data-testid="review-thread">
            {thread.comments.map((comment, index) => (
                <div key={comment.id}>
                    <header className="flex items-center gap-2 text-[12px] text-muted">
                        <PersonAvatar name={comment.author.name} avatarUrl={comment.author.avatarUrl} size={18} />
                        <span className="font-medium text-body">{comment.author.name}</span>
                        <span>{formatAgoLong(comment.createdAt)}</span>
                        {index === 0 && (
                            <a href={comment.url} target="_blank" rel="noreferrer" className="ml-auto hover:text-body hover:underline">
                                {thread.isResolved ? 'Resolved on GitHub' : 'Open on GitHub'}
                            </a>
                        )}
                    </header>
                    <Prose html={comment.bodyHtml} className="mt-1 text-[13px]" />
                </div>
            ))}
        </article>
    );
}

function plainText(html: string): string {
    return (new DOMParser().parseFromString(html, 'text/html').body.textContent ?? '').trim();
}

/** A finding of Yak's review on its line. */
export function FindingCard({ finding }: { finding: YakFinding }) {
    const { draft, headSha } = useReview();
    const [isDismissing, setIsDismissing] = useState(false);
    const add = () => {
        const change = finding.change === null || finding.change.original.length === 0 ? null : suggestionBlock(finding.change.replacement.join('\n'));
        draft.addComment({ place: codePlace(finding.file, 'new', finding.line), startLine: finding.startLine, headSha: finding.sha ?? headSha, pageSha: headSha, body: [finding.title, plainText(finding.restHtml), change].filter(Boolean).join('\n\n'), quote: null });
    };
    const dismiss = () =>
        router.post(rating.url(finding.id), { value: 'down' }, {
            preserveScroll: true,
            preserveState: true,
            only: ['yakReview', 'flash'],
            onStart: () => setIsDismissing(true),
            onFinish: () => setIsDismissing(false),
            onSuccess: () => toast.success('Yak learns from this.'),
            onError: () => toast.error('Yak could not save this. Try again.'),
        });

    return (
        <article className="rounded-card bg-accent-soft p-3 font-sans text-[13px] leading-normal text-body" aria-label={`Yak: ${finding.title}`} data-testid="review-finding" data-finding-id={finding.id}>
            <h3 className="m-0 flex items-start gap-2 text-[13px] font-semibold">
                <span className={cn('mt-[7px] size-2 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint' : SEVERITY_DOT[finding.severity])} role="img" aria-label={severityLabel(finding)} />
                <span className="min-w-0 wrap-anywhere" dangerouslySetInnerHTML={{ __html: finding.titleHtml }} />
            </h3>
            {finding.restHtml !== '' && <Prose html={finding.restHtml} className="mt-1 text-[13px]" />}
            {finding.change !== null && <div className="mt-2"><ChangeDiff change={finding.change} /></div>}
            <div className="mt-2.5 flex flex-wrap items-center gap-2">
                <Button onClick={add}>Add to review</Button>
                <Button variant="tertiary" onClick={dismiss} pending={isDismissing}>
                    Not a problem
                </Button>
            </div>
        </article>
    );
}
