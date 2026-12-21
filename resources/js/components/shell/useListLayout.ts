import { useLayoutEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { drawWithTransition } from '@/components/shell/listMotion';
import { DEFAULT_COLLAPSED, arrivedRows, movesRows, toggleCollapsed } from '@/components/shell/threadStates';
import { csrfToken } from '@/lib/csrfToken';
import { update as updatePreferences } from '@/routes/settings/thread-list';
import type { ThreadListData, ThreadListGrouping } from '@/types/shell';

/** Stores the grouping or the folded groups on the account, so every device opens the list the same way. */
function savePreferences(body: { grouping?: ThreadListGrouping; collapsed?: string[] }): void {
    void fetch(updatePreferences.url(), {
        method: 'PATCH',
        credentials: 'same-origin',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
        body: JSON.stringify(body),
    }).catch(() => {
        // Offline: the choice holds for this page view, and the next one tries again.
    });
}

/**
 * The grouping and the folded groups of the list: the account's until the person changes them here, then theirs at
 * once while the save goes out. A saved view shows its own grouping without changing the account's.
 */
export function useListPreferences(data: ThreadListData | null) {
    const [pickedGrouping, setPickedGrouping] = useState<ThreadListGrouping | null>(null);
    const [pickedCollapsed, setPickedCollapsed] = useState<string[] | null>(null);
    const grouping = pickedGrouping ?? data?.grouping ?? 'state';
    const collapsed = pickedCollapsed ?? data?.collapsedGroups ?? DEFAULT_COLLAPSED;

    return {
        /** False for an older server, which groups by date only. */
        hasStates: data?.grouping !== undefined,
        grouping,
        collapsed,
        pickGrouping: (next: ThreadListGrouping) => {
            setPickedGrouping(next);
            savePreferences({ grouping: next });
        },
        showGrouping: setPickedGrouping,
        toggleGroup: (key: string) => {
            const next = toggleCollapsed(collapsed, key);
            setPickedCollapsed(next);
            savePreferences({ collapsed: next });
        },
    };
}

/** Rows that just came onto the list and have not been drawn yet; see `useArrival`. */
const arriving = new Set<string>();

/** True once for a row a refresh just brought onto the list, so it draws its arrival; the next mount draws it plainly. */
export function useArrival(id: string): [boolean, () => void] {
    const [isArriving, setIsArriving] = useState(() => arriving.has(id));

    useLayoutEffect(() => {
        arriving.delete(id);
    }, [id]);

    return [isArriving, () => setIsArriving(false)];
}

/**
 * The list as drawn. A refresh that moves a row to another group slides it there with a view transition, each row
 * carrying its own `view-transition-name`; a refresh that adds a row opens its place the same way while the row fades
 * in. Without support, with reduced motion or in a hidden tab, the rows swap at once. `listGeneration` grows with each answer for a
 * newly picked tab or filter: that answer is a new list, not rows arriving.
 */
export function useListMotion(data: ThreadListData | null, grouping: ThreadListGrouping, listGeneration = 0): ThreadListData | null {
    const [shown, setShown] = useState(data);
    const shownGeneration = useRef(listGeneration);

    // The rows have read their arrival by now (child layout effects run first); a row drawn later, such as one in a
    // group unfolded afterwards, shows plainly.
    useLayoutEffect(() => {
        arriving.clear();
    }, [shown]);

    // Before paint, so a refresh that moves nothing never shows the old rows for a frame.
    useLayoutEffect(() => {
        if (data === shown) {
            return;
        }
        const isSameList = shownGeneration.current === listGeneration;
        shownGeneration.current = listGeneration;
        const arrived = isSameList ? arrivedRows(shown, data) : [];
        arriving.clear();
        arrived.forEach((id) => arriving.add(id));
        if (arrived.length > 0 || movesRows(shown, data, grouping)) {
            const prefersReducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
            drawWithTransition(document, prefersReducedMotion, () => flushSync(() => setShown(data)));
        } else {
            setShown(data);
        }
        // Only a new answer from the server is a change to draw.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data]);

    return data === null || shown === null ? data : shown;
}
