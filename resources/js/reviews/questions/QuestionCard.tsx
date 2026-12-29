import { Button } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { useState, type MouseEvent } from 'react';
import { isOpen } from '@/ask/progress';
import { Prose } from '@/components/Prose';
import { formatMoment } from '@/components/accounts/routing/routes';
import { claudeAccounts } from '@/routes/settings';
import { CommentForm } from './CommentForm';
import { commentFrom, placeLabel } from './places';
import type { ReviewQuestion } from './types';
import type { ReviewQuestions, UnsentQuestion } from './useReviewQuestions';

type Props = {
    review: ReviewQuestions;
    question: ReviewQuestion;
    /** Takes the person to a place: the one of the question, or one that the answer names. */
    onOpenPlace: (place: string) => void;
    /** Shows where the question was asked, for the list. At the place itself it says nothing new. */
    showPlace?: boolean;
    /** The line of the question is not in the pull request any more. */
    isGone?: boolean;
};

/** One question and its answer, at its place and under "Questions". */
export function QuestionCard({ review, question, onOpenPlace, showPlace = false, isGone = false }: Props) {
    const [isCommenting, setCommenting] = useState(false);

    const openSource = (event: MouseEvent): void => {
        const link = (event.target as Element).closest('a[href^="#"]');

        if (link !== null) {
            event.preventDefault();
            onOpenPlace(decodeURI(link.getAttribute('href')!.slice(1)));
        }
    };

    return (
        <article className="flex flex-col gap-2 rounded-card border border-hair bg-panel p-3 text-[12.5px]" data-testid="review-question">
            {showPlace && (
                <div className="flex items-center gap-2 text-[12px] text-muted">
                    {isGone || question.place === 'all' ? (
                        <span>{placeLabel(question.place)}</span>
                    ) : (
                        <button type="button" className="underline underline-offset-[3px] hover:text-body" onClick={() => onOpenPlace(question.place)}>{placeLabel(question.place)}</button>
                    )}
                    {isGone && <span className="rounded-full bg-panel-2 px-2 text-[11px]" data-testid="review-question-gone">This line is gone</span>}
                </div>
            )}
            {showPlace && question.quote !== null && <p className="truncate rounded-control bg-panel-2 px-2 py-1 font-mono text-[11.5px] text-muted">{question.quote}</p>}
            <p className="font-medium text-body">{question.question}</p>
            {isOpen(question) && (
                <p className="flex items-center gap-2 text-muted" role="status">
                    <span className="size-2 shrink-0 animate-pulse rounded-full bg-accent motion-reduce:animate-none" aria-hidden />
                    {question.activity ?? 'Yak is looking'}
                </p>
            )}
            {question.answerHtml !== null ? (
                <div onClick={openSource}>
                    <Prose html={question.answerHtml} className="text-[12.5px]" />
                </div>
            ) : (
                question.answer !== null && <p className="whitespace-pre-wrap text-body">{question.answer}</p>
            )}
            {(question.state === 'failed' || question.state === 'stopped') && (
                <div className="flex flex-col gap-2" data-testid="review-question-failed">
                    <p className="flex items-start gap-2 text-body">
                        <span className="mt-1.5 size-2 shrink-0 rounded-full bg-fail" aria-hidden />
                        <span>{question.failure ?? 'Yak could not answer.'} {question.retryAt !== null && `It works again ${formatMoment(question.retryAt)}. `}Your question is still here.</span>
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="secondary" className="h-7" disabled={!review.isOnline || review.unsent.some((entry) => entry.insteadOf === question.id)} onClick={() => review.askAgain(question)}>Ask again</Button>
                        {question.isAccountProblem && <Link href={claudeAccounts.url()} className="text-muted underline underline-offset-[3px]">Pick another account</Link>}
                    </div>
                </div>
            )}
            {question.state === 'answered' &&
                (isCommenting ? (
                    <CommentForm review={review} spot={question} initialBody={commentFrom(question.answer ?? '')} onClose={() => setCommenting(false)} />
                ) : (
                    <Button variant="secondary" className="h-7 self-start" onClick={() => setCommenting(true)}>Add to review</Button>
                ))}
        </article>
    );
}

/** A question that did not reach the server yet. */
export function UnsentCard({ review, entry }: { review: ReviewQuestions; entry: UnsentQuestion }) {
    return (
        <article className="flex flex-col gap-2 rounded-card border border-hair bg-panel p-3 text-[12.5px]" data-testid="review-question-unsent">
            <p className="font-medium text-body">{entry.question}</p>
            <p className="text-muted" role="status">
                {entry.status === 'sending' ? 'Sending' : entry.status === 'failed' ? entry.error : review.isOnline ? 'Yak could not be reached. It tries again by itself.' : 'You are offline. Yak gets this when you are back.'}
            </p>
            {entry.status === 'failed' && <Button variant="secondary" className="h-7 self-start" onClick={() => review.sendAgain(entry)}>Ask again</Button>}
        </article>
    );
}
