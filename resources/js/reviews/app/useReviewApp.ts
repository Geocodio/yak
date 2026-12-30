import { useCallback, useEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { choose, fix, open, restart, show } from '@/routes/reviews/app';
import { destroy as forget, store as request } from '@/routes/reviews/app/cases';
import { record } from '@/routes/reviews/video';
import { post, Refused, watchOnline } from '@/reviews/questions/useReviewQuestions';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { isBusy } from './appRules';
import type { ReviewAppState, ReviewCase, Side } from './types';

const BUSY_POLL_MS = 2_000;
const QUIET_POLL_MS = 20_000;

export type ReviewApp = {
    repoSlug: string;
    number: number;
    /** The headers that say who asks. */
    ofPerson: Record<string, string>;
    load: 'loading' | 'ready' | 'failed';
    state: ReviewAppState | null;
    isOnline: boolean;
    /** The side the person looks at. Only that copy, and the one of the branch, stay awake. */
    side: Side;
    setSide: (side: Side) => void;
    /** How many shells are connected in the terminal. They end when the copy starts over. */
    openShells: number;
    setOpenShells: (side: Side, count: number) => void;
    /** What the person asked for last and has no answer yet. */
    pending: string | null;
    /** Why the last thing a person asked for did not work. */
    error: string | null;
    /** Starts or wakes the copy, by default the one the person looks at. */
    openCopy: (on?: Side) => void;
    /** Lets Yak pick the cases again after it found none. */
    pickAgain: () => void;
    /** Takes the new commits, or tries again. */
    restart: () => void;
    /** Resolves to false when Yak did not take it. */
    choose: (row: ReviewCase, side: Side) => Promise<boolean>;
    /** Resolves to true when Yak took the case. */
    request: (words: string) => Promise<boolean>;
    forget: (setId: number) => void;
    record: () => void;
    /** Starts a thread that fixes the copy, and gives its address. */
    askForFix: () => Promise<string | null>;
};

/** The person's own copy of a pull request with its cases and its video. The copy starts as soon as this is on the page, so use it where the review opens. With `isOn` false it asks the server for nothing. */
export function useReviewApp({ repoSlug, number, userId, isOn }: { repoSlug: string; number: number; userId: number; isOn: boolean }): ReviewApp {
    const [load, setLoad] = useState<ReviewApp['load']>('loading');
    const [state, setState] = useState<ReviewAppState | null>(null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [side, setSide] = useState<Side>('head');
    const [shells, setShells] = useState<Record<Side, number>>({ head: 0, base: 0 });
    const setOpenShells = useCallback((on: Side, count: number) => setShells((now) => (now[on] === count ? now : { ...now, [on]: count })), []);
    const isOnline = useSyncExternalStore(watchOnline, () => navigator.onLine);
    const place = { repoSlug, number };
    // Another person can log in beside this page in the same browser; the server then refuses what it still sends.
    const ofPerson = useMemo(() => ({ 'X-Ask-Person': String(userId) }), [userId]);
    // An answer that was asked for before a later action would show the state from before that action.
    const actions = useRef(0);

    const act = useCallback(async <T,>(name: string, call: () => Promise<T>): Promise<T | null> => {
        actions.current += 1;
        const mine = actions.current;
        setPending(name);
        setError(null);

        try {
            return await call();
        } catch (failure) {
            if (mine === actions.current) {
                setError(failure instanceof Refused ? failure.message : 'Yak did not answer. Check your connection and try again.');
            }

            return null;
        } finally {
            if (mine === actions.current) {
                actions.current += 1;
                setPending(null);
            }
        }
    }, []);

    const change = useCallback(
        async (name: string, url: string, body: Record<string, unknown> = {}, method: 'POST' | 'DELETE' = 'POST'): Promise<boolean> => {
            const next = await act(name, () => post<ReviewAppState>(url, body, ofPerson, method));

            if (next !== null) {
                setState(next);
                setLoad('ready');
            }

            return next !== null;
        },
        [act, ofPerson],
    );

    const openCopy = useCallback(async (on: Side = 'head'): Promise<void> => {
        if (!(await change('open', open.url({ repoSlug, number }), { side: on }))) {
            setLoad((was) => (was === 'ready' ? was : 'failed'));
        }
    }, [change, repoSlug, number]);

    useEffect(() => {
        setLoad('loading');
        setState(null);
        setSide('head');

        if (isOn) {
            void openCopy();
        }
    }, [openCopy, isOn]);

    const isAsleep = state?.copies.head?.state === 'asleep' || state?.copies[side]?.state === 'asleep';
    const interval = state !== null && isBusy(state) ? BUSY_POLL_MS : QUIET_POLL_MS;

    useEffect(() => {
        if (load !== 'ready') {
            return undefined;
        }

        return pollWhileVisible(() => {
            // The person came back to a copy that went to sleep.
            if (isAsleep) {
                void openCopy(side);

                return;
            }

            const asked = actions.current;
            fetchJsonWithRetry<ReviewAppState>(show.url({ repoSlug, number }, { query: { side } }), { headers: ofPerson, retryDelaysMs: [] })
                .then((next) => asked === actions.current && setState(next))
                // The page keeps what it shows; the next poll asks again.
                .catch(() => undefined);
        }, { intervalMs: interval });
    }, [load, interval, isAsleep, side, openCopy, repoSlug, number, ofPerson]);

    return {
        repoSlug,
        number,
        ofPerson,
        load,
        state,
        isOnline,
        side,
        setSide,
        openShells: shells.head + shells.base,
        setOpenShells,
        pending,
        error,
        openCopy: (on = side) => {
            setLoad((was) => (was === 'failed' ? 'loading' : was));
            void openCopy(on);
        },
        pickAgain: () => void change('open', open.url(place), { again: true }),
        restart: () => void change('restart', restart.url(place)),
        choose: (row, side) => change('choose', choose.url(place), { set: row.setId, key: row.key, side }),
        request: (words) => change('request', request.url(place), { request: words }),
        forget: (setId) => void change('forget', forget.url({ ...place, set: setId }), {}, 'DELETE'),
        record: () => void change('record', record.url(place)),
        askForFix: async () => (await act('fix', () => post<{ url: string }>(fix.url(place), {}, ofPerson)))?.url ?? null,
    };
}
