import { toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { useSyncExternalStore } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { logout } from '@/routes';
import { store as storeComment } from '@/routes/threads/comments';
import { store as storeMessage } from '@/routes/threads/messages';
import type { SharedProps } from '@/types/shared';
import { createOutbox, SESSION_ENDED, type PostOutcome, type UnsentMessage } from './outbox';
import { openOutboxStore, type OutboxStore } from './outboxStore';

/** A stalled link holds a request open without failing it; past this the send counts as unreachable and is repeated. */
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
        const options = { showProgress: false, onNetworkError: (): false => false, onHttpException: (): false => false, onFinish: () => resolve() };

        if (outcome.redirect) {
            router.visit(outcome.redirect, options);
        } else {
            router.reload(options);
        }
    });
}

let store: OutboxStore | null = null;

export const outbox = createOutbox({ post, onDelivered, save: (threadId, messages) => store?.save(threadId, messages) });

/** Keeps this person's unsent messages in the browser from now on, and sends what a page that iOS or the person closed left behind. */
export function keepOutbox(userId: number): void {
    store = openOutboxStore(userId);
    void store?.adopt(outbox.restore);

    router.on('start', (event) => {
        if (event.detail.visit.url.pathname === logout.url()) {
            void store?.clear();
            store = null;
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
    return useSyncExternalStore(outbox.subscribe, () => outbox.messages(threadId));
}
