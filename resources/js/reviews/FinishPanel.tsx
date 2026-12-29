import { Popover } from '@base-ui/react/popover';
import { Button, IconButton, RadioGroup, Sheet, Textarea, cn } from '@geocodio/console-ui';
import { X } from 'lucide-react';
import { useEffect, useState, type ReactNode, type RefObject } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import type { DraftComment } from '@/types/review-page';
import { draftCommentState } from './CommentCards';
import { placeLabel } from './place';
import { firstName, useReview } from './ReviewContext';
import { keep } from './useReviewDraft';

export type Outcome = 'COMMENT' | 'APPROVE' | 'REQUEST_CHANGES';

const SEND: Record<Outcome, string> = { COMMENT: 'Send comments on GitHub', APPROVE: 'Approve on GitHub', REQUEST_CHANGES: 'Request changes on GitHub' };

/** The message of the review. It waits in the browser until the review is sent. */
export function useReviewMessage(key: string): [string, (message: string) => void] {
    const [message, setMessage] = useState(() => {
        try {
            return localStorage.getItem(key) ?? '';
        } catch {
            return '';
        }
    });

    useEffect(() => keep(key, message === '' ? null : message), [key, message]);

    return [message, setMessage];
}

function CommentList({ comments }: { comments: DraftComment[] }) {
    const { draft, pull } = useReview();

    return comments.length === 0 ? null : (
        <ul className="m-0 max-h-56 list-none divide-y divide-hair overflow-y-auto border-b border-hair p-0" data-testid="review-finish-comments">
            {comments.map((comment, index) => (
                <li key={index} className="flex items-start gap-2 py-2.5 first:pt-0">
                    <div className="min-w-0 flex-1">
                        <p className="m-0 truncate text-[12px] font-medium text-muted">{placeLabel(comment.place, comment.startLine)}</p>
                        <p className="m-0 line-clamp-3 whitespace-pre-wrap wrap-anywhere">{comment.body}</p>
                        <p className={cn('m-0 text-[12px] text-muted', comment.state === 'failed' && 'text-fail')}>{comment.error ?? draftCommentState(comment, pull.isAuthor)}</p>
                    </div>
                    <IconButton label={`Delete the comment on ${placeLabel(comment.place, comment.startLine)}`} onClick={() => draft.removeComment(comment)}>
                        <X size={14} aria-hidden />
                    </IconButton>
                </li>
            ))}
        </ul>
    );
}

export type FinishProps = {
    message: string;
    onMessage: (message: string) => void;
    outcome: Outcome;
    onOutcome: (outcome: Outcome) => void;
    isPending: boolean;
    /** Why GitHub did not take the review. */
    problem: string | null;
    isOnline: boolean;
    onSend: () => void;
};

/** What a person sends to GitHub: their comments, a message and the outcome. */
export function FinishReview({ message, onMessage, outcome, onOutcome, isPending, problem, isOnline, onSend }: FinishProps) {
    const { draft, pull } = useReview();
    const isOpen = pull.state === 'open';
    const chosen = isOpen ? outcome : 'COMMENT';
    const isEmpty = chosen === 'COMMENT' && draft.comments.length === 0 && message.trim() === '';

    return (
        <div className="flex flex-col gap-3 text-[13px]" data-testid="review-finish">
            <CommentList comments={draft.comments} />
            {problem !== null && <JobFailure title="GitHub did not take the review. Everything you wrote is still here." message={problem} onRetry={onSend} isRetrying={isPending} />}
            <Textarea value={message} onChange={(event) => onMessage(event.target.value)} rows={2} placeholder={`A message for ${firstName(pull.author.name)}`} aria-label={`A message for ${firstName(pull.author.name)}`} className="max-h-60 [field-sizing:content]" />
            {isOpen ? (
                <RadioGroup
                    label="Outcome"
                    value={outcome}
                    onChange={(value) => onOutcome(value as Outcome)}
                    options={[
                        { value: 'COMMENT', label: 'Comment', description: 'Say something, decide nothing' },
                        { value: 'APPROVE', label: 'Approve', description: 'It can merge' },
                        { value: 'REQUEST_CHANGES', label: 'Request changes', description: 'It cannot merge yet' },
                    ]}
                    className="[&_label]:rounded-card [&_label]:border [&_label]:border-hair [&_label]:p-3 [&_label:has([data-checked])]:border-accent [&_label:has([data-checked])]:bg-accent-soft"
                />
            ) : (
                <p className="m-0 text-muted">This pull request is {pull.state}. You can still send comments.</p>
            )}
            <Button variant="primary" className="w-full justify-center max-lg:h-11" onClick={onSend} pending={isPending} disabled={isEmpty || !isOnline} data-testid="review-send">
                {SEND[chosen]}
            </Button>
            <p className="m-0 text-center text-[12px] text-balance text-muted">
                {!isOnline ? 'You are offline. You can send your review when you are back.' : isEmpty ? 'Write a comment or a message first.' : 'Posted as you, in one review. Until then only you see it, here and on GitHub.'}
            </p>
        </div>
    );
}

type SelfProps = Pick<FinishProps, 'message' | 'onMessage' | 'problem' | 'isOnline'> & { pending: 'fixes' | 'good' | null; hasThread: boolean; onFixes: () => void; onGood: () => void; onSkip: () => void };

/** What an author does after they looked at their own change: have it fixed, or call it good. */
export function FinishSelfReview({ message, onMessage, problem, isOnline, pending, hasThread, onFixes, onGood, onSkip }: SelfProps) {
    const { draft } = useReview();
    const hasFixes = draft.comments.length > 0 || message.trim() !== '';

    return (
        <div className="flex flex-col gap-3 text-[13px]" data-testid="review-finish-self">
            <CommentList comments={draft.comments} />
            {problem !== null && <JobFailure title="That did not work. Everything you wrote is still here." message={problem} />}
            <Textarea value={message} onChange={(event) => onMessage(event.target.value)} rows={2} placeholder={draft.comments.length > 0 ? 'Something else to fix' : 'Something to fix'} aria-label="Something to fix" className="max-h-60 [field-sizing:content]" />
            <Button variant={hasFixes ? 'primary' : 'secondary'} className="w-full justify-center max-lg:h-11" onClick={onFixes} pending={pending === 'fixes'} disabled={!hasFixes || pending !== null || !isOnline}>
                Ask Yak to fix this
            </Button>
            <Button variant={hasFixes ? 'secondary' : 'primary'} className="w-full justify-center max-lg:h-11" onClick={onGood} pending={pending === 'good'} disabled={pending !== null || !isOnline}>
                {hasFixes ? 'It is good without these fixes' : 'It is good'}
            </Button>
            <p className="m-0 text-center text-[12px] text-balance text-muted">
                {isOnline ? `Yak fixes it in ${hasThread ? 'the thread that made this pull request' : 'a new thread'}. Others do not see your self-review.` : 'You are offline. Your comments stay here until you are back.'}
            </p>
            <Button variant="link" className="self-center" onClick={onSkip}>
                Skip it: ask a reviewer or merge
            </Button>
        </div>
    );
}

/** The panel around it: under the button on a wide screen, from the bottom on a phone. */
export function FinishPanel({ title, isOpen, onOpen, isPhone, anchor, children }: { title: string; isOpen: boolean; onOpen: (isOpen: boolean) => void; isPhone: boolean; anchor: RefObject<HTMLElement | null>; children: ReactNode }) {
    if (isPhone) {
        return (
            <Sheet open={isOpen} onOpenChange={onOpen} title={title} side="bottom">
                <div className="max-h-[78dvh] overflow-y-auto px-4 pb-[calc(1rem+env(safe-area-inset-bottom))]">{children}</div>
            </Sheet>
        );
    }

    return (
        <Popover.Root open={isOpen} onOpenChange={(next, details) => (next || details.reason !== 'outside-press' || !anchor.current?.contains(details.event.target as Node)) && onOpen(next)}>
            <Popover.Portal>
                <Popover.Positioner anchor={anchor} side="bottom" align="end" sideOffset={8} collisionPadding={12} className="z-50">
                    <Popover.Popup className="ui-popup max-h-[var(--available-height)] w-[27rem] max-w-[calc(100vw-1.5rem)] overflow-y-auto rounded-card border border-hair bg-panel p-4 shadow-overlay outline-none" data-testid="review-finish-panel">
                        <Popover.Title className="m-0 mb-3 text-[14.5px] font-semibold">{title}</Popover.Title>
                        {children}
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
