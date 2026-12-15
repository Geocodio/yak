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

export type NotesSnapshot = { threadId: string | null; notes: ThreadNote[]; waitingSendKeys: string[]; isLoading: boolean; error: string | null };

const EMPTY: NotesSnapshot = { threadId: null, notes: [], waitingSendKeys: [], isLoading: false, error: null };

const byNumber = (notes: ThreadNote[]): ThreadNote[] => [...notes].sort((a, b) => a.number - b.number);

/** The notes of the one thread on screen, observable through `subscribe` and `getSnapshot`. */
export function createNotesStore(fetcher: NotesFetcher) {
    let snapshot: NotesSnapshot = EMPTY;
    let latestLoad = 0;
    const listeners = new Set<() => void>();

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
                publish({ ...EMPTY, threadId, isLoading: true });
            } else {
                publish({ isLoading: true });
            }

            try {
                const response = await fetcher.list(threadId);

                if (requestId === latestLoad && snapshot.threadId === threadId) {
                    publish({ notes: byNumber(response.notes), waitingSendKeys: response.waitingSendKeys, isLoading: false, error: null });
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
