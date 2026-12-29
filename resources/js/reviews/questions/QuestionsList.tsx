import { Button, Skeleton } from '@geocodio/console-ui';
import { QuestionCard, UnsentCard } from './QuestionCard';
import { WHOLE_QUESTIONS } from './places';
import type { ReviewQuestion } from './types';
import type { ReviewQuestions } from './useReviewQuestions';

type Props = {
    review: ReviewQuestions;
    onOpenPlace: (place: string) => void;
    /** Whether the line of a question is not in the pull request any more: see `isPlaceGone`. */
    isGone: (question: ReviewQuestion) => boolean;
};

/** The tab "Questions": everything this person asked in this review. Its number is `review.questions.length`. */
export function QuestionsList({ review, onOpenPlace, isGone }: Props) {
    if (review.load === 'loading') {
        return (
            <div className="flex flex-col gap-2 p-3" aria-busy="true" aria-label="Loading your questions">
                <Skeleton className="h-20 w-full" />
                <Skeleton className="h-20 w-full" />
            </div>
        );
    }

    if (review.load === 'failed') {
        return (
            <div className="flex flex-col items-start gap-2 p-3 text-[12.5px]" role="alert">
                <p className="text-body">Yak could not load your questions.</p>
                <Button variant="secondary" className="h-7" onClick={review.readAgain}>Try again</Button>
            </div>
        );
    }

    return (
        <div className="flex flex-col gap-2 p-3" data-testid="review-questions">
            {!review.isOnline && <p className="text-[12.5px] text-muted" role="status">You are offline.</p>}
            {review.questions.length === 0 && review.unsent.length === 0 && (
                <div className="flex flex-col items-start gap-2 text-[12.5px]" data-testid="review-questions-empty">
                    <p className="font-medium text-body">No questions yet</p>
                    <p className="text-muted">Click a line to ask about it, or start here. Only you see your questions.</p>
                    {WHOLE_QUESTIONS.map((question) => (
                        <button key={question} type="button" className="rounded-full border border-hair px-2.5 py-1 text-muted hover:bg-panel-2 hover:text-body" onClick={() => review.ask({ place: 'all' }, question)}>
                            {question}
                        </button>
                    ))}
                </div>
            )}
            {review.unsent.map((entry) => <UnsentCard key={entry.key} review={review} entry={entry} />)}
            {[...review.questions].reverse().map((question) => <QuestionCard key={question.id} review={review} question={question} onOpenPlace={onOpenPlace} showPlace isGone={isGone(question)} />)}
        </div>
    );
}

/** The answers at one place of the review. */
export function PlaceQuestions({ review, place, onOpenPlace }: { review: ReviewQuestions; place: string; onOpenPlace: (place: string) => void }) {
    const questions = review.questions.filter((question) => question.place === place);
    const unsent = review.unsent.filter((entry) => entry.place === place);

    if (questions.length === 0 && unsent.length === 0) {
        return null;
    }

    return (
        <div className="flex flex-col gap-2 py-1 font-sans whitespace-normal">
            {questions.map((question) => <QuestionCard key={question.id} review={review} question={question} onOpenPlace={onOpenPlace} />)}
            {unsent.map((entry) => <UnsentCard key={entry.key} review={review} entry={entry} />)}
        </div>
    );
}
