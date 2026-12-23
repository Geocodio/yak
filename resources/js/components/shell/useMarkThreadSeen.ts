import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ThreadListData } from '@/types/shell';
import { csrfToken } from '@/lib/csrfToken';
import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { seen } from '@/routes/threads';
import { OPENING_PAGE } from '@/threads/openThread';

let pendingPosts = 0;

/** True while the thread page asks for the recap of a return to the tab: no seen post may reach the server first. */
let isSeenHeld = false;

/**
 * Holds every seen post until `answered` settles. The thread page calls it when the person comes back to a hidden tab,
 * so the recap it reloads is built from where they left, not from a position a seen post just moved.
 */
export function holdSeenUntil(answered: Promise<unknown>): void {
    isSeenHeld = true;
    void answered.finally(() => {
        isSeenHeld = false;
    });
}

/** Seen is posted only for a page the person can see; a hidden tab is a person who left. */
function isLooking(): boolean {
    return document.visibilityState === 'visible' && !isSeenHeld;
}

function postSeen(threadId: string, { keepalive = false }: { keepalive?: boolean } = {}): Promise<void> {
    pendingPosts += 1;
    // A plain request: the endpoint answers 204, which an Inertia visit reports as an invalid response.
    // `keepalive` lets the request outlive a page that is closing.
    return fetch(seen.url(threadId), { method: 'POST', credentials: 'same-origin', keepalive, headers: { 'X-XSRF-TOKEN': csrfToken() } })
        .then(() => undefined)
        .catch(() => undefined)
        .finally(() => {
            pendingPosts -= 1;
        });
}

/**
 * Posts `threads.seen` again when the open thread's row arrives unread, which
 * happens when a turn finishes while the person watches. It never posts while
 * another seen post is in flight. A row with an unread sub-thread stays unread
 * whatever is posted for it, so that row costs one request per thread, not one
 * per refresh. A hidden tab posts nothing: the list refreshes there too, and
 * the person is not looking.
 */
export function useKeepThreadSeen(threadId: string | null, data: ThreadListData | null): void {
    const postedForSubThreads = useRef<string | null>(null);

    useEffect(() => {
        if (threadId === null || data === null || pendingPosts > 0 || !isLooking()) {
            return;
        }
        const rows = [...data.starred, ...data.needsYou, ...(data.needsOwner ?? []), ...data.threads].flatMap((row) => [row, ...row.children]);
        const row = rows.find((candidate) => candidate.id === threadId && candidate.isUnread);
        if (!row) {
            return;
        }
        if (row.children.some((child) => child.isUnread)) {
            if (postedForSubThreads.current === threadId) {
                return;
            }
            postedForSubThreads.current = threadId;
        }
        void postSeen(threadId);
    }, [threadId, data]);
}

/**
 * Posts `threads.seen` once when a thread page opens and again when the person leaves it: another page, a hidden tab
 * or a closed page. The stored position is where the person left, so it is never posted while they scroll or read,
 * and a tab that is already hidden posts nothing more when it closes or moves on. A thread that is still on its way is
 * not seen yet: the post would move the position that its unread line is built from.
 */
export function useMarkThreadSeen(url: string): void {
    const postedId = useRef<string | null>(null);
    const isOpening = usePage().component === OPENING_PAGE;
    const threadId = isOpening ? null : threadIdOfUrl(url);

    useEffect(() => {
        if (threadId === null) {
            postedId.current = null;
            return;
        }
        if (postedId.current !== threadId) {
            postedId.current = threadId;
            if (isLooking()) {
                void postSeen(threadId);
            }
        }

        const leave = () => {
            if (isLooking()) {
                void postSeen(threadId, { keepalive: true });
            }
        };
        const leaveWhenHidden = () => {
            if (document.visibilityState === 'hidden' && !isSeenHeld) {
                void postSeen(threadId, { keepalive: true });
            }
        };
        document.addEventListener('visibilitychange', leaveWhenHidden);
        window.addEventListener('pagehide', leave);

        return () => {
            document.removeEventListener('visibilitychange', leaveWhenHidden);
            window.removeEventListener('pagehide', leave);
            leave();
        };
    }, [threadId]);
}
