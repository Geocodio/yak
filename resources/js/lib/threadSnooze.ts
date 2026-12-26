import { toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { snoozeDay } from '@/lib/snoozeDays';
import { refreshThreadList } from '@/lib/threadStar';
import { destroy, store } from '@/routes/threads/snooze';

type Options = { onSuccess?: () => void; onFinish?: () => void };

/**
 * Snoozes a thread until a day, or moves that day. `previous` is the day it had, for Undo. A server or a connection that
 * fails says so in a toast of its own.
 */
export function snoozeThread(threadId: string, until: Date, previous: string | null = null, { onSuccess, onFinish }: Options = {}): void {
    router.post(store.url(threadId), { until: until.toISOString() }, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            refreshThreadList();
            toast.success(`Snoozed until ${snoozeDay(until)}`, { action: { label: 'Undo', onClick: () => (previous === null ? wakeThread(threadId) : snoozeThread(threadId, new Date(previous))) } });
            onSuccess?.();
        },
        onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not snooze this thread.'),
        onFinish,
    });
}

/** Ends a snooze now. With `snoozedUntil`, the toast offers to put it back. */
export function wakeThread(threadId: string, snoozedUntil: string | null = null): void {
    router.delete(destroy.url(threadId), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            refreshThreadList();
            toast.success('Back in your list', snoozedUntil === null ? undefined : { action: { label: 'Undo', onClick: () => snoozeThread(threadId, new Date(snoozedUntil)) } });
        },
    });
}
