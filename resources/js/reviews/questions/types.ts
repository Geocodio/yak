import type { AskProgress } from '@/types/ask';

/** One question about a place in a review. Mirrors app/Http/Resources/ReviewQuestionData.php. */
export type ReviewQuestion = AskProgress & { place: string; quote: string | null; question: string; answer: string | null; answerHtml: string | null; askedAt: string };

/** Where a person asks. `quote` is the words at the place, `check` the name of a check that fails. */
export type ReviewSpot = { place: string; quote?: string | null; check?: string };
