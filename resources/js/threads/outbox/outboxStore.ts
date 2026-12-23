import type { UnsentMessage } from './outbox';

export type Kept = { id: string; pageId: string; userId: number; threadId: string; messages: UnsentMessage[] };

export type OutboxStore = {
    save: (threadId: string, messages: UnsentMessage[]) => void;
    /** Hands over what pages that are gone left behind, and what `leave` left, where `isWanted` says so. A page that is still open keeps its own messages. */
    adopt: (restore: (threadId: string, messages: UnsentMessage[]) => void, isWanted: (kept: Kept) => boolean) => Promise<void>;
    /** Keeps the thread's messages for whichever page shows the thread, no longer as this page's own. Says whether the browser could store them. */
    leave: (threadId: string, messages: UnsentMessage[]) => Promise<boolean>;
    /** Removes every kept message, for when the person logs out. */
    clear: () => Promise<boolean>;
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
 * browser has no database, or no random ids (plain http); a write that fails is skipped, and the message then lives in the page only.
 */
export function openOutboxStore(userId: number): OutboxStore | null {
    if (typeof indexedDB === 'undefined' || typeof crypto.randomUUID === 'undefined') {
        return null;
    }

    const pageId = crypto.randomUUID();
    const database = openDatabase();
    const locks: LockManager | undefined = navigator.locks;
    void locks?.request(lockOf(pageId), () => new Promise(() => {}));

    let lastAdoption: Promise<void> = Promise.resolve();

    /** Resolves once the change is on the disk, or with false when it was skipped. */
    const change = (run: (records: IDBObjectStore) => void): Promise<boolean> =>
        database.then((opened) => new Promise<boolean>((resolve, reject) => {
            const transaction = opened.transaction(STORE, 'readwrite');
            transaction.oncomplete = () => resolve(true);
            transaction.onabort = () => reject(transaction.error);
            run(transaction.objectStore(STORE));
        })).catch(() => false);

    const adoptOrphans = async (restore: (threadId: string, messages: UnsentMessage[]) => void, isWanted: (kept: Kept) => boolean): Promise<void> => {
        const open = new Set((await locks?.query())?.held?.map((lock) => lock.name));
        const orphans = (await readAll(await database)).filter((kept) => kept.pageId !== pageId && !open.has(lockOf(kept.pageId)));

        for (const kept of orphans) {
            const { id, threadId } = kept;
            const recent = kept.messages.filter((message) => Date.now() - Date.parse(message.createdAt) < KEEP_FOR_MS);
            const isOurs = kept.userId === userId && recent.length > 0;

            if (isOurs && !isWanted({ ...kept, messages: recent })) {
                continue;
            }

            // Saved under this page before the old record goes, so a page that closes in between loses nothing. What another
            // person left in this browser is never restored, only removed.
            if (isOurs) {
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
        leave: (threadId, messages) => change((records) => {
            const leftId = crypto.randomUUID();
            records.put({ id: leftId, pageId: leftId, userId, threadId, messages } satisfies Kept);
            records.delete(`${pageId}:${threadId}`);
        }),
        clear: () => change((records) => records.clear()),
        // One at a time, in this page and among all pages, so nobody takes a message that is being taken.
        adopt(restore, isWanted) {
            const run = (): Promise<void> => adoptOrphans(restore, isWanted);
            lastAdoption = lastAdoption.then(() => (locks === undefined ? run() : locks.request('yak-outbox', run))).catch(() => {});

            return lastAdoption;
        },
    };
}
