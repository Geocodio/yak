import { useEffect, useMemo, useState } from 'react';
import { Fold } from '@/components/Fold';
import { DraftCard } from '@/reviews/CommentCards';
import { parsePlace } from '@/reviews/place';
import { useQuestions } from '@/reviews/questions/context';
import { PlaceQuestions } from '@/reviews/questions/QuestionsList';
import { useReview } from '@/reviews/ReviewContext';

const isInApp = (place: string): boolean => parsePlace(place).kind === 'app';

/**
 * What the person asked and wrote about the app, below it. It opens by itself for the place they picked last or came from,
 * and stays a single line otherwise, because it takes room from the app.
 */
export function AppNotes({ lastPick }: { lastPick: { place: string } | null }) {
    const { draft, shownText } = useReview();
    const { questions, unsent, shownPlaces } = useQuestions();
    const [current, setCurrent] = useState<string | null>(null);
    const [chosen, setChosen] = useState<boolean | null>(null);
    const drafts = draft.comments.filter((comment) => isInApp(comment.place));
    const places = useMemo(() => shownPlaces.filter(isInApp), [shownPlaces]);
    const asked = [...questions, ...unsent].filter((entry) => isInApp(entry.place));
    const count = drafts.length + asked.length;

    useEffect(() => {
        setCurrent(lastPick?.place ?? null);
        setChosen(null);
    }, [lastPick]);

    useEffect(() => {
        if (shownText !== null && isInApp(shownText.place)) {
            setCurrent(shownText.place);
            setChosen(null);
        }
    }, [shownText]);

    if (count === 0) {
        return null;
    }

    const isOpen = chosen ?? (current !== null && (places.includes(current) || drafts.some(({ place }) => place === current)));
    const quoteOf = (place: string): string => asked.find((entry) => entry.place === place)?.quote ?? 'A place in the app';
    // The place in hand comes first, then the newest.
    const inOrder = [...places].reverse().sort((first, next) => Number(next === current) - Number(first === current));

    return (
        <section className="flex max-h-[45%] shrink-0 flex-col border-t border-hair bg-panel" aria-label="Your questions and comments about the app" data-testid="review-app-notes">
            <button type="button" aria-expanded={isOpen} onClick={() => setChosen(!isOpen)} className="flex min-h-9 shrink-0 cursor-pointer items-center justify-between gap-3 px-3 text-left text-[12.5px] text-muted hover:text-body max-lg:min-h-11">
                <span>Your questions and comments about the app <span className="tnum">{count}</span></span>
                <span className="text-accent-text">{isOpen ? 'Hide' : 'Show'}</span>
            </button>
            {/* The scroller is around the fold, so the fold measures the notes at their full height. */}
            <div className="min-h-0 overflow-y-auto">
                <Fold isOpen={isOpen}>
                    <div className="flex flex-col gap-3 px-3 pb-3">
                        {drafts.map((comment) => <DraftCard key={comment.id} comment={comment} label={comment.quote ?? undefined} />)}
                        {inOrder.map((place) => (
                            <section key={place} aria-label={quoteOf(place)}>
                                <h3 className="m-0 mb-1.5 truncate text-[12.5px] font-medium text-muted">{quoteOf(place)}</h3>
                                <PlaceQuestions place={place} />
                            </section>
                        ))}
                    </div>
                </Fold>
            </div>
        </section>
    );
}
