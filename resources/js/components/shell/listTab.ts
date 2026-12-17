import type { ThreadListFilter } from '@/types/shell';

const TABS: ThreadListFilter[] = ['mine', 'yak', 'everyone', 'closed'];

/** A known tab, or null. The removed Review tab opens Mine, where Review for you took its place. */
export function asListTab(value: unknown): ThreadListFilter | null {
    if (value === 'review') {
        return 'mine';
    }

    return typeof value === 'string' && (TABS as string[]).includes(value) ? (value as ThreadListFilter) : null;
}

/**
 * The tab to switch to when a different thread opens, and the tab to offer a way back to. Null when the list stays
 * as it is: no thread is open, it is the thread already followed, or the person already looks at the right tab.
 */
export function followOpenThread(input: { openThreadId: string | null; followedThreadId: string | null; listTab: unknown; currentTab: ThreadListFilter }): { tab: ThreadListFilter; returnTo: ThreadListFilter } | null {
    const tab = asListTab(input.listTab);
    if (input.openThreadId === null || input.openThreadId === input.followedThreadId || tab === null || tab === input.currentTab) {
        return null;
    }

    return { tab, returnTo: input.currentTab };
}

export const TAB_LABELS: Record<ThreadListFilter, string> = { mine: 'Mine', yak: 'Yak', everyone: 'Everyone', closed: 'Closed' };
