import type { ThreadNote, ThreadNotesResponse } from '../../types/thread-notes.ts';

/** What a person types for a new note, as the notes route takes it. */
export type NewNoteInput =
    | { body: string; surface: 'code'; anchor: { repo: string; path: string; side: 'old' | 'new' | 'file'; startLine: number; endLine: number; lines: string[] } }
    | { body: string; surface: 'shared_file'; anchor: { artifactId: string; version: number; yakId: string | null; selector: string; tag: string; text: string; elementPath: string | null } }
    | { body: string; surface: 'api_response'; anchor: { responseId: string } }
    | { body: string; surface: 'app'; anchor: { app: string | null; path: string; selector: string; tag: string; text: string; elementPath: string | null; frameWidth: number; rect: { x: number; y: number; width: number; height: number } } };

/** The HTTP layer of the store; every method throws an `Error` whose message a person can read. */
export type NotesFetcher = {
    list(threadId: string): Promise<ThreadNotesResponse>;
    add(threadId: string, input: NewNoteInput, files: File[]): Promise<ThreadNote>;
    update(threadId: string, id: number, body: string): Promise<ThreadNote>;
    remove(threadId: string, id: number): Promise<void>;
    /** Puts a note its author removed moments ago back, with its id and number. */
    restore(threadId: string, id: number): Promise<ThreadNote>;
    send(threadId: string, sendKey: string): Promise<void>;
    sendNow(threadId: string, id: number, sendKey: string): Promise<void>;
};

/**
 * `removed` holds the notes removed from the list that Undo can still bring back, newest last. `answeredSendKey` names
 * the newest set that Yak finished while this page watched; a set that was already answered on load is never named.
 */
export type NotesSnapshot = { threadId: string | null; notes: ThreadNote[]; waitingSendKeys: string[]; isLoading: boolean; error: string | null; removed: ThreadNote[]; answeredSendKey: string | null };

const EMPTY: NotesSnapshot = { threadId: null, notes: [], waitingSendKeys: [], isLoading: false, error: null, removed: [], answeredSendKey: null };

/** How long the list offers Undo for a removed note; the server keeps it a little longer, for a slow request. */
export const UNDO_MILLISECONDS = 6000;

export type NotesTimers = { setTimeout: (callback: () => void, milliseconds: number) => unknown; clearTimeout: (handle: unknown) => void };

const globalTimers: NotesTimers = {
    setTimeout: (callback, milliseconds) => globalThis.setTimeout(callback, milliseconds),
    clearTimeout: (handle) => globalThis.clearTimeout(handle as ReturnType<typeof setTimeout>),
};

const byNumber = (notes: ThreadNote[]): ThreadNote[] => [...notes].sort((a, b) => a.number - b.number);

/** The send key of the newest set that had a sent note before and is all done now. */
function newlyAnswered(before: ThreadNote[], after: ThreadNote[]): string | null {
    const wasSent = new Set(before.filter((note) => note.state === 'sent').map((note) => note.sendKey));

    return after.filter((note) => wasSent.has(note.sendKey) && after.every((other) => other.sendKey !== note.sendKey || other.state === 'done')).at(-1)?.sendKey ?? null;
}

/** The notes of the one thread on screen, observable through `subscribe` and `getSnapshot`. */
export function createNotesStore(fetcher: NotesFetcher, timers: NotesTimers = globalTimers) {
    let snapshot: NotesSnapshot = EMPTY;
    let latestLoad = 0;
    const listeners = new Set<() => void>();
    /** The timers that end the undo time of each removed note, by id. */
    const undoTimers = new Map<number, unknown>();
    const forgetRemoved = (id: number): void => {
        timers.clearTimeout(undoTimers.get(id));
        undoTimers.delete(id);
        publish({ removed: snapshot.removed.filter((known) => known.id !== id) });
    };

    const publish = (next: Partial<NotesSnapshot>): void => {
        snapshot = { ...snapshot, ...next };
        listeners.forEach((listener) => listener());
    };

    /** Applies a change only while the thread it belongs to is still the one shown. */
    const ifShown = (threadId: string, change: () => Partial<NotesSnapshot>): void => {
        if (snapshot.threadId === threadId) {
            publish(change());
        }
    };

    return {
        subscribe(listener: () => void): () => void {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },

        getSnapshot(): NotesSnapshot {
            return snapshot;
        },

        async load(threadId: string): Promise<void> {
            const requestId = ++latestLoad;

            if (snapshot.threadId !== threadId) {
                undoTimers.forEach((timer) => timers.clearTimeout(timer));
                undoTimers.clear();
                publish({ ...EMPTY, threadId, isLoading: true });
            } else {
                publish({ isLoading: true });
            }

            try {
                const response = await fetcher.list(threadId);

                if (requestId === latestLoad && snapshot.threadId === threadId) {
                    const notes = byNumber(response.notes);
                    publish({ notes, waitingSendKeys: response.waitingSendKeys, isLoading: false, error: null, answeredSendKey: newlyAnswered(snapshot.notes, notes) ?? snapshot.answeredSendKey });
                }
            } catch (failure) {
                if (requestId === latestLoad && snapshot.threadId === threadId) {
                    publish({ isLoading: false, error: failure instanceof Error ? failure.message : 'The notes could not be loaded.' });
                }
            }
        },

        async add(threadId: string, input: NewNoteInput, files: File[] = []): Promise<ThreadNote> {
            const note = await fetcher.add(threadId, input, files);
            ifShown(threadId, () => ({ notes: byNumber([...snapshot.notes.filter((known) => known.id !== note.id), note]) }));

            return note;
        },

        async update(threadId: string, id: number, body: string): Promise<ThreadNote> {
            const note = await fetcher.update(threadId, id, body);
            ifShown(threadId, () => ({ notes: snapshot.notes.map((known) => (known.id === id ? note : known)) }));

            return note;
        },

        async remove(threadId: string, id: number): Promise<void> {
            await fetcher.remove(threadId, id);
            ifShown(threadId, () => ({ notes: snapshot.notes.filter((known) => known.id !== id) }));
        },

        /**
         * Removes a note: it leaves the list at once and the server deletes it, so no send includes it from then on. For
         * the undo time `removed` holds it, and `undoRemove` puts it back. When the delete fails the note returns.
         */
        async removeWithUndo(threadId: string, id: number): Promise<void> {
            const note = snapshot.threadId === threadId ? snapshot.notes.find((known) => known.id === id) : undefined;

            if (note === undefined) {
                return;
            }

            publish({ notes: snapshot.notes.filter((known) => known.id !== id) });

            try {
                await fetcher.remove(threadId, id);
            } catch (failure) {
                ifShown(threadId, () => ({ notes: byNumber([...snapshot.notes.filter((known) => known.id !== id), note]) }));

                throw failure;
            }

            ifShown(threadId, () => ({ removed: [...snapshot.removed.filter((known) => known.id !== id), note] }));
            undoTimers.set(id, timers.setTimeout(() => forgetRemoved(id), UNDO_MILLISECONDS));
        },

        /** Puts a removed note back as the server stored it. A failed Undo keeps the note offered for another try. */
        async undoRemove(threadId: string, id: number): Promise<void> {
            const note = await fetcher.restore(threadId, id);
            forgetRemoved(id);
            ifShown(threadId, () => ({ notes: byNumber([...snapshot.notes.filter((known) => known.id !== id), note]) }));
        },

        /** The tray has shown the answered set, so it does not come back. */
        forgetAnswered(): void {
            publish({ answeredSendKey: null });
        },

        async send(threadId: string, sendKey: string): Promise<void> {
            await fetcher.send(threadId, sendKey);
            await this.load(threadId);
        },

        /** Sends one note by itself; the others stay on the list. */
        async sendNow(threadId: string, id: number, sendKey: string): Promise<void> {
            await fetcher.sendNow(threadId, id, sendKey);
            await this.load(threadId);
        },
    };
}
