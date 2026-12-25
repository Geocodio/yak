import { createContext } from 'react';

/** The element around every question card of the thread. */
export const QUESTIONS_ID = 'thread-questions';

/** Whether the question cards hold their place above the composer, and how to change that. Null where they always scroll with the thread. */
export const QuestionPinContext = createContext<{ isPinned: boolean; toggle: () => void } | null>(null);

/** Brings the first line of the questions into view and moves the keyboard there. False when no question is open. */
export function goToQuestions(): boolean {
    const cards = document.getElementById(QUESTIONS_ID);

    if (cards === null) {
        return false;
    }

    // Pinned questions are in view already.
    if (cards.dataset.pinned !== 'true') {
        cards.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
    }

    (cards.querySelector<HTMLElement>('[tabindex="-1"]') ?? cards).focus({ preventScroll: true });

    return true;
}
