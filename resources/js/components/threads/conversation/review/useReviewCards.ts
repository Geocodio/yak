import { useState } from 'react';
import { viewsOf, type ReviewView } from '@/threads/panels/review/reviewTab';
import type { ThreadReviews } from '@/types/reviews';
import { cardOf } from './reviewCard';

export type ReviewCardState = { view: ReviewView; isNew: boolean };
type Known = { reviews: ThreadReviews | undefined; newest: Map<string, string | null>; cards: Map<string, ReviewCardState> };

function advance(before: Known, reviews: ThreadReviews | undefined): Known {
    const next: Known = { reviews, newest: new Map(before.newest), cards: new Map() };

    for (const view of viewsOf(reviews)) {
        const { url } = view.review.pullRequest;
        const { eventKey, isNew, newest } = cardOf(before.newest.get(url), reviews?.events ?? [], view.review);
        next.newest.set(url, newest);

        if (eventKey !== null) {
            next.cards.set(eventKey, { view, isNew });
        }
    }

    return next;
}

/** The reviews that stand in the conversation as a card, by event key, and whether each came in while the page was open. */
export function useReviewCards(reviews: ThreadReviews | undefined): Map<string, ReviewCardState> {
    const [known, setKnown] = useState<Known>(() => advance({ reviews: undefined, newest: new Map(), cards: new Map() }, reviews));

    if (known.reviews !== reviews) {
        setKnown(advance(known, reviews));
    }

    return known.cards;
}
