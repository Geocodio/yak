import { randomUUID } from 'node:crypto';
import net from 'node:net';

export type Installation = {
    id: string;
    name: string;
    url: string;
    letter: string;
    state: 'ready' | 'signedOut' | 'unreachable' | 'tooOld';
    previewHostSuffix: string | null;
};

export type QuickError = 'unknownInstallation' | 'signedOut' | 'unreachable' | 'tooOld' | 'refused' | 'quickUnavailable';

export type InstallationsAnswer = { installations: Installation[]; defaultInstallation: string | null; isStoreReadable?: boolean } | { error: QuickError };

export type SessionCodeAnswer = { redeemUrl: string; code: string } | { error: QuickError };

type Answer = Record<string, unknown>;

type Pending = { resolve: (answer: Answer) => void; timer: ReturnType<typeof setTimeout> };

const knownErrors: ReadonlySet<string> = new Set<QuickError>([
    'unknownInstallation',
    'signedOut',
    'unreachable',
    'tooOld',
    'refused',
    'quickUnavailable',
]);

function hasParsableUrl(row: unknown): boolean {
    const url = typeof row === 'object' && row !== null ? (row as { url?: unknown }).url : undefined;
    return typeof url === 'string' && URL.canParse(url);
}

/** Quick's errors the main window does not know by name (badRequest, lineTooLong, ...) read as a refusal. */
function errorName(value: unknown): QuickError {
    return typeof value === 'string' && knownErrors.has(value) ? (value as QuickError) : 'refused';
}

/**
 * The client of Yak Quick's local socket: newline-delimited JSON, one answer per request id, plus pushed
 * `installationsChanged` notices. The connection opens with the first request and reopens after it ends.
 */
export class QuickLink {
    private socket: net.Socket | null = null;
    private buffer = '';
    private readonly pending = new Map<string, Pending>();
    private readonly listeners = new Set<() => void>();
    private readonly timeoutMs: number;
    private readonly sessionCodeTimeoutMs: number;
    private isClosed = false;
    private refreshOnConnect = false;
    private failedAttempts = 0;
    private retryTimer: ReturnType<typeof setTimeout> | null = null;

    constructor(
        private readonly socketPath: string,
        options: { timeoutMs?: number; sessionCodeTimeoutMs?: number } = {},
    ) {
        this.timeoutMs = options.timeoutMs ?? 5000;
        // Yak Quick waits up to 8 s for a starting session, then the code request gets 10 s with no retry: 18 s at worst, so the answer is awaited 20 s.
        // A code request that times out answers `unreachable` (Try again), never `quickUnavailable`, which restarts Yak Quick.
        this.sessionCodeTimeoutMs = options.sessionCodeTimeoutMs ?? options.timeoutMs ?? 20_000;
    }

    async installations(): Promise<InstallationsAnswer> {
        const answer = await this.request({ type: 'installations' });
        if (typeof answer.error === 'string') {
            return { error: errorName(answer.error) };
        }
        if (!Array.isArray(answer.installations)) {
            return { error: 'refused' };
        }
        return {
            installations: answer.installations.filter(hasParsableUrl) as Installation[],
            defaultInstallation: typeof answer.defaultInstallation === 'string' ? answer.defaultInstallation : null,
            // Yak Quick says so when it could not read its stored list; older builds leave the field out, and their list is readable.
            ...(answer.isStoreReadable === false ? { isStoreReadable: false } : {}),
        };
    }

    async sessionCode(installation: string, path: string): Promise<SessionCodeAnswer> {
        const answer = await this.request({ type: 'sessionCode', installation, path }, this.sessionCodeTimeoutMs, 'unreachable');
        if (typeof answer.error === 'string') {
            return { error: errorName(answer.error) };
        }
        if (typeof answer.redeemUrl !== 'string' || typeof answer.code !== 'string') {
            return { error: 'refused' };
        }
        return { redeemUrl: answer.redeemUrl, code: answer.code };
    }

    async openConnect(): Promise<void> {
        const answer = await this.request({ type: 'openConnect' });
        if (answer.ok !== true) {
            throw new Error(typeof answer.error === 'string' ? answer.error : 'refused');
        }
    }

    /**
     * Asks Yak Quick to save its open window and quit. Resolves on the answer, after `timeoutMs`, or at once when Yak Quick
     * is not running; it never rejects, because an update must install either way.
     */
    async quit(timeoutMs = 3000): Promise<void> {
        await this.request({ type: 'quit' }, timeoutMs);
    }

    onInstallationsChanged(listener: () => void): () => void {
        this.listeners.add(listener);
        return () => {
            this.listeners.delete(listener);
        };
    }

    /**
     * Opens the connection and keeps it open: a connection that ends is reopened after 1, 2, 4 ... up to 10 seconds,
     * and the listeners are told after every reopening because notices sent during the gap are lost.
     */
    connect(): void {
        if (this.isClosed || this.socket !== null) {
            return;
        }
        if (this.retryTimer !== null) {
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        }
        const socket = net.createConnection(this.socketPath);
        this.socket = socket;
        this.buffer = '';
        socket.setEncoding('utf8');
        socket.on('connect', () => {
            this.failedAttempts = 0;
            if (this.refreshOnConnect) {
                this.refreshOnConnect = false;
                this.notifyListeners();
            }
        });
        socket.on('data', (chunk: string) => this.receive(chunk));
        socket.on('error', () => {});
        socket.on('close', () => {
            if (this.socket !== socket) {
                return;
            }
            this.socket = null;
            this.refreshOnConnect = true;
            this.failPending();
            this.scheduleReconnect();
        });
    }

    close(): void {
        this.isClosed = true;
        if (this.retryTimer !== null) {
            clearTimeout(this.retryTimer);
            this.retryTimer = null;
        }
        const socket = this.socket;
        this.socket = null;
        socket?.destroy();
        this.failPending();
    }

    private scheduleReconnect(): void {
        if (this.isClosed || this.retryTimer !== null) {
            return;
        }
        const delay = Math.min(1000 * 2 ** this.failedAttempts, 10_000);
        this.failedAttempts += 1;
        this.retryTimer = setTimeout(() => {
            this.retryTimer = null;
            this.connect();
        }, delay);
    }

    private notifyListeners(): void {
        this.listeners.forEach((listener) => listener());
    }

    /** A request that gets no answer in time ends with `timeoutError`; a connection that fails ends with `quickUnavailable`. */
    private request(body: Record<string, unknown>, timeoutMs = this.timeoutMs, timeoutError: QuickError = 'quickUnavailable'): Promise<Answer> {
        if (this.isClosed) {
            return Promise.resolve({ error: 'quickUnavailable' });
        }
        const id = randomUUID();
        return new Promise<Answer>((resolve) => {
            const timer = setTimeout(() => {
                this.pending.delete(id);
                resolve({ error: timeoutError });
                if (this.socket?.connecting === true) {
                    this.socket.destroy();
                }
            }, timeoutMs);
            this.pending.set(id, { resolve, timer });
            this.connect();
            this.socket?.write(`${JSON.stringify({ id, ...body })}\n`);
        });
    }

    private receive(chunk: string): void {
        this.buffer += chunk;
        let newline = this.buffer.indexOf('\n');
        while (newline >= 0) {
            this.handleLine(this.buffer.slice(0, newline));
            this.buffer = this.buffer.slice(newline + 1);
            newline = this.buffer.indexOf('\n');
        }
    }

    private handleLine(line: string): void {
        let message: unknown;
        try {
            message = JSON.parse(line);
        } catch {
            return;
        }
        if (typeof message !== 'object' || message === null) {
            return;
        }
        const answer = message as Answer;
        if (answer.type === 'installationsChanged') {
            this.notifyListeners();
            return;
        }
        const entry = typeof answer.id === 'string' ? this.pending.get(answer.id) : undefined;
        if (entry !== undefined && typeof answer.id === 'string') {
            clearTimeout(entry.timer);
            this.pending.delete(answer.id);
            entry.resolve(answer);
        }
    }

    private failPending(): void {
        for (const entry of this.pending.values()) {
            clearTimeout(entry.timer);
            entry.resolve({ error: 'quickUnavailable' });
        }
        this.pending.clear();
    }
}
