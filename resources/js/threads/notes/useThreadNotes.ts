import { useEffect, useMemo, useSyncExternalStore } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { destroy, index, send, store, update } from '@/routes/threads/notes';
import type { ThreadNote, ThreadNotesResponse } from '@/types/thread-notes';
import { createNotesStore, type NewNoteInput, type NotesFetcher } from './notesStore';

async function request<T>(url: string, method: string, body?: unknown): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }), 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => ({}))) as { message?: string };

        throw new Error(failure.message ?? 'The note could not be saved. Try again.');
    }

    return response.status === 204 ? (undefined as T) : ((await response.json()) as T);
}

const fetcher: NotesFetcher = {
    list: (threadId) => request<ThreadNotesResponse>(index.url({ thread: threadId }), 'GET'),
    add: async (threadId, input) => (await request<{ note: ThreadNote }>(store.url({ thread: threadId }), 'POST', input)).note,
    update: async (threadId, id, body) => (await request<{ note: ThreadNote }>(update.url({ thread: threadId, note: id }), 'PATCH', { body })).note,
    remove: (threadId, id) => request<void>(destroy.url({ thread: threadId, note: id }), 'DELETE'),
    send: async (threadId, sendKey) => void (await request<unknown>(send.url({ thread: threadId }), 'POST', { send_key: sendKey })),
};

export const notesStore = createNotesStore(fetcher);

/** The notes of the open thread and what a person can do with them. */
export type ThreadNotesHandle = {
    notes: ThreadNote[];
    waitingSendKeys: string[];
    isLoading: boolean;
    error: string | null;
    add: (input: NewNoteInput) => Promise<ThreadNote>;
    update: (id: number, body: string) => Promise<ThreadNote>;
    remove: (id: number) => Promise<void>;
    send: (sendKey: string) => Promise<void>;
};

/**
 * Loads the thread's notes once they are wanted (a view that shows them is open, or a note set is in the conversation)
 * and again each time `version` changes, which follows the live `notes.changed` event.
 */
export function useThreadNotes(threadId: string, isWanted: boolean, version: number): ThreadNotesHandle {
    const snapshot = useSyncExternalStore(notesStore.subscribe, notesStore.getSnapshot, notesStore.getSnapshot);

    useEffect(() => {
        if (isWanted) {
            void notesStore.load(threadId);
        }
    }, [threadId, isWanted, version]);

    const isCurrent = snapshot.threadId === threadId;

    return useMemo(
        () => ({
            notes: isCurrent ? snapshot.notes : [],
            waitingSendKeys: isCurrent ? snapshot.waitingSendKeys : [],
            isLoading: isCurrent ? snapshot.isLoading : false,
            error: isCurrent ? snapshot.error : null,
            add: (input) => notesStore.add(threadId, input),
            update: (id, body) => notesStore.update(threadId, id, body),
            remove: (id) => notesStore.remove(threadId, id),
            send: (sendKey) => notesStore.send(threadId, sendKey),
        }),
        [snapshot, isCurrent, threadId],
    );
}
