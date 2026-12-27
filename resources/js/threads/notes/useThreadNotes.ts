import { toast } from '@geocodio/console-ui';
import { useEffect, useMemo, useSyncExternalStore } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { destroy, index, restore, send, sendNow, store, update } from '@/routes/threads/notes';
import type { ThreadNote, ThreadNotesResponse } from '@/types/thread-notes';
import { createNotesStore, type NewNoteInput, type NotesFetcher } from './notesStore';

/** A `FormData` body goes as it is (the browser sets its boundary); anything else as JSON. */
async function request<T>(url: string, method: string, body?: unknown): Promise<T> {
    const isForm = body instanceof FormData;
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(body === undefined || isForm ? {} : { 'Content-Type': 'application/json' }), 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => ({}))) as { message?: string };

        // The text of a server fault is for the log, not for the person.
        throw new Error((response.status < 500 ? failure.message : undefined) ?? 'Yak could not do that. Try again.');
    }

    return response.status === 204 ? (undefined as T) : ((await response.json()) as T);
}

/** A note with files: the note as JSON in `payload`, so empty pinned lines stay empty strings, and the files beside it. */
function noteForm(input: NewNoteInput, files: File[]): FormData {
    const form = new FormData();
    form.append('payload', JSON.stringify(input));
    files.forEach((file) => form.append('attachments[]', file));

    return form;
}

const fetcher: NotesFetcher = {
    list: (threadId) => request<ThreadNotesResponse>(index.url({ thread: threadId }), 'GET'),
    add: async (threadId, input, files) => (await request<{ note: ThreadNote }>(store.url({ thread: threadId }), 'POST', files.length === 0 ? input : noteForm(input, files))).note,
    update: async (threadId, id, body) => (await request<{ note: ThreadNote }>(update.url({ thread: threadId, note: id }), 'PATCH', { body })).note,
    remove: (threadId, id) => request<void>(destroy.url({ thread: threadId, note: id }), 'DELETE'),
    restore: async (threadId, id) => (await request<{ note: ThreadNote }>(restore.url({ thread: threadId, noteId: id }), 'POST')).note,
    send: async (threadId, sendKey) => void (await request<unknown>(send.url({ thread: threadId }), 'POST', { send_key: sendKey })),
    sendNow: async (threadId, id, sendKey) => void (await request<unknown>(sendNow.url({ thread: threadId, note: id }), 'POST', { send_key: sendKey })),
};

export const notesStore = createNotesStore(fetcher);

/** The notes of the open thread and what a person can do with them. */
export type ThreadNotesHandle = {
    notes: ThreadNote[];
    waitingSendKeys: string[];
    isLoading: boolean;
    error: string | null;
    /** Puts a note on the list, with its files. With `isSentNow` it goes to the thread at once; when that fails it stays on the list. */
    add: (input: NewNoteInput, isSentNow?: boolean, files?: File[]) => Promise<ThreadNote>;
    update: (id: number, body: string) => Promise<ThreadNote>;
    remove: (id: number) => Promise<void>;
    /** Notes taken off the list that Undo can still bring back, newest last. */
    removed: ThreadNote[];
    /** Removes a note at once and offers Undo for a few seconds; a failure is said in a toast. */
    removeWithUndo: (id: number) => void;
    undoRemove: (id: number) => void;
    send: (sendKey: string) => Promise<void>;
    /** The set that Yak answered just now, until the tray has shown it. */
    answeredSendKey: string | null;
    forgetAnswered: () => void;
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
            removed: isCurrent ? snapshot.removed : [],
            add: async (input, isSentNow = false, files = []) => {
                const note = await notesStore.add(threadId, input, files);

                if (isSentNow) {
                    try {
                        await notesStore.sendNow(threadId, note.id, crypto.randomUUID());
                    } catch (failure) {
                        toast.error(`The note is on the list, but it was not sent. ${failure instanceof Error ? failure.message : ''}`.trim());
                    }
                }

                return note;
            },
            update: (id, body) => notesStore.update(threadId, id, body),
            remove: (id) => notesStore.remove(threadId, id),
            removeWithUndo: (id) => void notesStore.removeWithUndo(threadId, id).catch((failure: unknown) => toast.error(`The note was not removed. ${failure instanceof Error ? failure.message : ''}`.trim())),
            undoRemove: (id) => void notesStore.undoRemove(threadId, id).catch((failure: unknown) => toast.error(failure instanceof Error ? failure.message : 'The note could not be put back.')),
            send: (sendKey) => notesStore.send(threadId, sendKey),
            answeredSendKey: isCurrent ? snapshot.answeredSendKey : null,
            forgetAnswered: notesStore.forgetAnswered,
        }),
        [snapshot, isCurrent, threadId],
    );
}
