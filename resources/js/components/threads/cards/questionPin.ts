import { createContext } from 'react';

/** The element around every question card of the thread. */
export const QUESTIONS_ID = 'thread-questions';

/** Whether the question cards hold their place above the composer, and how to change that. Null where they always scroll with the thread. */
export const QuestionPinContext = createContext<{ isPinned: boolean; toggle: () => void } | null>(null);
