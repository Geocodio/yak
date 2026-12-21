import type { UnsentMessage } from './outbox';

type Kept = { id: string; pageId: string; userId: number; threadId: string; messages: UnsentMessage[] };

export type OutboxStore = {
    save: (threadId: string, messages: UnsentMessage[]) => void;
    /** Hands over what pages that are gone left behind. A page that is still open keeps its own messages. */
    adopt: (restore: (threadId: string, messages: UnsentMessage[]) => void) => Promise<void>;
};

const STORE = 'unsent';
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
        const orphans = (await readAll(await database)).filter((kept) => kept.userId === userId && kept.pageId !== pageId && !open.has(lockOf(kept.pageId)));

        for (const { id, threadId, messages } of orphans) {
            // Saved under this page before the old record goes, so a page that closes in between loses nothing.
            restore(threadId, messages);
            await change((records) => records.delete(id));
        }
    };

    return {
        save(threadId, messages) {
            const id = `${pageId}:${threadId}`;
            void change((records) => (messages.length === 0 ? records.delete(id) : records.put({ id, pageId, userId, threadId, messages } satisfies Kept)));
        },
        // One page at a time, so two tabs that open together do not both take the same message.
        adopt: (restore) => (locks === undefined ? adoptOrphans(restore) : locks.request('yak-outbox', () => adoptOrphans(restore))).catch(() => {}),
    };
}
