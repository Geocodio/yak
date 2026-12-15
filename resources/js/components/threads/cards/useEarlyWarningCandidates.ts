import { useCallback, useEffect, useState } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { candidates } from '@/routes/threads/co-owner';
import type { Fetched } from '@/types/async';
import type { EarlyWarningCandidate } from '@/types/coOwner';

/** A scan that has not answered yet is asked again after this long. */
const SCAN_POLL_MS = 2500;

type Scan = { candidates: EarlyWarningCandidate[]; isComplete: boolean };

export type CandidatesState = { status: 'loading' } | { status: 'error' } | { status: 'ready'; items: EarlyWarningCandidate[]; isComplete: boolean };

/** Loads the people the requester can tag when the card opens; a dropped request is retried, and a failed load can be tried again. */
export function useEarlyWarningCandidates(threadId: string): { state: CandidatesState; reload: () => void } {
    const [state, setState] = useState<CandidatesState>({ status: 'loading' });
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        const controller = new AbortController();
        let timer: ReturnType<typeof setTimeout> | undefined;
        setState({ status: 'loading' });

        // The server scans in the background: "loading" means ask again shortly, and the last scan shows while a newer one runs.
        const load = () => {
            fetchJsonWithRetry<Fetched<Scan>>(candidates.url(threadId), { signal: controller.signal })
                .then((body) => {
                    if (body.data !== null) {
                        setState({ status: 'ready', items: body.data.candidates, isComplete: body.data.isComplete });
                    } else if (body.state === 'unreachable') {
                        setState({ status: 'error' });
                    } else {
                        timer = setTimeout(load, SCAN_POLL_MS);
                    }
                })
                .catch((error: unknown) => {
                    if (!controller.signal.aborted) {
                        void error;
                        setState({ status: 'error' });
                    }
                });
        };
        load();

        return () => {
            controller.abort();
            clearTimeout(timer);
        };
    }, [threadId, attempt]);

    const reload = useCallback(() => setAttempt((value) => value + 1), []);

    return { state, reload };
}
