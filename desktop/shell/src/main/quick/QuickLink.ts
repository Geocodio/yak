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

export type InstallationsAnswer = { installations: Installation[]; defaultInstallation: string | null } | { error: QuickError };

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

    constructor(
        private readonly socketPath: string,
        options: { timeoutMs?: number } = {},
    ) {
        this.timeoutMs = options.timeoutMs ?? 5000;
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
            installations: answer.installations as Installation[],
            defaultInstallation: typeof answer.defaultInstallation === 'string' ? answer.defaultInstallation : null,
        };
    }

    async sessionCode(installation: string, path: string): Promise<SessionCodeAnswer> {
        const answer = await this.request({ type: 'sessionCode', installation, path });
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

    onInstallationsChanged(listener: () => void): () => void {
        this.listeners.add(listener);
        return () => {
            this.listeners.delete(listener);
        };
    }

    close(): void {
        this.socket?.destroy();
        this.failPending();
    }

    private request(body: Record<string, unknown>): Promise<Answer> {
        const id = randomUUID();
        return new Promise<Answer>((resolve) => {
            const timer = setTimeout(() => {
                this.pending.delete(id);
                resolve({ error: 'quickUnavailable' });
            }, this.timeoutMs);
            this.pending.set(id, { resolve, timer });
            this.connection().write(`${JSON.stringify({ id, ...body })}\n`);
        });
    }

    private connection(): net.Socket {
        if (this.socket !== null) {
            return this.socket;
        }
        const socket = net.createConnection(this.socketPath);
        this.socket = socket;
        this.buffer = '';
        socket.setEncoding('utf8');
        socket.on('data', (chunk: string) => this.receive(chunk));
        socket.on('error', () => {});
        socket.on('close', () => {
            if (this.socket === socket) {
                this.socket = null;
                this.failPending();
            }
        });
        return socket;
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
            this.listeners.forEach((listener) => listener());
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
