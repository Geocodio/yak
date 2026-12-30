import { useCallback, useEffect, useRef, useState, type MutableRefObject } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { MAX_RECONNECT_TRIES, backoffDelay, classifyClose, decodeControl, encodeResize, refusalReason, type ShellPlace } from './terminalProtocol';

export type TerminalSessionState = 'idle' | 'connecting' | 'connected' | 'lost' | 'denied' | 'waiting' | 'unavailable';

/** Which step of opening a shell is in flight: the sandbox waking, the socket opening, or the wait for the first bytes. */
export type TerminalPhase = 'sandbox' | 'link' | 'shell';

/** Why Yak queued the sandbox for a slot, as the session endpoint reports it. */
export type TerminalLimit = 'person_share' | 'global_cap' | 'memory_floor' | 'automation_share' | 'review_places';

export type TerminalSession = {
    state: TerminalSessionState;
    phase: TerminalPhase;
    limit: TerminalLimit | null;
    restoring: boolean;
    reason: string | null;
    /** Why the shell is over for good, so it does not open again by itself: the person ended it, or nobody typed for 30 minutes. */
    endedBy: 'exit' | 'idle' | null;
    /** When this shell last sent something to the host. */
    usedAt: MutableRefObject<number>;
    /** Tells the host that the person still wants this shell. */
    keepOpen: () => void;
    connect: () => void;
    send: (data: string) => void;
    resize: (cols: number, rows: number) => void;
    onData: (callback: (chunk: Uint8Array) => void) => () => void;
};

const WAIT_POLL_MS = 2000;
export const WAIT_LIMIT_MS = 120_000;
/** A restore rebuilds the whole sandbox, so the wait may run as long as the restore job. */
export const RESTORE_WAIT_LIMIT_MS = 900_000;

/** Tests may set `window.__yakTerminalBackoff` to stretch or shrink the reconnect delays. */
function reconnectDelay(attempt: number): number {
    const override = (window as unknown as { __yakTerminalBackoff?: number[] }).__yakTerminalBackoff;

    return override ? override[Math.min(attempt, override.length - 1)] : backoffDelay(attempt);
}

/** One terminal shell: asks Yak for a one-time token, opens the bridge socket and reconnects with backoff. */
export function useTerminalSession(place: ShellPlace): TerminalSession {
    const [state, setState] = useState<TerminalSessionState>('idle');
    const [reason, setReason] = useState<string | null>(null);
    const [phase, setPhase] = useState<TerminalPhase>('sandbox');
    const [limit, setLimit] = useState<TerminalLimit | null>(null);
    const [restoring, setRestoring] = useState(false);
    const [endedBy, setEndedBy] = useState<TerminalSession['endedBy']>(null);
    const usedAt = useRef(0);
    const socket = useRef<WebSocket | null>(null);
    const timer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const attempt = useRef(0);
    const generation = useRef(0);
    const listeners = useRef(new Set<(chunk: Uint8Array) => void>());
    const pending = useRef<Uint8Array[]>([]);
    const size = useRef<{ cols: number; rows: number } | null>(null);

    const emit = useCallback((chunk: Uint8Array) => {
        if (listeners.current.size === 0) {
            pending.current.push(chunk);

            return;
        }
        listeners.current.forEach((listener) => listener(chunk));
    }, []);

    const start = useCallback(
        async (waitStartedAt: number | null = null) => {
            const mine = ++generation.current;
            const stale = () => generation.current !== mine;
            setState(waitStartedAt === null ? 'connecting' : 'waiting');
            setReason(null);
            setEndedBy(null);
            setPhase('sandbox');

            const scheduleRetry = (message: string) => {
                setState('lost');
                setReason(message);
                if (attempt.current < MAX_RECONNECT_TRIES) {
                    const delay = reconnectDelay(attempt.current++);
                    timer.current = setTimeout(() => void start(), delay);
                }
            };

            let response: Response;
            try {
                response = await fetch(place.url, {
                    method: 'POST',
                    headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), ...place.headers, ...(place.body && { 'Content-Type': 'application/json' }) },
                    credentials: 'same-origin',
                    body: place.body && JSON.stringify(place.body),
                });
            } catch {
                if (!stale()) {
                    scheduleRetry('Could not reach Yak.');
                }

                return;
            }
            if (stale()) {
                return;
            }

            if (response.status === 202) {
                const startedAt = waitStartedAt ?? Date.now();
                const queued = (await response.json().catch(() => ({}))) as { limit?: TerminalLimit | null; restoring?: boolean };
                if (stale()) {
                    return;
                }
                const isRestoring = queued.restoring === true;
                // The first shell in a copy waits for the setup of its sandbox, which a thread does before somebody asks.
                if (Date.now() - startedAt > (isRestoring || place.kind === 'copy' ? RESTORE_WAIT_LIMIT_MS : WAIT_LIMIT_MS)) {
                    setState('unavailable');
                    setReason(isRestoring ? 'The restore is taking longer than expected. Try again in a moment.' : place.kind === 'copy' ? 'The sandbox of your copy is not ready yet. Try again in a moment.' : 'No sandbox slot became free. Try again in a moment.');

                    return;
                }
                setRestoring(isRestoring);
                setLimit(queued.limit ?? null);
                setState('waiting');
                timer.current = setTimeout(() => void start(startedAt), WAIT_POLL_MS);

                return;
            }

            if (!response.ok) {
                const body = (await response.json().catch(() => ({}))) as { error?: string };
                if (stale()) {
                    return;
                }
                setState(response.status === 403 ? 'denied' : 'unavailable');
                setReason(refusalReason(response.status, body.error ?? null, place.kind));

                return;
            }

            const { url } = (await response.json()) as { url: string };
            if (stale()) {
                return;
            }
            setLimit(null);
            setRestoring(false);
            setPhase('link');

            const ws = new WebSocket(url);
            ws.binaryType = 'arraybuffer';
            socket.current = ws;
            ws.onopen = () => {
                attempt.current = 0;
                usedAt.current = Date.now();
                setPhase('shell');
                if (size.current) {
                    ws.send(encodeResize(size.current.cols, size.current.rows));
                }
            };
            ws.onmessage = (event: MessageEvent) => {
                if (typeof event.data === 'string') {
                    if (decodeControl(event.data).type === 'exit') {
                        setState('lost');
                        setEndedBy('exit');
                        setReason('The shell ended.');
                        attempt.current = MAX_RECONNECT_TRIES;
                    }

                    return;
                }
                setState('connected');
                emit(new Uint8Array(event.data as ArrayBuffer));
            };
            ws.onclose = (event: CloseEvent) => {
                if (socket.current !== ws || stale()) {
                    return;
                }
                socket.current = null;
                const outcome = classifyClose(event.code);
                if (outcome === 'refused') {
                    setState('denied');
                    setReason('The terminal session was refused. Reconnect to try again.');
                } else if (outcome === 'too_many') {
                    setState('unavailable');
                    setReason(place.kind === 'copy' ? 'Too many shells are open in this copy.' : 'Too many shells are open on this thread.');
                } else if (outcome === 'finished') {
                    setState('lost');
                    setEndedBy('exit');
                    setReason('The shell ended.');
                } else if (outcome === 'idle' && place.kind === 'copy') {
                    // Another shell would keep the copy awake for a person who left.
                    setState('lost');
                    setEndedBy('idle');
                } else {
                    scheduleRetry('The connection dropped.');
                }
            };
        },
        [emit, place],
    );

    const connect = useCallback(() => {
        if (timer.current) {
            clearTimeout(timer.current);
        }
        generation.current++;
        socket.current?.close();
        socket.current = null;
        attempt.current = 0;
        void start();
    }, [start]);

    useEffect(
        () => () => {
            generation.current++;
            if (timer.current) {
                clearTimeout(timer.current);
            }
            socket.current?.close();
            socket.current = null;
        },
        [],
    );

    const send = useCallback((data: string) => {
        if (socket.current?.readyState === WebSocket.OPEN) {
            usedAt.current = Date.now();
            socket.current.send(new TextEncoder().encode(data));
        }
    }, []);

    const resize = useCallback((cols: number, rows: number) => {
        size.current = { cols, rows };
        if (socket.current?.readyState === WebSocket.OPEN) {
            usedAt.current = Date.now();
            socket.current.send(encodeResize(cols, rows));
        }
    }, []);

    const keepOpen = useCallback(() => {
        if (socket.current?.readyState === WebSocket.OPEN) {
            usedAt.current = Date.now();
            socket.current.send(JSON.stringify({ type: 'ping' }));
        }
    }, []);

    const onData = useCallback((callback: (chunk: Uint8Array) => void) => {
        listeners.current.add(callback);
        pending.current.splice(0).forEach(callback);

        return () => {
            listeners.current.delete(callback);
        };
    }, []);

    return { state, phase, limit, restoring, reason, endedBy, usedAt, keepOpen, connect, send, resize, onData };
}
