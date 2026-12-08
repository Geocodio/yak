import { useCallback, useEffect, useRef, useState } from 'react';
import type { PersonRef } from '@/types/people';
import type { ThreadData } from '@/types/threads';
import { applyTyping, readTypingPayload, shouldSend, typists as typistsOf, type TypingMode, type TypingState } from './typing';
import { threadPresence, useMultiplayer } from './threadPresence';

const TICK_MS = 1000;
const STALE_MS = 5000;

/**
 * Who is writing to Claude, and the whispers that say I am. Whispers go out only while someone else is here and never
 * carry text; the sender of an incoming one comes from the socket.
 */
export function useTypingSignal(thread: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>): { typists: PersonRef[]; commentTypists: PersonRef[]; notify: (text: string, mode?: TypingMode) => void; stop: () => void } {
    const { members, myId } = useMultiplayer(thread);
    const [state, setState] = useState<TypingState>({});
    const [now, setNow] = useState(() => Date.now());
    const lastSentAt = useRef<number | null>(null);
    const hasSignalOut = useRef(false);
    const isTyping = Object.keys(state).length > 0;

    useEffect(() => {
        setState({});
        lastSentAt.current = null;
        hasSignalOut.current = false;
    }, [thread.id]);

    useEffect(
        () =>
            threadPresence.on('typing', (payload, senderId) => {
                const signal = readTypingPayload(payload);

                if (signal !== null) {
                    const at = Date.now();
                    setState((current) => applyTyping(current, senderId, signal, at));
                    setNow(at);
                }
            }),
        [],
    );

    useEffect(() => {
        if (!isTyping) {
            return undefined;
        }

        const timer = setInterval(() => {
            const at = Date.now();
            setNow(at);
            // Expired signals leave the state, so the timer stops once nobody is writing.
            setState((current) => {
                const live = Object.entries(current).filter(([, signal]) => at - signal.at <= STALE_MS);

                return live.length === Object.keys(current).length ? current : (Object.fromEntries(live) as TypingState);
            });
        }, TICK_MS);

        return () => clearInterval(timer);
    }, [isTyping]);

    const send = useCallback((mode: TypingMode | null): boolean => threadPresence.send('typing', { mode }, myId), [myId]);

    const stop = useCallback(() => {
        if (hasSignalOut.current) {
            send(null);
            hasSignalOut.current = false;
            lastSentAt.current = null;
        }
    }, [send]);

    const notify = useCallback(
        (text: string, mode: TypingMode = 'ask') => {
            if (text.trim() === '') {
                stop();

                return;
            }

            const at = Date.now();

            if (shouldSend(lastSentAt.current, at) && send(mode)) {
                lastSentAt.current = at;
                hasSignalOut.current = true;
            }
        },
        [send, stop],
    );

    return { typists: typistsOf(state, members, myId, now, 'ask', STALE_MS), commentTypists: typistsOf(state, members, myId, now, 'comment', STALE_MS), notify, stop };
}
