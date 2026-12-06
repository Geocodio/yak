import type { PersonRef } from '../../types/people.ts';
import { namesSentence, othersOf } from './people.ts';

export type TypingMode = 'ask' | 'comment';
export type TypingPayload = { mode: TypingMode | null };

/** `since` is when the person started, so the label keeps the order in which people began writing. */
export type TypingState = Record<number, { at: number; since: number; mode: TypingMode }>;

/** Only the mode is kept: a payload never carries identity or text, whatever else it holds. */
export function readTypingPayload(payload: unknown): TypingPayload | null {
    if (typeof payload !== 'object' || payload === null || !('mode' in payload)) {
        return null;
    }

    const mode = (payload as { mode: unknown }).mode;

    return mode === null || mode === 'ask' || mode === 'comment' ? { mode } : null;
}

export function applyTyping(state: TypingState, senderId: number, payload: TypingPayload, now: number): TypingState {
    if (payload.mode === null) {
        const { [senderId]: _removed, ...rest } = state;

        return rest;
    }

    return { ...state, [senderId]: { at: now, since: state[senderId]?.since ?? now, mode: payload.mode } };
}

/** Present others with a fresh signal of the mode, in the order they started. */
export function typists(state: TypingState, members: PersonRef[], myId: number | null, now: number, mode: TypingMode = 'ask', ttl = 5000): PersonRef[] {
    return othersOf(members, myId)
        .filter((person) => {
            const signal = state[person.id as number];

            return signal !== undefined && signal.mode === mode && now - signal.at <= ttl;
        })
        .sort((a, b) => state[a.id as number].since - state[b.id as number].since);
}

export function shouldSend(lastSentAt: number | null, now: number, every = 3000): boolean {
    return lastSentAt === null || now - lastSentAt >= every;
}

export function typingLabel(people: PersonRef[], mode: TypingMode = 'ask'): string | null {
    if (people.length === 0) {
        return null;
    }

    const isOne = people.length === 1;

    return `${namesSentence(people)} ${isOne ? 'is' : 'are'} writing ${mode === 'comment' ? (isOne ? 'a comment' : 'comments') : 'to Claude'}`;
}
