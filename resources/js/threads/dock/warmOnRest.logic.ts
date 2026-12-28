export const REST_MILLISECONDS = 150;
export const WARM_INTERVAL_MILLISECONDS = 60_000;

/** True when a thread was not warmed inside the last minute. */
export function isWarmDue(lastWarmedAt: number | undefined, now: number): boolean {
    return lastWarmedAt === undefined || now - lastWarmedAt >= WARM_INTERVAL_MILLISECONDS;
}

/** Whether resting on the tab of a view wakes the sandbox early, because the first open of Preview waits for it. A thread without a repository has no app to start, so it stays asleep. */
export function warmsOnRest(panelId: string, isWithoutRepository: boolean): boolean {
    return panelId === 'preview' && !isWithoutRepository;
}
