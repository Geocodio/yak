import { createContext, useContext } from 'react';
import type { Standing } from './places';
import type { ReviewSpot } from './types';
import type { ReviewQuestions } from './useReviewQuestions';

/** The questions of this review, for the parts of the page that show or ask one. */
export type Questions = Omit<ReviewQuestions, 'ask'> & {
    /** Asks, and opens the tab "Questions" when the answer has no line to show at. */
    ask: (spot: ReviewSpot, question: string) => void;
    /** Where the words of a question are now. */
    standing: (spot: ReviewSpot) => Standing;
    /** The commit that GitHub counts the line of a place in now; null when it can take no comment there. */
    commitOfLine: (spot: ReviewSpot) => string | null;
    /** The places that show an answer under their line. */
    shownPlaces: string[];
};

const QuestionsContext = createContext<Questions | null>(null);

export const QuestionsProvider = QuestionsContext.Provider;

export function useQuestions(): Questions {
    const questions = useContext(QuestionsContext);

    if (questions === null) {
        throw new Error('useQuestions is only for the parts of the review page.');
    }

    return questions;
}

/**
 * A question shows under its line while the words there are the ones it asked about, as far as the page can tell. A
 * line of a file outside the changes shows when a person opens that file.
 */
export const isAtItsLine = (standing: Standing): boolean => standing === 'there' || standing === 'unknown' || standing === 'outside';
