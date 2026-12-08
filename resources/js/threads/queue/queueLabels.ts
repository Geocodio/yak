import type { ThreadQueue } from '../../types/threads.ts';

/** How long a request waited: whole minutes, then hours and minutes. */
export function waitedLabel(seconds: number): string {
    const minutes = Math.floor(seconds / 60);

    if (minutes < 1) {
        return 'under a minute';
    }

    if (minutes < 60) {
        return `${minutes}m`;
    }

    const remainder = minutes % 60;

    return remainder === 0 ? `${Math.floor(minutes / 60)}h` : `${Math.floor(minutes / 60)}h ${remainder}m`;
}

/** The waited part of the handover line, after "Now working for Jonas". */
export function waitedSentence(seconds: number): string {
    return seconds < 60 ? 'waited under a minute' : `waited ${waitedLabel(seconds)} in the queue`;
}

/** The paused row's reason. Without shared work a stop names no one. */
export function pauseLine(pause: NonNullable<ThreadQueue['pause']>, isShared: boolean): string {
    return pause.reason === 'stopped' && !isShared ? 'Paused' : pause.label;
}

export function requestsWaiting(count: number): string {
    return count === 1 ? '1 request waiting' : `${count} requests waiting`;
}
