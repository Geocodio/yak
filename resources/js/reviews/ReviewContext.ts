import { createContext, useContext } from 'react';
import type { DiffSelection } from '@/threads/panels/changes/diffNotes';
import type { ReviewedPull } from '@/types/review-page';
import type { PullAddress, ReviewDraftHandle } from './useReviewDraft';

/** The place a person writes about now. `selection` holds the lines of the code. */
export type Spot = { place: string; startLine: number | null; quote: string | null; headSha: string; isKept: boolean; textKey: string; path?: string; selection?: DiffSelection };

/** `key` is new each time, so the same line can be opened twice. */
export type ShownText = { place: string; key: number };

export type Review = {
    address: PullAddress;
    pull: ReviewedPull;
    /** The commit on screen. It stays until the person asks for the newer one. */
    headSha: string;
    draft: ReviewDraftHandle;
    isPhone: boolean;
    areCommentsShown: boolean;
    /** Whether the page has the tab "App", so that a place in the app can be opened. */
    hasApp: boolean;
    spot: Spot | null;
    openSpot: (spot: Spot) => void;
    closeSpot: () => void;
    /** What a person typed at a place and did not add yet, so a closed file or tab loses nothing. */
    texts: { get: (key: string) => string | undefined; set: (key: string, text: string) => void };
    /** Shows a line of the code in Files. */
    showCode: (path: string, line: number | null) => void;
    /** Opens the place that a place string names: a line of the code or of a text, the video, or the app. */
    showPlace: (place: string) => void;
    /** The line of a text that `showPlace` opened last. */
    shownText: ShownText | null;
};

const ReviewContext = createContext<Review | null>(null);

export const ReviewProvider = ReviewContext.Provider;

export function useReview(): Review {
    const review = useContext(ReviewContext);

    if (review === null) {
        throw new Error('useReview is only for the parts of the review page.');
    }

    return review;
}

/** The first name of a person, or the login of an account without a name. */
export const firstName = (name: string): string => name.trim().split(/\s+/)[0] ?? name;
