/** Close codes the terminal bridge sends; see broker/PROTOCOL.md section 9. */
export const CLOSE_NORMAL = 1000;
export const CLOSE_FRAME_TOO_LARGE = 1009;
export const CLOSE_REFUSED = 4403;
export const CLOSE_IDLE = 4408;
export const CLOSE_TOO_MANY = 4429;

/** The bridge closes a shell that sends nothing for 30 minutes; this long before, the page says so. */
export const IDLE_WARNING_MS = 25 * 60_000;

/** Where a shell opens: the address that gives the one-time token, and what goes with the request. */
export type ShellPlace = { kind: 'copy' | 'thread'; url: string; headers?: Record<string, string>; body?: Record<string, unknown> };

export const RECONNECT_DELAYS_MS = [1000, 2000, 4000, 8000];
export const MAX_RECONNECT_TRIES = 5;

/** Delay before reconnect try `attempt` (0-based); the fifth try reuses the longest delay. */
export function backoffDelay(attempt: number): number {
    return RECONNECT_DELAYS_MS[Math.min(attempt, RECONNECT_DELAYS_MS.length - 1)];
}

export type CloseOutcome = 'finished' | 'idle' | 'refused' | 'too_many' | 'retry';

/** Decides what a socket close means: ended on purpose, unused for too long, refused for good, or worth a reconnect. */
export function classifyClose(code: number): CloseOutcome {
    if (code === CLOSE_NORMAL) {
        return 'finished';
    }
    if (code === CLOSE_REFUSED || code === CLOSE_FRAME_TOO_LARGE) {
        return 'refused';
    }
    if (code === CLOSE_TOO_MANY) {
        return 'too_many';
    }
    if (code === CLOSE_IDLE) {
        return 'idle';
    }

    return 'retry';
}

export function encodeResize(cols: number, rows: number): string {
    const clamp = (value: number) => Math.min(500, Math.max(1, Math.round(value)));

    return JSON.stringify({ type: 'resize', cols: clamp(cols), rows: clamp(rows) });
}

export type ControlMessage = { type: 'exit'; code: number } | { type: 'unknown' };

/** Parses a text frame from the bridge; anything unrecognised is `unknown`. */
export function decodeControl(text: string): ControlMessage {
    try {
        const body = JSON.parse(text) as { type?: unknown; code?: unknown };
        if (body.type === 'exit') {
            return { type: 'exit', code: typeof body.code === 'number' ? body.code : 0 };
        }
    } catch {
        // Not JSON; treated as unknown.
    }

    return { type: 'unknown' };
}

/** User-facing text for the endpoint's HTTP status and error code. */
export function refusalReason(status: number, error: string | null, kind: ShellPlace['kind'] = 'thread'): string {
    switch (error) {
        case 'thread_closed':
            return 'This thread is closed.';
        case 'thread_owned_by_device':
            return 'This thread is running on a computer.';
        case 'sandbox_destroyed':
            return 'The sandbox was destroyed.';
        case 'no_sandbox':
            return kind === 'copy' ? 'This copy has no sandbox. Start it again under App.' : 'This thread has no sandbox yet.';
        case 'server_unreachable':
            return 'The server of this sandbox does not answer. Try again in a minute.';
        case 'push_right_held':
            return 'Yak could not lock the push right of this private thread, so no shell opened. Try again in a minute.';
        case 'copy_removed':
            return 'Your copy was removed. Start a new one under App.';
        case 'copy_closed':
            return 'This pull request is closed, so its copies are gone.';
        case 'copy_refused':
            return 'Yak does not run the code of this pull request.';
    }

    return status === 404 ? (kind === 'copy' ? 'You cannot open this copy any more.' : 'This thread could not be found.') : 'The terminal session was refused.';
}
