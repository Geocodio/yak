import type { ReviewStatusKey } from '../reviewStatus.ts';

/** A review that has not started, or that nobody waits for any more, has nothing to look at. */
const QUIET_REVIEWS: ReviewStatusKey[] = ['not_reviewed', 'off', 'skipped', 'merged', 'closed'];

type HeaderState = {
    /** The view that is open; it keeps its tab, also when it was opened from the menu. */
    openId: string | null;
    changedFiles: number;
    /** Where the review of each pull request stands. */
    reviews: ReviewStatusKey[];
};

/** The views with a tab in the thread's header: Preview and Terminal always, Files and Review once there is something in them. The others open from the menu. */
export function headerViews<T extends { id: string }>(views: T[], { openId, changedFiles, reviews }: HeaderState): { tabs: T[]; others: T[] } {
    const isFilled: Record<string, boolean> = {
        preview: true,
        files: changedFiles > 0,
        terminal: true,
        review: reviews.some((key) => !QUIET_REVIEWS.includes(key)),
    };
    const hasTab = ({ id }: T): boolean => id === openId || isFilled[id] === true;

    return { tabs: views.filter(hasTab), others: views.filter((view) => !hasTab(view)) };
}
