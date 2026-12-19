import { useEffect, useState } from 'react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { viewsOf, type ReviewView } from '@/threads/panels/review/reviewTab';
import type { ThreadReviews } from '@/types/reviews';
import { loadClip } from './clips';
import { cardEventOf, clipFor, firstMoment, nextMoment, type CardMoment, type Clip } from './reviewCard';

export type PlayedClip = { name: Clip; id: number };
export type ReviewCardState = { view: ReviewView; clip: PlayedClip | null };
type Known = { reviews: ThreadReviews | undefined; moments: Map<string, CardMoment>; cards: Map<string, ReviewCardState>; clips: number };

function advance(before: Known, reviews: ThreadReviews | undefined): Known {
    const next: Known = { reviews, moments: new Map(before.moments), cards: new Map(), clips: before.clips };

    for (const view of viewsOf(reviews)) {
        const { url } = view.review.pullRequest;
        const events = reviews?.events ?? [];
        const event = cardEventOf(events, view.review);
        const last = before.moments.get(url) ?? null;
        const moment = last === null ? firstMoment(events, view.review) : nextMoment(last, event, view.status.key);
        const name = clipFor(last, moment, event !== null);
        next.moments.set(url, moment);

        if (event !== null) {
            next.cards.set(event.key, { view, clip: name === null ? null : { name, id: ++next.clips } });
        }
    }

    return next;
}

/** The reviews that stand in the conversation as a card, by event key, with the clip that their latest change plays. */
export function useReviewCards(reviews: ThreadReviews | undefined): Map<string, ReviewCardState> {
    const [known, setKnown] = useState<Known>(() => advance({ reviews: undefined, moments: new Map(), cards: new Map(), clips: 0 }, reviews));
    const isStill = useMediaQuery('(prefers-reduced-motion: reduce)');
    const statuses = known.reviews?.pullRequests.map((review) => review.status.key) ?? [];
    const isReviewing = statuses.some((key) => key === 'reviewing' || key === 'checking');
    const isWaiting = [...known.cards.values()].some(({ view }) => view.status.key === 'reviewed');

    // The clips that can come next are in memory before they are needed.
    useEffect(() => {
        if (!isStill) {
            [...(isReviewing ? (['stamp', 'only'] as const) : []), ...(isWaiting ? (['gate'] as const) : [])].forEach((name) => void loadClip(name).catch(() => undefined));
        }
    }, [isStill, isReviewing, isWaiting]);

    if (known.reviews !== reviews) {
        setKnown(advance(known, reviews));
    }

    return known.cards;
}
