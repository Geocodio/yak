import { csrfToken } from '@/lib/csrfToken';
import { choose, pick, prefer, store, withdraw } from '@/routes/threads/decisions';
import type { ThreadDecision } from '@/types/thread-decisions';
import type { DecisionChoiceKey, VariantKey } from '@/types/thread-decisions';

export type DecisionAnswer = { decision: ThreadDecision } | { error: string };

async function send(url: string, method: 'POST' | 'PUT', body: Record<string, unknown>): Promise<DecisionAnswer> {
    try {
        const response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() },
            body: JSON.stringify(body),
        });
        const data = (await response.json().catch(() => ({}))) as { decision?: ThreadDecision; message?: string };

        if (response.ok && data.decision !== undefined) {
            return { decision: data.decision };
        }

        return { error: (response.status < 500 ? data.message : undefined) ?? 'Could not save that. Try again.' };
    } catch {
        return { error: 'Could not reach Yak. Try again.' };
    }
}

/** Holds a waiting request on a decision card. */
export const raiseDecision = (threadId: string, requestId: number, reason: string): Promise<DecisionAnswer> => send(store.url(threadId), 'POST', { request_id: requestId, reason });

/** Answers a decision: whose request goes first, or Build both. */
export const chooseDecision = (threadId: string, decisionId: number, choice: DecisionChoiceKey): Promise<DecisionAnswer> => send(choose.url({ thread: threadId, decision: decisionId }), 'POST', { choice });

/** Takes back a decision nobody answered. */
export const withdrawDecision = (threadId: string, decisionId: number): Promise<DecisionAnswer> => send(withdraw.url({ thread: threadId, decision: decisionId }), 'POST', {});

/** Prefers a variant, or takes the preference back with null. */
export const preferVariant = (threadId: string, decisionId: number, variant: VariantKey | null): Promise<DecisionAnswer> => send(prefer.url({ thread: threadId, decision: decisionId }), 'PUT', { variant });

/** Settles the variants with a pick of one, or a mix described in words. */
export const pickVariant = (threadId: string, decisionId: number, kind: VariantKey | 'mix', text?: string): Promise<DecisionAnswer> =>
    send(pick.url({ thread: threadId, decision: decisionId }), 'POST', { pick: kind, ...(kind === 'mix' ? { text } : {}) });

/** The sentence that refused an answer, or null when it went through. */
export const refusalOf = (answer: DecisionAnswer): string | null => ('error' in answer ? answer.error : null);
