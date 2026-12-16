export type VisibilityTarget = {
    readonly visibilityState: string;
    addEventListener(type: 'visibilitychange', listener: () => void): void;
    removeEventListener(type: 'visibilitychange', listener: () => void): void;
};

export const AWAY_AFTER_MS = 60_000;

/** Calls `onAway(true)` once the page has been hidden for `delayMs`, and `onAway(false)` the moment it shows again. Returns the stop function. */
export function watchPageAway(target: VisibilityTarget, onAway: (away: boolean) => void, delayMs = AWAY_AFTER_MS, timers: Pick<typeof globalThis, 'setTimeout' | 'clearTimeout'> = globalThis): () => void {
    let timer: ReturnType<typeof setTimeout> | null = null;
    const stopTimer = (): void => {
        if (timer !== null) {
            timers.clearTimeout(timer);
            timer = null;
        }
    };
    const check = (): void => {
        stopTimer();

        if (target.visibilityState === 'hidden') {
            // A zero delay is away at once: no timer runs while the page is frozen.
            if (delayMs <= 0) {
                onAway(true);
            } else {
                timer = timers.setTimeout(() => onAway(true), delayMs);
            }
        } else {
            onAway(false);
        }
    };

    target.addEventListener('visibilitychange', check);
    check();

    return () => {
        stopTimer();
        target.removeEventListener('visibilitychange', check);
    };
}

/**
 * Keeps a page on the thread's viewing channel while it is shown: `join` runs when the page is visible and returns
 * the function that leaves, which runs after the page has been hidden for `delayMs` and when the watch stops.
 */
export function watchViewing(target: VisibilityTarget, join: () => () => void, delayMs = AWAY_AFTER_MS, timers: Pick<typeof globalThis, 'setTimeout' | 'clearTimeout'> = globalThis): () => void {
    let leave: (() => void) | null = null;
    const stopWatching = watchPageAway(
        target,
        (away) => {
            if (away) {
                leave?.();
                leave = null;
            } else if (leave === null) {
                leave = join();
            }
        },
        delayMs,
        timers,
    );

    return () => {
        stopWatching();
        leave?.();
        leave = null;
    };
}
