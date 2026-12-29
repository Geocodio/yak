import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { isOpen, withGrowth, withProgress, withRead } from '@/ask/progress';
import { holdChannel } from '@/components/async/useLiveProps';
import { csrfToken } from '@/lib/csrfToken';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { show as commentState, store as storeComment } from '@/routes/reviews/comments';
import { index, store } from '@/routes/reviews/questions';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { AskProgress } from '@/types/ask';
import { isWorthReading } from './places';
import type { ReviewQuestion, ReviewSpot } from './types';

const POLL_MS = 5_000;
const SEND_TIMEOUT_MS = 20_000;
const COMMENT_POLL_MS = 1_000;
const RETRY_OFFLINE_MS = 15_000;

/** A question the server does not have yet. */
export type UnsentQuestion = ReviewSpot & { key: string; question: string; status: 'sending' | 'offline' | 'failed'; error: string | null; insteadOf?: number };

export type ReviewQuestions = {
    load: 'loading' | 'ready' | 'failed';
    questions: ReviewQuestion[];
    unsent: UnsentQuestion[];
    isOnline: boolean;
    /** Where this person's drafts of this pull request are kept in the browser. */
    draftKey: string;
    ask: (spot: ReviewSpot, question: string) => void;
    askAgain: (question: ReviewQuestion) => void;
    sendAgain: (unsent: UnsentQuestion) => void;
    readAgain: () => void;
    /** Adds a comment to the pending review on GitHub. Resolves when it is there and throws the reason when it is not. */
    addToReview: (spot: ReviewSpot, body: string) => Promise<void>;
};

// The server takes a UUID only; `randomUUID` is missing on a page without https.
const newKey = (): string => crypto.randomUUID?.() ?? '10000000-1000-4000-8000-100000000000'.replace(/[018]/g, (digit) => (Number(digit) ^ (crypto.getRandomValues(new Uint8Array(1))[0] & (15 >> (Number(digit) / 4)))).toString(16));

export const watchOnline = (listener: () => void): (() => void) => {
    window.addEventListener('online', listener);
    window.addEventListener('offline', listener);

    return () => {
        window.removeEventListener('online', listener);
        window.removeEventListener('offline', listener);
    };
};

export async function post<T>(url: string, body: Record<string, unknown>, ofPerson: Record<string, string>, method: 'POST' | 'DELETE' = 'POST'): Promise<T> {
    const response = await fetch(url, {
        method,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', ...ofPerson, 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        body: JSON.stringify(body),
        signal: AbortSignal.timeout(SEND_TIMEOUT_MS),
    });

    if (response.ok) {
        return (await response.json()) as T;
    }

    if (response.status === 401 || response.status === 419) {
        throw new Refused('You are logged out. Reload the page and log in again.');
    }

    if (response.status === 429) {
        throw new Refused('That was a lot at once. Try again in a minute.');
    }

    const answer = (await response.json().catch(() => null)) as { errors?: Record<string, string[]>; message?: string } | null;

    throw new Refused(Object.values(answer?.errors ?? {})[0]?.[0] ?? (response.status === 409 ? answer?.message || 'Somebody else is logged in here now. Reload the page.' : 'Yak could not take this. Try again.'));
}

export class Refused extends Error {}

type CommentRun = { id: number; status: 'pending' | 'done' | 'failed'; message: string | null };

/** The questions of one person about one pull request: read, ask, the growing answer and the comments made of them. */
export function useReviewQuestions({ repoSlug, number, userId }: { repoSlug: string; number: number; userId: number }): ReviewQuestions {
    const [load, setLoad] = useState<ReviewQuestions['load']>('loading');
    const [questions, setQuestions] = useState<ReviewQuestion[]>([]);
    const [unsent, setUnsent] = useState<UnsentQuestion[]>([]);
    const isOnline = useSyncExternalStore(watchOnline, () => navigator.onLine);
    const current = useRef(questions);
    const waiting = useRef(unsent);
    const lastEventAt = useRef(0);
    current.current = questions;
    waiting.current = unsent;
    const draftKey = `yak:review-draft:${userId}:${repoSlug}#${number}`;
    // Says whose page this is. The server refuses it when somebody else is logged in by now.
    const ofPerson = useMemo(() => ({ 'X-Ask-Person': String(userId) }), [userId]);

    const read = useCallback(async (): Promise<void> => {
        try {
            const answer = await fetchJsonWithRetry<{ questions: ReviewQuestion[] }>(index.url({ repoSlug, number }), { headers: ofPerson });
            setQuestions((shown) => withRead(shown, answer.questions));
            setLoad('ready');
        } catch {
            // What the page shows already stays; the next event or poll reads again.
            setLoad((was) => (was === 'ready' ? was : 'failed'));
        }
    }, [repoSlug, number, ofPerson]);

    const send = useCallback(
        async (entry: UnsentQuestion): Promise<void> => {
            const change = (next: Partial<UnsentQuestion>) => setUnsent((all) => all.map((other) => (other.key === entry.key ? { ...other, ...next } : other)));

            try {
                const answer = await post<{ question: ReviewQuestion }>(store.url({ repoSlug, number }), { send_key: entry.key, place: entry.place, quote: entry.quote?.slice(0, 2000) ?? null, question: entry.question, instead_of: entry.insteadOf ?? null }, ofPerson);
                setQuestions((shown) => [...shown.filter((other) => other.id !== answer.question.id && other.id !== entry.insteadOf), answer.question]);
                setUnsent((all) => all.filter((other) => other.key !== entry.key));
            } catch (failure) {
                change(failure instanceof Refused ? { status: 'failed', error: failure.message } : { status: 'offline', error: null });
            }
        },
        [repoSlug, number, ofPerson],
    );

    const start = useCallback(
        (entry: Omit<UnsentQuestion, 'key' | 'status' | 'error'>): void => {
            const unsentEntry: UnsentQuestion = { ...entry, key: newKey(), status: 'sending', error: null };
            setUnsent((all) => [...all, unsentEntry]);
            void send(unsentEntry);
        },
        [send],
    );

    const sendAgain = useCallback(
        (entry: UnsentQuestion): void => {
            setUnsent((all) => all.map((other) => (other.key === entry.key ? { ...other, status: 'sending', error: null } : other)));
            void send(entry);
        },
        [send],
    );

    // What did not reach the server goes out again: when the connection is back, and every few seconds, because a
    // timeout or a dropped request leaves the browser "online".
    useEffect(() => {
        const flush = () => waiting.current.filter((entry) => entry.status === 'offline').forEach(sendAgain);

        if (!isOnline) {
            return;
        }

        flush();
        const retry = setInterval(flush, RETRY_OFFLINE_MS);

        return () => clearInterval(retry);
    }, [isOnline, sendAgain]);

    useEffect(() => {
        void read();
        const channel = `user.${userId}`;
        const apply = ({ messages, needsRead }: { messages: ReviewQuestion[]; needsRead: boolean }) => {
            lastEventAt.current = Date.now();
            current.current = messages;
            setQuestions(messages);

            if (needsRead) {
                void read();
            }
        };
        const asked = new Set<number>();
        const onChanged = (progress: AskProgress) => isWorthReading(progress.id, current.current, asked) && apply(withProgress(current.current, progress));
        const onGrew = (growth: { id: number; offset: number; text: string }) => isWorthReading(growth.id, current.current, asked) && apply(withGrowth(current.current, growth));
        const onSubscribed = () => void read();
        const subscription = getEcho()?.private(channel).listen('.pusher:subscription_succeeded', onSubscribed).listen('.review-question.changed', onChanged).listen('.review-question.grew', onGrew);
        const release = subscription === undefined ? null : holdChannel(channel);
        const stopPolling = pollWhileVisible(() => {
            if (current.current.some(isOpen) && Date.now() - lastEventAt.current > POLL_MS) {
                void read();
            }
        }, { intervalMs: POLL_MS });

        return () => {
            stopPolling();
            subscription?.stopListening('.pusher:subscription_succeeded', onSubscribed).stopListening('.review-question.changed', onChanged).stopListening('.review-question.grew', onGrew);
            release?.();
        };
    }, [userId, read]);

    const addToReview = useCallback(
        async (spot: ReviewSpot, body: string): Promise<void> => {
            let { run } = await post<{ run: CommentRun }>(storeComment.url({ repoSlug, number }), { place: spot.place, quote: spot.quote?.slice(0, 2000) ?? null, body }, ofPerson);

            while (run.status === 'pending') {
                await new Promise((resolve) => setTimeout(resolve, COMMENT_POLL_MS));
                ({ run } = await fetchJsonWithRetry<{ run: CommentRun }>(commentState.url({ repoSlug, number, run: run.id }), { headers: ofPerson }));
            }

            if (run.status === 'failed') {
                throw new Error(run.message ?? 'Yak could not add the comment. Try again.');
            }
        },
        [repoSlug, number, ofPerson],
    );

    return {
        load,
        questions,
        unsent,
        isOnline,
        draftKey,
        ask: (spot, question) => start({ ...spot, question }),
        askAgain: (question) => {
            // A second click adds nothing while the first one is on its way.
            if (!waiting.current.some((entry) => entry.insteadOf === question.id)) {
                start({ place: question.place, quote: question.quote, question: question.question, insteadOf: question.id });
            }
        },
        sendAgain,
        readAgain: () => {
            setLoad('loading');
            void read();
        },
        addToReview,
    };
}
