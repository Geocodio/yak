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
    add(threadId: string, input: NewNoteInput): Promise<ThreadNote>;
    update(threadId: string, id: number, body: string): Promise<ThreadNote>;
    remove(threadId: string, id: number): Promise<void>;
    send(threadId: string, sendKey: string): Promise<void>;
    sendNow(threadId: string, id: number, sendKey: string): Promise<void>;
};

/** `removed` holds the notes taken off the list that Undo can still bring back, newest last. */
export type NotesSnapshot = { threadId: string | null; notes: ThreadNote[]; waitingSendKeys: string[]; isLoading: boolean; error: string | null; removed: ThreadNote[] };

const EMPTY: NotesSnapshot = { threadId: null, notes: [], waitingSendKeys: [], isLoading: false, error: null, removed: [] };

/** How long Undo can bring back a removed note before the server deletes it. */
export const UNDO_MILLISECONDS = 6000;

export type NotesTimers = { setTimeout: (callback: () => void, milliseconds: number) => unknown; clearTimeout: (handle: unknown) => void };

const globalTimers: NotesTimers = {
    setTimeout: (callback, milliseconds) => globalThis.setTimeout(callback, milliseconds),
    clearTimeout: (handle) => globalThis.clearTimeout(handle as ReturnType<typeof setTimeout>),
};

const byNumber = (notes: ThreadNote[]): ThreadNote[] => [...notes].sort((a, b) => a.number - b.number);

/** The notes of the one thread on screen, observable through `subscribe` and `getSnapshot`. */
export function createNotesStore(fetcher: NotesFetcher, timers: NotesTimers = globalTimers) {
    let snapshot: NotesSnapshot = EMPTY;
    let latestLoad = 0;
    const listeners = new Set<() => void>();
    /** Removed notes waiting out the undo time, by id: the thread, the note and the timer that deletes it. */
    const pending = new Map<number, { threadId: string; note: ThreadNote; timer: unknown }>();
    const isPending = (note: ThreadNote): boolean => pending.has(note.id);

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
                void this.flushRemovals();
                publish({ ...EMPTY, threadId, isLoading: true });
            } else {
                publish({ isLoading: true });
            }

            try {
                const response = await fetcher.list(threadId);

                if (requestId === latestLoad && snapshot.threadId === threadId) {
                    publish({ notes: byNumber(response.notes.filter((note) => !isPending(note))), waitingSendKeys: response.waitingSendKeys, isLoading: false, error: null });
                }
            } catch (failure) {
                if (requestId === latestLoad && snapshot.threadId === threadId) {
                    publish({ isLoading: false, error: failure instanceof Error ? failure.message : 'The notes could not be loaded.' });
                }
            }
        },

        async add(threadId: string, input: NewNoteInput): Promise<ThreadNote> {
            const note = await fetcher.add(threadId, input);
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
         * Takes a note off the list at once and deletes it on the server once the undo time is over. `onFailure` hears
         * when that delete fails; the note is back on the list then.
         */
        removeLater(threadId: string, id: number, onFailure: (message: string) => void = () => {}): void {
            const note = snapshot.threadId === threadId ? snapshot.notes.find((known) => known.id === id) : undefined;

            if (note === undefined || pending.has(id)) {
                return;
            }

            const timer = timers.setTimeout(() => void this.finishRemoval(id).catch((failure: unknown) => onFailure(failure instanceof Error ? failure.message : 'The note was not removed.')), UNDO_MILLISECONDS);
            pending.set(id, { threadId, note, timer });
            publish({ notes: snapshot.notes.filter((known) => known.id !== id), removed: [...snapshot.removed, note] });
        },

        /** Puts a removed note back while the undo time lasts. */
        undoRemove(id: number): void {
            const entry = pending.get(id);

            if (entry === undefined) {
                return;
            }

            timers.clearTimeout(entry.timer);
            pending.delete(id);
            ifShown(entry.threadId, () => ({ notes: byNumber([...snapshot.notes, entry.note]), removed: snapshot.removed.filter((known) => known.id !== id) }));
        },

        /** Deletes one removed note on the server now; it comes back on the list when that fails. */
        async finishRemoval(id: number): Promise<void> {
            const entry = pending.get(id);

            if (entry === undefined) {
                return;
            }

            timers.clearTimeout(entry.timer);
            pending.delete(id);
            ifShown(entry.threadId, () => ({ removed: snapshot.removed.filter((known) => known.id !== id) }));

            try {
                await fetcher.remove(entry.threadId, id);
            } catch (failure) {
                ifShown(entry.threadId, () => ({ notes: byNumber([...snapshot.notes, entry.note]) }));

                throw failure;
            }
        },

        /** Deletes every removed note on the server now, as a send or another thread needs; false when a delete failed. */
        async flushRemovals(): Promise<boolean> {
            const results = await Promise.allSettled([...pending.keys()].map((id) => this.finishRemoval(id)));

            return results.every((result) => result.status === 'fulfilled');
        },

        async send(threadId: string, sendKey: string): Promise<void> {
            // The server sends every note on the list, so a removed note that is still stored would go out with them.
            if (!(await this.flushRemovals())) {
                throw new Error('A removed note could not be deleted, so nothing was sent. It is back on the list. Try again.');
            }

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
