import { useEffect, useRef, useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { release as releaseRoute, store as storeRoute } from '@/routes/sandbox-warmups';
import { WARM_DEBOUNCE_MS, WARM_RENEW_MS, warmAction, type WarmComposer, type WarmEvent } from './warmSandbox';

/**
 * Starts a sandbox on the server while the person types a new thread, so the thread they send finds it running. The
 * rules are in `warmAction`; this hook wires them to typing, a timer and the page's visibility. Every request is best
 * effort: a failure only means the thread starts its own sandbox.
 */
export function useWarmSandbox({ repo, description, isSent }: { repo: string | null; description: string; isSent: boolean }): void {
    const held = useRef<string | null>(null);
    /** This composer's own share of the lease: another tab of the person that closes leaves it alone. */
    const [holder] = useState(() => crypto.randomUUID());
    /** The server said the feature is off: nothing more is asked while the composer is open. */
    const isOff = useRef(false);
    const latest = useRef({ repo, hasText: false, isSent });
    latest.current = { repo, hasText: description.trim() !== '', isSent };

    const apply = (event: WarmEvent) => {
        const composer: WarmComposer = { ...latest.current, isVisible: document.visibilityState === 'visible' };
        const action = warmAction(event, composer, held.current);

        if (action === 'release') {
            held.current = null;
            // keepalive lets the release outlive a page that is closing.
            void fetch(releaseRoute.url(), {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ holder }),
            }).catch(() => undefined);
        } else if (action === 'forget') {
            held.current = null;
        } else if (action === 'ask' && !isOff.current && composer.repo !== null) {
            held.current = composer.repo;
            void fetch(storeRoute.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
                body: JSON.stringify({ repo: composer.repo, holder }),
            })
                .then((response) => (response.ok ? (response.json() as Promise<{ state: string }>) : null))
                .then((answer) => {
                    if (answer?.state === 'off') {
                        isOff.current = true;
                        held.current = null;
                    }
                })
                .catch(() => undefined);
        }
    };
    const applyRef = useRef(apply);
    applyRef.current = apply;

    useEffect(() => {
        const composer: WarmComposer = { ...latest.current, isVisible: document.visibilityState === 'visible' };

        // A first ask waits for a pause in typing; a release or a sent thread acts at once.
        if (warmAction('change', composer, held.current) !== 'ask') {
            applyRef.current('change');

            return;
        }

        const timer = window.setTimeout(() => applyRef.current('change'), WARM_DEBOUNCE_MS);

        return () => window.clearTimeout(timer);
    }, [repo, description, isSent]);

    useEffect(() => {
        const tick = () => applyRef.current('tick');
        const comeBack = () => {
            if (document.visibilityState === 'visible') {
                applyRef.current('return');
            }
        };
        const leave = () => applyRef.current('leave');
        const interval = window.setInterval(tick, WARM_RENEW_MS);
        document.addEventListener('visibilitychange', comeBack);
        window.addEventListener('focus', comeBack);
        window.addEventListener('pageshow', comeBack);
        window.addEventListener('pagehide', leave);

        return () => {
            window.clearInterval(interval);
            document.removeEventListener('visibilitychange', comeBack);
            window.removeEventListener('focus', comeBack);
            window.removeEventListener('pageshow', comeBack);
            window.removeEventListener('pagehide', leave);
            leave();
        };
    }, []);
}
