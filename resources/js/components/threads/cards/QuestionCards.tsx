import { cn } from '@geocodio/console-ui';
import { useLayoutEffect, useMemo, useRef, type ReactNode } from 'react';
import { moveQuestions, placeOfQuestions, type QuestionsPlace } from './moveQuestions';
import { QUESTIONS_ID, QuestionPinContext } from './questionPin';

type Props = {
    isPinned: boolean;
    /** Null where the cards always scroll with the thread, as on a phone. */
    onPinChange: ((isPinned: boolean) => void) | null;
    /** A picture gets all the height that a pinned card may have. */
    hasPictures: boolean;
    /** A card that Yak waits on and an open question show at once. */
    hasBoth: boolean;
    children: ReactNode;
};

/**
 * The questions at the end of the thread. They scroll with it, or stay above the composer while pinned; then they take
 * about half of the thread at most. Both are the same element in the same place, so a card keeps its state and its
 * pictures when it is pinned. Pinned, a card that Yak waits on gets the room to itself and an open question peeks out below it, one
 * scroll away.
 */
export function QuestionCards({ isPinned, onPinChange, hasPictures, hasBoth, children }: Props) {
    const cards = useRef<HTMLDivElement>(null);
    const before = useRef<QuestionsPlace | null>(null);
    const pin = useMemo(
        () => onPinChange === null ? null : {
            isPinned,
            toggle: () => {
                before.current = cards.current === null ? null : placeOfQuestions(cards.current);
                onPinChange(!isPinned);
            },
        },
        [isPinned, onPinChange],
    );

    useLayoutEffect(() => {
        const from = before.current;
        before.current = null;

        return from === null || cards.current === null ? undefined : moveQuestions(cards.current, from, isPinned);
    }, [isPinned]);

    return (
        <QuestionPinContext value={pin}>
            <div
                ref={cards}
                id={QUESTIONS_ID}
                tabIndex={-1}
                data-rests-at-top={isPinned ? undefined : ''}
                className={cn(
                    'flex flex-col outline-none',
                    isPinned && !hasBoth && 'max-h-[min(max(55cqh,18rem),100cqh)]',
                    isPinned && !hasBoth && hasPictures && 'h-[max(55cqh,18rem)]',
                    isPinned && hasBoth && 'max-h-[min(max(55cqh,18rem)+3.5rem,100cqh)] overflow-y-auto *:shrink-0 *:first:max-h-[min(max(55cqh,18rem),100cqh-3.5rem)]',
                    isPinned && hasBoth && hasPictures && '*:first:h-[max(55cqh,18rem)]',
                )}
                data-testid="thread-questions"
                data-pinned={isPinned}
            >
                {children}
            </div>
        </QuestionPinContext>
    );
}
