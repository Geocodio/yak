import { usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ThreadListData } from '@/types/shell';
import { csrfToken } from '@/lib/csrfToken';
import { rowsUnder } from '@/components/shell/threadRowState';
import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { seen } from '@/routes/threads';
import { OPENING_PAGE } from '@/threads/openThread';

let pendingPosts = 0;

/** True while the thread page asks for the recap of a return to the tab: no seen post may reach the server first. */
let isSeenHeld = false;
let seenHold: Promise<void> = Promise.resolve();

/**
 * Holds every seen post until `answered` settles. The thread page calls it when the person comes back to a hidden tab,
 * so the recap it reloads is built from where they left, not from a position a seen post just moved.
 */
export function holdSeenUntil(answered: Promise<unknown>): void {
    isSeenHeld = true;
    seenHold = answered.then(() => undefined, () => undefined).then(() => {
        isSeenHeld = false;
    });
}

/** Seen is posted only for a page the person can see; a hidden tab is a person who left. */
function isLooking(): boolean {
    return document.visibilityState === 'visible' && !isSeenHeld;
}

/** `opened` tells an arrival from a person who watches or leaves: only an arrival ends the rest of an idea. */
function postSeen(threadId: string, { keepalive = false, opened = false }: { keepalive?: boolean; opened?: boolean } = {}): Promise<void> {
    pendingPosts += 1;
    // A plain request: the endpoint answers 204, which an Inertia visit reports as an invalid response.
    // `keepalive` lets the request outlive a page that is closing.
    return fetch(seen.url(threadId, opened ? { query: { opened: 1 } } : undefined), { method: 'POST', credentials: 'same-origin', keepalive, headers: { 'X-XSRF-TOKEN': csrfToken() } })
        .then(() => undefined)
        .catch(() => undefined)
        .finally(() => {
            pendingPosts -= 1;
        });
}

/**
 * Posts `threads.seen` again when the open thread's row arrives unread, which
 * happens when a turn finishes while the person watches. It never posts while
 * another seen post is in flight. A row with an unread sub-thread or build stays unread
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
        const rows = [...data.starred, ...data.needsYou, ...(data.needsOwner ?? []), ...(data.errorFixes ?? []), ...data.threads, ...(data.snoozed ?? [])].flatMap((row) => [row, ...rowsUnder(row)]);
        const row = rows.find((candidate) => candidate.id === threadId && candidate.isUnread);
        if (!row) {
            return;
        }
        if (rowsUnder(row).some((child) => child.isUnread)) {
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
 * and a tab that is already hidden posts nothing more when it closes or moves on. A page opened in a background tab is opened
 * when the person first looks at it. A thread that is still on its way is not seen yet: the post would move the position
 * that its unread line is built from.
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
        let isArrivalPending = postedId.current !== threadId;
        const arrive = () => {
            if (isArrivalPending && isLooking()) {
                isArrivalPending = false;
                postedId.current = threadId;
                void postSeen(threadId, { opened: true });
            }
        };
        arrive();

        const leave = () => {
            if (isLooking()) {
                void postSeen(threadId, { keepalive: true });
            }
        };
        const onVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                // The thread page may hold the posts from this same event on, until it has its recap.
                window.setTimeout(() => void seenHold.then(arrive), 0);
            } else if (!isSeenHeld) {
                void postSeen(threadId, { keepalive: true });
            }
        };
        document.addEventListener('visibilitychange', onVisibilityChange);
        window.addEventListener('pagehide', leave);

        return () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            window.removeEventListener('pagehide', leave);
            leave();
        };
    }, [threadId]);
}
