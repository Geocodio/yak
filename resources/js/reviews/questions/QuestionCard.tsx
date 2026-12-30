import { Button } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { useState, type MouseEvent } from 'react';
import { isOpen } from '@/ask/progress';
import { Prose } from '@/components/Prose';
import { formatMoment } from '@/components/accounts/routing/routes';
import { claudeAccounts } from '@/routes/settings';
import { CommentEditor } from '../CommentEditor';
import { parsePlace, placeLabel } from '../place';
import { useReview } from '../ReviewContext';
import { useQuestions } from './context';
import { commentFrom, startLineOf } from './places';
import type { ReviewQuestion } from './types';
import type { UnsentQuestion } from './useReviewQuestions';

const LOST = { gone: 'This line is gone', outside: 'Not in the changes' } as const;

/** One question and its answer, at its place and under "Questions". `isListed` says where it was asked, for the list. */
export function QuestionCard({ question, isListed = false }: { question: ReviewQuestion; isListed?: boolean }) {
    const { showPlace, hasApp } = useReview();
    const questions = useQuestions();
    const standing = questions.standing(question);
    const lost = standing === 'gone' || standing === 'outside' ? LOST[standing] : null;
    const hasNoLine = question.place === 'all' || (!hasApp && parsePlace(question.place).kind === 'app');

    const openSource = (event: MouseEvent): void => {
        const link = (event.target as Element).closest('a[href^="#"]');

        if (link !== null) {
            event.preventDefault();
            showPlace(decodeURI(link.getAttribute('href')!.slice(1)));
        }
    };

    return (
        <article className="flex flex-col gap-2 rounded-card border border-hair bg-panel p-3 text-[12.5px]" data-testid="review-question">
            {isListed && (
                <div className="flex items-center gap-2 text-[12px] text-muted">
                    {standing === 'gone' || hasNoLine ? (
                        <span>{placeLabel(question.place)}</span>
                    ) : (
                        <button type="button" className="cursor-pointer underline underline-offset-[3px] hover:text-body" onClick={() => showPlace(question.place)}>{placeLabel(question.place)}</button>
                    )}
                    {lost !== null && <span className="rounded-full bg-panel-2 px-2 text-[11px]" data-testid="review-question-gone">{lost}</span>}
                </div>
            )}
            {isListed && question.quote !== null && <p className="m-0 truncate rounded-control bg-panel-2 px-2 py-1 font-mono text-[11.5px] text-muted">{question.quote}</p>}
            <p className="m-0 font-medium text-body">{question.question}</p>
            {isOpen(question) && (
                <p className="m-0 flex items-center gap-2 text-muted" role="status">
                    <span className="size-2 shrink-0 animate-pulse rounded-full bg-accent motion-reduce:animate-none" aria-hidden />
                    {question.activity ?? 'Yak is looking'}
                </p>
            )}
            {question.answerHtml !== null ? (
                <div onClick={openSource}>
                    <Prose html={question.answerHtml} className="text-[12.5px]" />
                </div>
            ) : (
                question.answer !== null && <p className="m-0 whitespace-pre-wrap text-body">{question.answer}</p>
            )}
            {(question.state === 'failed' || question.state === 'stopped') && (
                <div className="flex flex-col gap-2" data-testid="review-question-failed">
                    <p className="m-0 flex items-start gap-2 text-body">
                        <span className="mt-1.5 size-2 shrink-0 rounded-full bg-fail" aria-hidden />
                        <span>{question.failure ?? 'Yak could not answer.'} {question.retryAt !== null && `It works again ${formatMoment(question.retryAt)}. `}Your question is still here.</span>
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="secondary" className="h-7" disabled={!questions.isOnline || questions.unsent.some((entry) => entry.insteadOf === question.id)} onClick={() => questions.askAgain(question)}>Ask again</Button>
                        {question.isAccountProblem && <Link href={claudeAccounts.url()} className="text-muted underline underline-offset-[3px]">Pick another account</Link>}
                    </div>
                </div>
            )}
            {question.state === 'answered' && <AnswerComment question={question} />}
        </article>
    );
}

/** Turns an answer into a comment of the pending review, which the person changes first. */
function AnswerComment({ question }: { question: ReviewQuestion }) {
    const { draft, headSha } = useReview();
    const { commitOfLine } = useQuestions();
    const [state, setState] = useState<'closed' | 'writing' | 'added'>('closed');

    if (state === 'added') {
        return <p className="m-0 text-[12px] text-muted" role="status" data-testid="review-comment-added">Added to your review. Only you see it until you send the review.</p>;
    }

    if (state === 'closed') {
        return <Button variant="secondary" className="h-7 self-start" onClick={() => setState('writing')}>Add to review</Button>;
    }

    const add = (body: string) => {
        // GitHub takes a line only while the words are still on it. Everything else goes into the text of the review.
        const commit = commitOfLine(question);
        draft.addComment({ place: question.place, startLine: startLineOf(question.place, question.quote), headSha: commit ?? headSha, pageSha: headSha, body, quote: question.quote, isKept: commit === null });
        setState('added');
    };

    return <CommentEditor initialText={commentFrom(question.answer ?? '')} saveLabel="Add to review" suggestFrom={null} onSave={add} onCancel={() => setState('closed')} />;
}

/** A question that did not reach the server yet. */
export function UnsentCard({ entry }: { entry: UnsentQuestion }) {
    const { isOnline, sendAgain } = useQuestions();

    return (
        <article className="flex flex-col gap-2 rounded-card border border-hair bg-panel p-3 text-[12.5px]" data-testid="review-question-unsent">
            <p className="m-0 font-medium text-body">{entry.question}</p>
            <p className="m-0 text-muted" role="status">
                {entry.status === 'sending' ? 'Sending' : entry.status === 'failed' ? entry.error : isOnline ? 'Yak could not be reached. It tries again by itself.' : 'You are offline. Yak gets this when you are back.'}
            </p>
            {entry.status === 'failed' && <Button variant="secondary" className="h-7 self-start" onClick={() => sendAgain(entry)}>Ask again</Button>}
        </article>
    );
}
