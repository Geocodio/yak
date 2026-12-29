/** Steer reaches the running turn; after_turn waits for it to finish. */
export type MessageDelivery = 'steer' | 'after_turn';

export type UnsentStatus = 'queued' | 'sending' | 'slow' | 'waiting' | 'refused';

/** A message the person sent that the server has not confirmed yet. */
export type UnsentMessage = { key: string; text: string; model: string | null; effort: string | null; files: File[]; refs: string[]; kind: 'ask' | 'comment'; delivery?: MessageDelivery; /** The open held steps the page showed when the person sent it: a reply answers only steps its sender saw. */ holdIds?: string[]; status: UnsentStatus; /** An earlier send of it failed. */ isRetry?: boolean; reason: string | null; createdAt: string };

export type PostOutcome = { kind: 'sent'; redirect?: string } | { kind: 'refused'; reason: string } | { kind: 'unreachable' };

/** Why a send failed when the person was signed out meanwhile. A new page is signed in again, so it sends the message by itself. */
export const SESSION_ENDED = 'Your session expired. Reload the page, then retry.';
/** A restored message older than this waits for the person: its thread may have moved on. */
const RESEND_WITHIN_MS = 24 * 60 * 60 * 1000;
const TOO_OLD = 'Yak could not send this when you wrote it. Retry sends it now.';

const isTooOld = (message: UnsentMessage, now: number): boolean => now - Date.parse(message.createdAt) > RESEND_WITHIN_MS;

/** Whether a kept message goes out only when a person says so: the server refused it, or it is too old. */
export function needsPerson(message: UnsentMessage, now: number = Date.now()): boolean {
    return (message.status === 'refused' && message.reason !== SESSION_ENDED) || isTooOld(message, now);
}

type OutboxOptions = {
    post: (threadId: string, message: UnsentMessage, signal: AbortSignal) => Promise<PostOutcome>;
    /** Resolves once the page shows the delivered message, so the unsent copy can go without a gap. */
    onDelivered: (threadId: string, outcome: { redirect?: string }) => Promise<void>;
    newKey?: () => string;
    schedule?: (callback: () => void, milliseconds: number) => unknown;
    /** Keeps the thread's unsent messages for a later page; called when one is added, leaves, or is refused. */
    save?: (threadId: string, messages: UnsentMessage[]) => void;
    now?: () => number;
    slowAfterMs?: number;
    retryAfterMs?: number;
};

const EMPTY: UnsentMessage[] = [];

/**
 * Per-thread send queues that live outside the page, so a send survives navigation between threads.
 * Each queue sends its head only: a message that waits or was refused holds the ones behind it, which keeps order.
 * A repeat reuses the message key, and the server takes each key once.
 */
export function createOutbox(options: OutboxOptions) {
    const { post, onDelivered, newKey = () => crypto.randomUUID(), schedule = (callback, milliseconds) => setTimeout(callback, milliseconds), save = () => {}, now = () => Date.now(), slowAfterMs = 8000, retryAfterMs = 4000 } = options;
    const queues = new Map<string, UnsentMessage[]>();
    const inFlight = new Map<string, AbortController>();
    const listeners = new Set<() => void>();

    /** What a later page needs to know of a queue; the steps of a send in progress are left out. */
    const outlineOf = (messages: UnsentMessage[]): string => messages.map(({ key, status }) => `${key}:${status === 'refused'}`).join();
    const write = (threadId: string, next: UnsentMessage[]): void => {
        const previous = queues.get(threadId) ?? EMPTY;
        queues.set(threadId, next);
        if (outlineOf(previous) !== outlineOf(next)) {
            save(threadId, next);
        }
        listeners.forEach((listener) => listener());
    };
    const patch = (threadId: string, key: string, change: Partial<UnsentMessage>): void =>
        write(threadId, (queues.get(threadId) ?? EMPTY).map((message) => (message.key === key ? { ...message, ...change } : message)));
    const drop = (threadId: string, key: string): void => write(threadId, (queues.get(threadId) ?? EMPTY).filter((message) => message.key !== key));
    const find = (threadId: string, key: string): UnsentMessage | undefined => queues.get(threadId)?.find((message) => message.key === key);

    const pump = async (threadId: string): Promise<void> => {
        const head = queues.get(threadId)?.[0];

        if (head === undefined || head.status !== 'queued' || inFlight.has(threadId)) {
            return;
        }

        const controller = new AbortController();
        inFlight.set(threadId, controller);
        patch(threadId, head.key, { status: 'sending', reason: null });
        schedule(() => find(threadId, head.key)?.status === 'sending' && inFlight.get(threadId) === controller && patch(threadId, head.key, { status: 'slow' }), slowAfterMs);

        const outcome = await post(threadId, head, controller.signal).catch((): PostOutcome => ({ kind: 'unreachable' }));
        inFlight.delete(threadId);

        if (find(threadId, head.key) === undefined) {
            // Cancelled while in flight.
        } else if (outcome.kind === 'sent') {
            await onDelivered(threadId, outcome).catch(() => {});
            drop(threadId, head.key);
        } else if (outcome.kind === 'refused') {
            patch(threadId, head.key, { status: 'refused', reason: outcome.reason });
        } else {
            patch(threadId, head.key, { status: 'waiting' });
            schedule(() => find(threadId, head.key)?.status === 'waiting' && retry(threadId, head.key), retryAfterMs);
        }

        void pump(threadId);
    };

    const retry = (threadId: string, key: string): void => {
        patch(threadId, key, { status: 'queued', isRetry: true, reason: null });
        void pump(threadId);
    };

    return {
        subscribe(listener: () => void): () => void {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        messages: (threadId: string): UnsentMessage[] => queues.get(threadId) ?? EMPTY,
        isEmpty: (): boolean => [...queues.values()].every((messages) => messages.length === 0),
        enqueue(threadId: string, text: string, model: string | null, effort: string | null, files: File[] = [], refs: string[] = [], kind: 'ask' | 'comment' = 'ask', delivery?: MessageDelivery, holdIds?: string[]): void {
            write(threadId, [...(queues.get(threadId) ?? EMPTY), { key: newKey(), text, model, effort, files, refs, kind, delivery, holdIds, status: 'queued', reason: null, createdAt: new Date().toISOString() }]);
            void pump(threadId);
        },
        retry,
        /** Takes over the unsent messages of a page that is gone, and sends them ahead of newer ones. */
        restore(threadId: string, messages: UnsentMessage[]): void {
            // A page that closed while it took a message over leaves it twice.
            const restored = messages.filter(({ key }) => find(threadId, key) === undefined).map((message): UnsentMessage => {
                if (!needsPerson(message, now())) {
                    return { ...message, status: 'queued', reason: null };
                }

                return message.status === 'refused' && message.reason !== SESSION_ENDED ? message : { ...message, status: 'refused', reason: TOO_OLD };
            });
            write(threadId, [...restored, ...(queues.get(threadId) ?? EMPTY)]);
            void pump(threadId);
        },
        /** Lets go of the thread's messages without a change to what is kept, for when another page takes them. */
        release(threadId: string): void {
            queues.delete(threadId);
            listeners.forEach((listener) => listener());
        },
        /** Stops every send and forgets all messages, for when the person logs out. */
        clear(): void {
            inFlight.forEach((controller) => controller.abort());
            queues.clear();
            listeners.forEach((listener) => listener());
        },
        /** Retries every message that waits for a connection, for when the browser reports the link is back. */
        retryWaiting(): void {
            queues.forEach((messages, threadId) => messages.filter((message) => message.status === 'waiting').forEach((message) => retry(threadId, message.key)));
        },
        /** Takes the message out of the queue and returns its text for the composer. */
        cancel(threadId: string, key: string): string {
            const message = find(threadId, key);

            if (message !== undefined && queues.get(threadId)?.[0]?.key === key) {
                inFlight.get(threadId)?.abort();
            }

            drop(threadId, key);
            void pump(threadId);

            return message?.text ?? '';
        },
    };
}
