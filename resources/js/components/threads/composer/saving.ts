import type { ThreadDiffSummary } from '@/types/thread-changes';

const SLOW_AFTER_SECONDS = 60;

/** Whether saving takes longer than it should, and for how long it has waited: "4m", or "1h 04m". */
export function savingWait(since: string, now: number): { isSlow: boolean; waited: string } {
    const seconds = Math.max(0, Math.floor((now - Date.parse(since)) / 1000));
    const minutes = Math.floor(seconds / 60);

    return { isSlow: seconds >= SLOW_AFTER_SECONDS, waited: minutes < 60 ? `${minutes}m` : `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}m` };
}

/** When the turn ended whose files the stored diff does not have yet; null when the diff is newer, even if the push still waits. */
export function missingFilesSince(savingSince: string | null, diff: Pick<ThreadDiffSummary, 'capturedAt'> | null): string | null {
    return savingSince !== null && (diff === null || Date.parse(diff.capturedAt) < Date.parse(savingSince)) ? savingSince : null;
}
