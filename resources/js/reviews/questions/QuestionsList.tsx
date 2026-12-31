import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { isAtItsLine, useQuestions } from './context';
import { QuestionCard, UnsentCard } from './QuestionCard';
import { WHOLE_QUESTIONS } from './places';

/** The tab "Questions": everything this person asked in this review. */
export function QuestionsList() {
    const { load, questions, unsent, isOnline, ask, readAgain } = useQuestions();
    const entrance = useContentEntrance(load === 'loading');

    if (load === 'loading') {
        return (
            <div className="flex flex-col gap-2" role="status" aria-label="Loading your questions">
                <Skeleton className="h-20 w-full" />
                <Skeleton className="h-20 w-full" />
            </div>
        );
    }

    if (load === 'failed') {
        return (
            <div className={cn('flex flex-col items-start gap-2 text-[12.5px]', entrance)} role="alert">
                <p className="m-0 text-body">Yak could not load your questions.</p>
                <Button variant="secondary" className="h-7" onClick={readAgain}>Try again</Button>
            </div>
        );
    }

    return (
        <div className={cn('flex flex-col gap-2', entrance)} data-testid="review-questions">
            {!isOnline && <p className="m-0 text-[12.5px] text-muted" role="status">You are offline.</p>}
            {questions.length === 0 && unsent.length === 0 && (
                <div className="flex flex-col items-start gap-2 text-[12.5px]" data-testid="review-questions-empty">
                    <p className="m-0 font-medium text-body">No questions yet</p>
                    <p className="m-0 text-muted">Click a line to ask about it, or start here. Only you see your questions.</p>
                    {WHOLE_QUESTIONS.map((question) => (
                        <button key={question} type="button" className="cursor-pointer rounded-full border border-hair px-2.5 py-1 text-muted hover:bg-panel-2 hover:text-body" onClick={() => ask({ place: 'all' }, question)}>
                            {question}
                        </button>
                    ))}
                </div>
            )}
            {unsent.map((entry) => <UnsentCard key={entry.key} entry={entry} />)}
            {[...questions].reverse().map((question) => <QuestionCard key={question.id} question={question} isListed />)}
        </div>
    );
}

/** The answers at one place of the review, under its line. */
export function PlaceQuestions({ place }: { place: string }) {
    const { questions, unsent, standing } = useQuestions();
    const here = questions.filter((question) => question.place === place && isAtItsLine(standing(question)));
    const sending = unsent.filter((entry) => entry.place === place);

    return (
        <div className="flex flex-col gap-2 font-sans whitespace-normal">
            {here.map((question) => <QuestionCard key={question.id} question={question} />)}
            {sending.map((entry) => <UnsentCard key={entry.key} entry={entry} />)}
        </div>
    );
}
