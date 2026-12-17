/**
 * The thread to open after one leaves the list: the row below it, else the row above it, as the sidebar shows them.
 * A thread the list does not show gives way to the list's first row. Null when no other thread is listed.
 */
export function nextThreadAfter(listedIds: readonly string[], leavingId: string): string | null {
    const ids = [...new Set(listedIds)];
    const index = ids.indexOf(leavingId);

    if (index === -1) {
        return ids[0] ?? null;
    }

    return ids[index + 1] ?? ids[index - 1] ?? null;
}

/** The ids of the thread rows the sidebar shows, top to bottom: the main threads, not their sub-threads. */
export function listedThreadIds(root: ParentNode = document): string[] {
    const panel = [...root.querySelectorAll<HTMLElement>('[data-testid="thread-list-panel"]')].find((element) => element.offsetHeight > 0);

    if (panel === undefined) {
        return [];
    }

    return [...panel.querySelectorAll<HTMLElement>('[data-thread-row]')].filter((row) => row.offsetHeight > 0).map((row) => row.dataset.threadRow ?? '').filter((id) => id !== '');
}
