import { createContext } from 'react';

/** The element around every question card of the thread. */
export const QUESTIONS_ID = 'thread-questions';

/** The element around the automation that the thread proposed. */
export const AUTOMATION_ID = 'card-automation';

/** Whether the question cards hold their place above the composer, and how to change that. Null where they always scroll with the thread. */
export const QuestionPinContext = createContext<{ isPinned: boolean; toggle: () => void } | null>(null);

/** Brings the first line of the questions, or of another card, into view and moves the keyboard there. False when it is not on the page. */
export function goToCard(id: string = QUESTIONS_ID): boolean {
    const cards = document.getElementById(id);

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
