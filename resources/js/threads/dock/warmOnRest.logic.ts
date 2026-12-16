export const REST_MILLISECONDS = 150;
export const WARM_INTERVAL_MILLISECONDS = 60_000;

/** Panels whose first open pays for a sleeping sandbox, so resting the pointer on their button wakes it early. */
export const WARMING_PANELS = ['preview', 'terminal'];

/** True when a thread was not warmed inside the last minute. */
export function isWarmDue(lastWarmedAt: number | undefined, now: number): boolean {
    return lastWarmedAt === undefined || now - lastWarmedAt >= WARM_INTERVAL_MILLISECONDS;
}

/** True when resting on a panel's button should warm the preview: a thread without a repository has no app to start, so it stays asleep. */
export function warmsOnRest(panelId: string, isWithoutRepository: boolean): boolean {
    return WARMING_PANELS.includes(panelId) && !isWithoutRepository;
}
