import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { update as updateDraft } from '@/routes/threads/draft';

const SAVE_AFTER_MS = 700;

function save(threadId: string, body: string, isLeaving = false): void {
    void fetch(updateDraft.url(threadId), {
        method: 'PUT',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ body }),
        // A save started as the page goes away still reaches the server.
        keepalive: isLeaving,
    }).catch(() => {});
}

/**
 * Keeps the reply being typed on the server, so a reload, a locked phone or another device finds it again.
 * The text is saved shortly after typing stops, and at once when the page is hidden. A draft saved elsewhere
 * replaces the field only while the field holds nothing unsaved; when the page comes back into view, the
 * composer is read again so a reply started on another device shows up.
 */
export function useServerDraft(threadId: string, serverDraft: string, message: string, setMessage: (message: string) => void, isEnabled: boolean): void {
    const synced = useRef({ threadId, body: serverDraft });
    const latest = useRef({ threadId, message, isEnabled });
    latest.current = { threadId, message, isEnabled };

    // Another thread, or a newer server draft: take it when nothing typed here is waiting to be saved.
    useEffect(() => {
        const isOtherThread = synced.current.threadId !== threadId;

        // The thread left behind keeps what was typed in it and not saved yet.
        if (isOtherThread && latest.current.isEnabled && message !== synced.current.body) {
            save(synced.current.threadId, message);
        }

        if (isOtherThread || message === synced.current.body) {
            synced.current = { threadId, body: serverDraft };

            if (message !== serverDraft) {
                setMessage(serverDraft);
            }
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [threadId, serverDraft]);

    useEffect(() => {
        if (!isEnabled || synced.current.threadId !== threadId || message === synced.current.body) {
            return;
        }

        const timer = window.setTimeout(() => {
            synced.current = { threadId, body: message };
            save(threadId, message);
        }, SAVE_AFTER_MS);

        return () => window.clearTimeout(timer);
    }, [threadId, message, isEnabled]);

    useEffect(() => {
        const flush = (): void => {
            const { threadId: current, message: body, isEnabled: canSave } = latest.current;

            if (canSave && synced.current.threadId === current && body !== synced.current.body) {
                synced.current = { threadId: current, body };
                save(current, body, true);
            }
        };
        const onVisibility = (): void => {
            if (document.visibilityState === 'hidden') {
                flush();
            } else {
                router.reload({ only: ['composer'], showProgress: false });
            }
        };

        document.addEventListener('visibilitychange', onVisibility);
        window.addEventListener('pagehide', flush);

        return () => {
            flush();
            document.removeEventListener('visibilitychange', onVisibility);
            window.removeEventListener('pagehide', flush);
        };
    }, []);
}
