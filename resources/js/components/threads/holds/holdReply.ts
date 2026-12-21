import type { StepHoldAnswer } from '@/types/threads';

export type HoldReplyAnswer = Exclude<StepHoldAnswer, 'replied' | 'skipped' | 'ended'>;

const SIMILAR_LEAD = 'For the rest of this thread you may';

/** The scope as the sentence uses it: trimmed, without its full stop, the first letter lower-cased. */
function phrase(scope: string): string {
    const trimmed = scope.trim().replace(/\.$/, '');

    return trimmed.charAt(0).toLowerCase() + trimmed.slice(1);
}

/** The message an answer sends as the person's own, the same text the server sends. */
export function holdReply(answer: HoldReplyAnswer, scope: string | null): string {
    if (answer === 'allow_once') {
        return 'Go on';
    }

    return answer === 'allow_similar' ? `${SIMILAR_LEAD} ${phrase(scope ?? '')}.` : "Don't do that.";
}

/** The lead of the scope editor's sentence. */
export const similarLead = SIMILAR_LEAD;

/** A scope as a label: its first letter capitalised. */
export function scopeLabel(scope: string): string {
    return scope.charAt(0).toUpperCase() + scope.slice(1);
}

/** What the folded row of an answered step says after its title. */
export function answeredWord(answer: StepHoldAnswer): string {
    return { allow_once: 'Allowed once', allow_similar: 'Allowed in this thread', dont_allow: 'Not allowed', replied: 'Replied', skipped: 'Skipped', ended: 'Ended' }[answer];
}
