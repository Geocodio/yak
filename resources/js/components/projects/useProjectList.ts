import { useEffect, useState } from 'react';
import { REMOTE_POLL_MS } from '@/lib/readRemote';
import { list } from '@/routes/projects';
import type { ProjectList } from '@/types/projects';

/** After this many answers without Linear's part, the menu says that Linear does not answer. */
const MAX_POLLS = 20;

/**
 * Every project, read while `isOpen`, and again until Yak has read the ones in Linear too. The list of the last time
 * stands there meanwhile.
 */
export function useProjectList(isOpen: boolean): { list: ProjectList | null; hasFailed: boolean; retry: () => void } {
    const [answer, setAnswer] = useState<ProjectList | null>(null);
    const [hasFailed, setHasFailed] = useState(false);
    const [attempt, setAttempt] = useState(0);

    useEffect(() => {
        if (!isOpen) {
            return undefined;
        }

        const controller = new AbortController();
        let timer = 0;
        let polls = 0;
        const ask = async () => {
            try {
                const response = await fetch(list.url(attempt > 0 && polls === 0 ? { query: { retry: 1 } } : undefined), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });

                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }

                const next = (await response.json()) as ProjectList;
                polls += 1;
                const isWaiting = next.linear !== null && next.linear.data === null && next.linear.state !== 'unreachable';
                setHasFailed(false);
                setAnswer(isWaiting && polls >= MAX_POLLS && next.linear !== null ? { ...next, linear: { ...next.linear, state: 'unreachable' } } : next);

                if (isWaiting && polls < MAX_POLLS) {
                    timer = window.setTimeout(() => void ask(), REMOTE_POLL_MS);
                }
            } catch {
                if (!controller.signal.aborted) {
                    setHasFailed(true);
                }
            }
        };
        void ask();

        return () => {
            controller.abort();
            window.clearTimeout(timer);
        };
    }, [isOpen, attempt]);

    return { list: answer, hasFailed, retry: () => setAttempt((value) => value + 1) };
}
