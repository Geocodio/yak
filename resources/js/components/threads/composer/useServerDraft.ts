import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { update as updateDraft } from '@/routes/threads/draft';
import type { SharedProps } from '@/types/shared';

const SAVE_AFTER_MS = 700;
const MAX_RETRY_MS = 30_000;
const TROUBLE_AFTER_MS = 5_000;
const SAVED_SHOWN_MS = 2_000;

/** Every visit on its way, and whether a draft was saved since it began: its page may still hold the text from before that save. */
const visitsInFlight = new Map<object, boolean>();

router.on('start', (event) => {
    visitsInFlight.set(event.detail.visit, false);
});
// Fires after the page of the visit is drawn.
router.on('finish', (event) => {
    visitsInFlight.delete(event.detail.visit);
});

/** What the composer says about saving: nothing while saves work, a line once they have failed for a while. */
export type DraftSaveStatus = 'idle' | 'offline' | 'retrying' | 'saved';

/** Whether the server took the text. A network error, a 4xx or a 5xx is a miss. */
async function save(threadId: string, body: string, isLeaving = false): Promise<boolean> {
    try {
        const response = await fetch(updateDraft.url(threadId), {
            method: 'PUT',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
            body: JSON.stringify({ body }),
            // A save started as the page goes away still reaches the server.
            keepalive: isLeaving,
        });

        return response.ok;
    } catch {
        return false;
    }
}

/** The browser's copy of text the server has not confirmed yet; storage that is full or blocked is skipped. */
const localCopy = {
    read(key: string): string | null {
        try {
            return window.localStorage.getItem(key);
        } catch {
            return null;
        }
    },
    write(key: string, body: string): void {
        try {
            if (body === '') {
                window.localStorage.removeItem(key);
            } else {
                window.localStorage.setItem(key, body);
            }
        } catch {
            // Without storage the server copy is the only one.
        }
    },
};

/**
 * Keeps the reply being typed on the server, so a reload, a locked phone or another device finds it again.
 *
 * The text is saved shortly after typing stops, and at once when the page is hidden. It counts as saved only once the
 * server says so: a failed save is retried with a growing wait, and again when the browser is back online or the page
 * is shown. Until then the browser keeps its own copy, which wins over the server's older draft after a reload. A
 * draft saved elsewhere replaces the field only while the field holds nothing unsaved, and never from a reload that
 * began before the last save, because that one can bring back older text. When the page comes back into
 * view, the composer is read again so a reply started on another device shows up.
 *
 * The status stays `idle` while saves work. Once saves have failed for a few seconds it is `offline` or `retrying`,
 * and the first save that lands after that is `saved` for a moment before `idle` again.
 */
export function useServerDraft(threadId: string, serverDraft: string, message: string, setMessage: (message: string) => void, isEnabled: boolean): DraftSaveStatus {
    const userId = usePage<SharedProps>().props.auth.user?.id ?? 'guest';
    const keyFor = (id: string): string => `yak:thread-draft:${userId}:${id}`;
    const synced = useRef({ threadId, body: serverDraft });
    const latest = useRef({ threadId, message, isEnabled });
    latest.current = { threadId, message, isEnabled };
    const saving = useRef({ isRunning: false, failures: 0, retryTimer: 0, troubleTimer: 0, savedTimer: 0, isInTrouble: false });
    const [status, setStatus] = useState<DraftSaveStatus>('idle');
    const troubleStatus = (): DraftSaveStatus => (navigator.onLine ? 'retrying' : 'offline');
    const clearTrouble = (wasSaved: boolean): void => {
        const run = saving.current;
        window.clearTimeout(run.troubleTimer);
        window.clearTimeout(run.savedTimer);
        run.troubleTimer = 0;

        if (run.isInTrouble && wasSaved) {
            setStatus('saved');
            run.savedTimer = window.setTimeout(() => setStatus('idle'), SAVED_SHOWN_MS);
        } else {
            setStatus('idle');
        }

        run.isInTrouble = false;
    };

    const sync = (): void => {
        const { threadId: current, message: body, isEnabled: canSave } = latest.current;
        const run = saving.current;

        if (!canSave || run.isRunning || synced.current.threadId !== current || body === synced.current.body) {
            return;
        }

        window.clearTimeout(run.retryTimer);
        run.isRunning = true;

        void save(current, body).then((isSaved) => {
            run.isRunning = false;

            if (synced.current.threadId !== current) {
                return;
            }

            if (isSaved) {
                run.failures = 0;
                clearTrouble(true);
                synced.current = { threadId: current, body };
                visitsInFlight.forEach((_, visit) => visitsInFlight.set(visit, true));

                if (localCopy.read(keyFor(current)) === body) {
                    localCopy.write(keyFor(current), '');
                }

                // Text typed while the save ran goes next.
                sync();

                return;
            }

            run.failures += 1;

            if (run.troubleTimer === 0 && !run.isInTrouble) {
                run.troubleTimer = window.setTimeout(() => {
                    run.troubleTimer = 0;
                    run.isInTrouble = true;
                    setStatus(troubleStatus());
                }, TROUBLE_AFTER_MS);
            }

            run.retryTimer = window.setTimeout(sync, Math.min(MAX_RETRY_MS, 1000 * 2 ** run.failures));
        });
    };
    const syncRef = useRef(sync);
    syncRef.current = sync;

    // Another thread, or a newer server draft: take it when nothing typed here is waiting to be saved. Text the browser
    // kept and the server never confirmed comes first.
    useEffect(() => {
        const isOtherThread = synced.current.threadId !== threadId;

        // The thread left behind keeps its unsaved text in the browser's copy, and the server gets one more try.
        if (isOtherThread && latest.current.isEnabled && message !== synced.current.body) {
            void save(synced.current.threadId, message);
        }

        if (!isOtherThread && (message !== synced.current.body || [...visitsInFlight.values()].includes(true))) {
            return;
        }

        window.clearTimeout(saving.current.retryTimer);
        saving.current.failures = 0;

        if (isOtherThread) {
            clearTrouble(false);
        }

        synced.current = { threadId, body: serverDraft };
        const kept = localCopy.read(keyFor(threadId));
        const next = kept !== null && kept !== serverDraft ? kept : serverDraft;

        if (message !== next) {
            setMessage(next);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [threadId, serverDraft]);

    useEffect(() => {
        if (!isEnabled || synced.current.threadId !== threadId) {
            return;
        }

        localCopy.write(keyFor(threadId), message === synced.current.body ? '' : message);

        if (message === synced.current.body) {
            // Nothing is left to save, so a warning about earlier text no longer applies.
            if (saving.current.isInTrouble || saving.current.troubleTimer !== 0) {
                window.clearTimeout(saving.current.retryTimer);
                clearTrouble(false);
            }

            return;
        }

        const timer = window.setTimeout(() => syncRef.current(), SAVE_AFTER_MS);

        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [threadId, message, isEnabled]);

    useEffect(() => {
        const flush = (): void => {
            const { threadId: current, message: body, isEnabled: canSave } = latest.current;

            // The browser's copy holds the text if this last save does not arrive.
            if (canSave && synced.current.threadId === current && body !== synced.current.body) {
                void save(current, body, true);
            }
        };
        const onVisibility = (): void => {
            if (document.visibilityState === 'hidden') {
                flush();

                return;
            }

            syncRef.current();
            router.reload({ only: ['composer'], showProgress: false });
        };
        const onOnline = (): void => syncRef.current();
        const onConnectionChange = (): void => {
            if (saving.current.isInTrouble) {
                setStatus(navigator.onLine ? 'retrying' : 'offline');
            }
        };
        const run = saving.current;

        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('pagehide', flush);
        window.addEventListener('online', onOnline);
        window.addEventListener('online', onConnectionChange);
        window.addEventListener('offline', onConnectionChange);

        return () => {
            flush();
            window.clearTimeout(run.retryTimer);
            window.clearTimeout(run.troubleTimer);
            window.clearTimeout(run.savedTimer);
            window.removeEventListener('online', onConnectionChange);
            window.removeEventListener('offline', onConnectionChange);
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('pagehide', flush);
            window.removeEventListener('online', onOnline);
        };
    }, []);

    return status;
}
