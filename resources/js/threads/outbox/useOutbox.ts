import { toast } from '@geocodio/console-ui';
import { progress, router } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';
import { forgetAsk } from '@/ask/askStore';
import { csrfToken } from '@/lib/csrfToken';
import { home, logout } from '@/routes';
import { store as storeComment } from '@/routes/threads/comments';
import { store as storeMessage } from '@/routes/threads/messages';
import type { SharedProps } from '@/types/shared';
import { createOutbox, needsPerson, SESSION_ENDED, type PostOutcome, type UnsentMessage } from './outbox';
import { openOutboxStore, type OutboxStore } from './outboxStore';

/** A stalled link holds a request open without failing it; past this the send counts as unreachable and is repeated, and a log out has failed. */
const SEND_TIMEOUT_MS = 30000;

async function post(threadId: string, message: UnsentMessage, signal: AbortSignal): Promise<PostOutcome> {
    const headers: Record<string, string> = { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' };
    let payload: BodyInit;
    let url = storeMessage.url(threadId);

    // A comment has its own route and carries no model, effort or files.
    if (message.kind === 'comment') {
        url = storeComment.url(threadId);
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify({ body: message.text, send_key: message.key });
    } else if (message.files.length > 0) {
        // Files go as multipart, which the browser frames itself; plain text stays JSON.
        const form = new FormData();
        form.append('message', message.text);
        form.append('send_key', message.key);
        if (message.model !== null) {
            form.append('model', message.model);
        }
        if (message.effort !== null) {
            form.append('effort', message.effort);
        }
        if (message.delivery !== undefined) {
            form.append('delivery', message.delivery);
        }
        message.holdIds?.forEach((id) => form.append('hold_ids[]', id));
        message.files.forEach((file, index) => {
            form.append('attachments[]', file);
            form.append(`attachment_refs[${index}]`, message.refs[index] ?? '');
        });
        payload = form;
    } else {
        headers['Content-Type'] = 'application/json';
        payload = JSON.stringify({ message: message.text, model: message.model, effort: message.effort, delivery: message.delivery, hold_ids: message.holdIds, send_key: message.key });
    }

    const response = await fetch(url, {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        body: payload,
        signal: AbortSignal.any([signal, AbortSignal.timeout(SEND_TIMEOUT_MS)]),
    });

    if (response.ok) {
        const body = (await response.json().catch(() => ({}))) as { redirect?: string; status?: string; notice?: string };

        if (body.status === 'queued' && body.notice) {
            toast.info(body.notice);
        }

        return { kind: 'sent', redirect: body.redirect };
    }

    if (response.status >= 500) {
        return { kind: 'unreachable' };
    }

    if (response.status === 401 || response.status === 419) {
        return { kind: 'refused', reason: SESSION_ENDED };
    }

    const body = (await response.json().catch(() => ({}))) as { message?: string };

    return { kind: 'refused', reason: body.message ?? 'You cannot send messages to this thread.' };
}

/** Brings the delivered message into the page props, when the person still looks at that thread. */
function onDelivered(threadId: string, outcome: { redirect?: string }): Promise<void> {
    if (!window.location.pathname.startsWith(`/threads/${threadId}`)) {
        return Promise.resolve();
    }

    return new Promise((resolve) => {
        if (outcome.redirect) {
            // The work goes on in another thread. That page says so itself when it does not load.
            router.visit(outcome.redirect, { showProgress: false, onFinish: () => resolve() });
        } else {
            router.reload({ showProgress: false, onNetworkError: (): false => false, onHttpException: (): false => false, onFinish: () => resolve() });
        }
    });
}

type PagesMessage = { type: 'left' | 'loggedOut' };

/** The page does not wait longer than this for the browser to remove the kept messages before it leaves. */
const FORGET_WITHIN_MS = 1000;

let store: OutboxStore | null = null;
/** The threads whose conversation this page draws, where a person can see and retry an unsent message. */
const shownThreads = new Set<string>();
/** Reaches Yak's other pages in this browser: its tabs, and the frame of a docked sub-thread. */
const pages = typeof BroadcastChannel === 'undefined' ? null : new BroadcastChannel('yak-outbox');

export const outbox = createOutbox({
    post,
    onDelivered,
    save(threadId, messages) {
        // This page sent it for a page that is gone, and has no place to show why it was refused. A message that only met an
        // ended session stays: other open pages have the same session.
        if (store !== null && messages[0]?.status === 'refused' && needsPerson(messages[0]) && !shownThreads.has(threadId)) {
            void store.leave(threadId, messages).then((isLeft) => isLeft && handOver(threadId));
        } else {
            store?.save(threadId, messages);
        }
    },
});

/** Lets go of messages that the browser now keeps for the page that shows their thread. Without that copy this page holds the only one. */
function handOver(threadId: string): void {
    if (shownThreads.has(threadId)) {
        // The person came to the thread meanwhile, so the messages are this page's again.
        store?.save(threadId, outbox.messages(threadId));
        adoptForPerson();
    } else {
        outbox.release(threadId);
        pages?.postMessage({ type: 'left' } satisfies PagesMessage);
    }
}

/** Takes over the messages that need a person, for the threads that this page shows. It sends none of them. */
function adoptForPerson(): void {
    void store?.adopt(outbox.restore, ({ threadId, messages }) => shownThreads.has(threadId) && needsPerson(messages[0]));
}

/** The store goes first, so nothing that still ends in this page writes a message back. */
async function forgetAll(): Promise<void> {
    const kept = store;
    store = null;
    outbox.clear();
    forgetAsk();
    await kept?.clear();
}

/** Logs the person out, and then makes every page of this browser forget their unsent messages. A log out that fails changes nothing. */
export async function logOut(): Promise<void> {
    // A prefetch or a background reload leaves the bar hidden.
    progress.reveal(true);
    progress.start();
    const response = await fetch(logout.url(), {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal: AbortSignal.timeout(SEND_TIMEOUT_MS),
    }).catch(() => null);

    // A 401 says that the session had already ended.
    if (response === null || !(response.ok || response.status === 401)) {
        progress.finish();
        toast.error('Could not log you out. Check your connection and try again.');

        return;
    }

    pages?.postMessage({ type: 'loggedOut' } satisfies PagesMessage);
    await Promise.race([forgetAll(), new Promise((resolve) => setTimeout(resolve, FORGET_WITHIN_MS))]);
    window.location.assign(home.url());
}

/** Keeps this person's unsent messages in the browser from now on, and sends what a page that iOS or the person closed left behind. */
export function keepOutbox(userId: number): void {
    store = openOutboxStore(userId);
    // Only a page that just loaded sends what others left: its session is known to be this person's.
    void store?.adopt(outbox.restore, ({ messages }) => !needsPerson(messages[0]));
    pages?.addEventListener('message', (event: MessageEvent<PagesMessage>) => {
        if (event.data.type === 'loggedOut') {
            void forgetAll();
        } else {
            adoptForPerson();
        }
    });
    // Somebody else signed in from another tab: a fresh page holds none of the first person's messages.
    router.on('success', (event) => {
        if ((event.detail.page.props as Partial<SharedProps>).auth?.user?.id !== userId) {
            window.location.reload();
        }
    });
}

if (typeof window !== 'undefined') {
    window.addEventListener('online', () => outbox.retryWaiting());
}

export function useUnsentMessages(threadId: string): UnsentMessage[] {
    useEffect(() => {
        shownThreads.add(threadId);
        adoptForPerson();

        return () => {
            shownThreads.delete(threadId);
        };
    }, [threadId]);

    return useSyncExternalStore(outbox.subscribe, () => outbox.messages(threadId));
}
