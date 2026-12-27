import { useCallback, useEffect, useRef, useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { heartbeat, restore, status as statusRoute, warm } from '@/routes/threads/preview';
import type { ThreadPreviewState } from '@/types/threads';
import { isTransitional } from './previewState';

const POLL_MILLISECONDS = 2_000;
const HEARTBEAT_MILLISECONDS = 60_000;
const WARM_MILLISECONDS = 10_000;

export type PreviewStatus = {
    state: ThreadPreviewState;
    url: string | null;
    log: string[];
    error: string | null;
};

type Initial = { state: ThreadPreviewState; url: string | null };

/**
 * The live state of one preview target. Polls the status endpoint at once and then every 2 s while the preview is waking (or a
 * restore was requested, or the sandbox could not be created) and sends a heartbeat every minute while the panel is open on a ready preview. While nobody looks at
 * the app (`isShown` is false), it neither wakes the sandbox nor keeps it awake.
 */
export function usePreviewStatus(threadId: string, initial: Initial, isShown: boolean): { status: PreviewStatus; restoring: boolean; requestRestore: () => void; requestRetry: () => void } {
    const [status, setStatus] = useState<PreviewStatus>({ ...initial, log: [], error: null });
    const [restoring, setRestoring] = useState(false);
    /** The server took the restore, so an answer from then on that says nothing is restoring means that it ended. */
    const isRestoreAccepted = useRef(false);

    useEffect(() => {
        setStatus({ ...initial, log: [], error: null });
        setRestoring(false);
        // Reset only when the target changes; `initial` is the page's snapshot for that target.
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- initial is new every render
    }, [threadId]);

    // While nobody looks at the app nothing polls, so a new state of the page is the newest one there is.
    useEffect(() => {
        if (!isShown) {
            setStatus({ ...initial, log: [], error: null });
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- hiding the app keeps the state it had last
    }, [initial]);

    // A sandbox that could not be created can get a new try from the conversation or the Files tab.
    const shouldPoll = isShown && (restoring || isTransitional(status.state) || status.state === 'create_failed');

    useEffect(() => {
        if (!shouldPoll) {
            return;
        }

        const controller = new AbortController();
        const poll = () => {
            const wasAccepted = isRestoreAccepted.current;
            fetch(statusRoute.url(threadId), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => (response.ok ? (response.json() as Promise<PreviewStatus & { isRestoring?: boolean }>) : null))
                .then((body) => {
                    if (body !== null) {
                        setStatus(body);
                        const hasSandbox = body.state !== 'destroyed' && body.state !== 'create_failed';

                        if (restoring && (hasSandbox || (wasAccepted && body.isRestoring === false))) {
                            setRestoring(false);
                        }
                    }
                })
                .catch(() => undefined);
        };
        poll();
        const interval = setInterval(poll, POLL_MILLISECONDS);

        return () => {
            controller.abort();
            clearInterval(interval);
        };
    }, [threadId, shouldPoll, restoring]);

    // A sandbox that is still to be created has nothing to wake: the thread's own turn creates it.
    const isWaking = isShown && isTransitional(status.state) && status.state !== 'not_created' && status.state !== 'not_started';

    useEffect(() => {
        if (!isWaking) {
            return;
        }

        const requestWarm = () => {
            void fetch(warm.url(threadId), { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' } }).catch(
                () => undefined,
            );
        };
        requestWarm();
        const interval = setInterval(requestWarm, WARM_MILLISECONDS);

        return () => clearInterval(interval);
    }, [threadId, isWaking]);

    const isReady = isShown && status.state === 'ready';

    useEffect(() => {
        if (!isReady) {
            return;
        }

        const beat = () => {
            if (document.visibilityState === 'visible') {
                void fetch(heartbeat.url(threadId), { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': csrfToken() } }).catch(() => undefined);
            }
        };
        beat();
        const interval = setInterval(beat, HEARTBEAT_MILLISECONDS);

        return () => clearInterval(interval);
    }, [threadId, isReady]);

    const requestRestore = useCallback(() => {
        isRestoreAccepted.current = false;
        setRestoring(true);
        void fetch(restore.url(threadId), { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' } })
            .then((response) => {
                isRestoreAccepted.current = response.ok;

                if (!response.ok) {
                    setRestoring(false);
                }
            })
            .catch(() => setRestoring(false));
    }, [threadId]);

    /** Asks the server to start the dev server again; the status flips to starting so the poll picks the answer up. */
    const requestRetry = useCallback(() => {
        setStatus((current) => ({ ...current, state: 'starting_dev_server', error: null }));
        void fetch(warm.url(threadId, { query: { retry: 1 } }), { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' } }).catch(() => undefined);
    }, [threadId]);

    return { status, restoring, requestRestore, requestRetry };
}
