import type { UnsentMessage } from './outbox';

type Kept = { id: string; pageId: string; userId: number; threadId: string; messages: UnsentMessage[] };

export type OutboxStore = {
    save: (threadId: string, messages: UnsentMessage[]) => void;
    /** Hands over what pages that are gone left behind. A page that is still open keeps its own messages. */
    adopt: (restore: (threadId: string, messages: UnsentMessage[]) => void) => Promise<void>;
    /** Removes every kept message, for when the person logs out. */
    clear: () => Promise<void>;
};

const STORE = 'unsent';
/** A message that nobody came back for in this time is removed. */
const KEEP_FOR_MS = 7 * 24 * 60 * 60 * 1000;
const lockOf = (pageId: string): string => `yak-outbox:${pageId}`;

function openDatabase(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open('yak-outbox', 1);
        request.onupgradeneeded = () => request.result.createObjectStore(STORE, { keyPath: 'id' });
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

function readAll(database: IDBDatabase): Promise<Kept[]> {
    return new Promise((resolve, reject) => {
        const request = database.transaction(STORE).objectStore(STORE).getAll() as IDBRequest<Kept[]>;
        request.onsuccess = () => resolve(request.result);
        request.onerror = () => reject(request.error);
    });
}

/**
 * Unsent messages, with their files, in the browser's database. Each page keeps its own records and holds a lock while it
 * lives, so a new page can tell a message that was left behind from one that another tab is still sending. Null where the
 * browser has no database; a write that fails is skipped, and the message then lives in the page only.
 */
export function openOutboxStore(userId: number): OutboxStore | null {
    if (typeof indexedDB === 'undefined') {
        return null;
    }

    const pageId = crypto.randomUUID();
    const database = openDatabase();
    const locks: LockManager | undefined = navigator.locks;
    void locks?.request(lockOf(pageId), () => new Promise(() => {}));

    const change = (run: (records: IDBObjectStore) => void): Promise<void> =>
        database.then((opened) => run(opened.transaction(STORE, 'readwrite').objectStore(STORE))).catch(() => {});

    const adoptOrphans = async (restore: (threadId: string, messages: UnsentMessage[]) => void): Promise<void> => {
        const open = new Set((await locks?.query())?.held?.map((lock) => lock.name));
        const orphans = (await readAll(await database)).filter((kept) => kept.pageId !== pageId && !open.has(lockOf(kept.pageId)));

        for (const { id, userId: authorId, threadId, messages } of orphans) {
            const recent = messages.filter((message) => Date.now() - Date.parse(message.createdAt) < KEEP_FOR_MS);

            // Saved under this page before the old record goes, so a page that closes in between loses nothing. What another
            // person left in this browser is never restored, only removed.
            if (authorId === userId && recent.length > 0) {
                restore(threadId, recent);
            }

            await change((records) => records.delete(id));
        }
    };

    return {
        save(threadId, messages) {
            const id = `${pageId}:${threadId}`;
            void change((records) => (messages.length === 0 ? records.delete(id) : records.put({ id, pageId, userId, threadId, messages } satisfies Kept)));
        },
        clear: () => change((records) => records.clear()),
        // One page at a time, so two tabs that open together do not both take the same message.
        adopt: (restore) => (locks === undefined ? adoptOrphans(restore) : locks.request('yak-outbox', () => adoptOrphans(restore))).catch(() => {}),
    };
}
