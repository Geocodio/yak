import { useEffect, useRef, useState } from 'react';
import type { LinearAnswer } from '@/types/threads';

/**
 * What a Linear route answers. It asks after `delayMs`, and again every `pollMs` while Linear has not answered yet; data that
 * is only out of date stays on screen meanwhile. After `maxTries` questions it counts as no answer. A null URL asks nothing.
 */
export function useLinearAnswer<Data>(url: string | null, { delayMs = 0, pollMs = 1500, maxTries = 10 }: { delayMs?: number; pollMs?: number; maxTries?: number } = {}): { answer: LinearAnswer<Data> | null; retry: () => void } {
    const [answer, setAnswer] = useState<LinearAnswer<Data> | null>(null);
    const [attempt, setAttempt] = useState(0);
    /** The URL a person pressed Try again for, until it is asked: that one question skips the wait that follows a failed read. */
    const retriedUrl = useRef<string | null>(null);

    useEffect(() => {
        if (url === null) {
            setAnswer(null);

            return undefined;
        }

        let isCurrent = true;
        let tries = 0;
        let timer: ReturnType<typeof setTimeout>;
        const controller = new AbortController();
        const ask = () => {
            tries += 1;
            const isRetry = retriedUrl.current === url;
            retriedUrl.current = null;
            fetch(isRetry ? `${url}${url.includes('?') ? '&' : '?'}retry=1` : url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
                .then((response) => (response.ok ? (response.json() as Promise<LinearAnswer<Data>>) : Promise.reject(new Error(`HTTP ${response.status}`))))
                .then((next) => {
                    if (!isCurrent) {
                        return;
                    }

                    const isWaiting = next.state === 'loading' || next.state === 'refreshing';

                    if (isWaiting && tries >= maxTries) {
                        setAnswer({ ...next, state: 'unreachable' });
                    } else {
                        setAnswer(next);
                        if (isWaiting) {
                            timer = setTimeout(ask, pollMs);
                        }
                    }
                })
                .catch(() => isCurrent && setAnswer({ state: 'unreachable', data: null, updatedAt: null, error: null }));
        };
        setAnswer({ state: 'loading', data: null, updatedAt: null, error: null });
        timer = setTimeout(ask, delayMs);

        return () => {
            isCurrent = false;
            controller.abort();
            clearTimeout(timer);
        };
    }, [url, attempt, delayMs, pollMs, maxTries]);

    const retry = () => {
        retriedUrl.current = url;
        setAttempt((value) => value + 1);
    };

    return { answer, retry };
}
