const delaysInSeconds = [2, 4, 8, 16, 30];
const steadyDelayInSeconds = 60;
const crashWindowInMilliseconds = 30_000;
const abortedErrorCode = -3;

/** Seconds to wait before try number `attempt` (counted from 0): 2, 4, 8, 16, 30, then 60 for every later one. */
export function nextRetryDelaySeconds(attempt: number): number {
    return delaysInSeconds[attempt] ?? steadyDelayInSeconds;
}

/** Only a failed load of a page that never loaded shows the notice; ERR_ABORTED is a navigation that was replaced. */
export function decideLoadFailure(errorCode: number, hasLoadedBefore: boolean): 'ignore' | 'showNotice' {
    return errorCode === abortedErrorCode || hasLoadedBefore ? 'ignore' : 'showNotice';
}

/** A tab reloads once per thirty seconds; a second crash inside the window shows "Crashed". */
export function decideCrash(lastReloadAt: number | null, now: number): 'reload' | 'showCrashed' {
    return lastReloadAt === null || now - lastReloadAt > crashWindowInMilliseconds ? 'reload' : 'showCrashed';
}
