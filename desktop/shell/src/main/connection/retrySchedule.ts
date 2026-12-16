const delaysInSeconds = [2, 4, 8, 16, 30];
const steadyDelayInSeconds = 60;
const crashWindowInMilliseconds = 30_000;
const abortedErrorCode = -3;

/** Seconds to wait before try number `attempt` (counted from 0): 2, 4, 8, 16, 30, then 60 for every later one. */
export function nextRetryDelaySeconds(attempt: number): number {
    return delaysInSeconds[attempt] ?? steadyDelayInSeconds;
}

/** Every failed main-frame load shows the notice, because a failed full load never keeps the old page; ERR_ABORTED is a navigation that was replaced. */
export function decideLoadFailure(errorCode: number): 'ignore' | 'showNotice' {
    return errorCode === abortedErrorCode ? 'ignore' : 'showNotice';
}

/** A tab reloads once per thirty seconds; a second crash inside the window shows "Crashed". */
export function decideCrash(lastReloadAt: number | null, now: number): 'reload' | 'showCrashed' {
    return lastReloadAt === null || now - lastReloadAt > crashWindowInMilliseconds ? 'reload' : 'showCrashed';
}
