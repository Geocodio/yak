import { useLayoutEffect, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { drawWithTransition } from '@/components/shell/listMotion';
import { stateOfView } from '@/components/shell/savedViews';
import { DEFAULT_COLLAPSED, arrivedRows, movesRows, readArrangement, toggleCollapsed, type ThreadArrangement } from '@/components/shell/threadStates';
import { csrfToken } from '@/lib/csrfToken';
import { update as updatePreferences } from '@/routes/settings/thread-list';
import type { ThreadListData, ThreadListView } from '@/types/shell';

/** Stores the arrangement or the folded groups on the account, so every device opens the list the same way. */
function savePreferences(body: Partial<ThreadArrangement> & { collapsed?: string[] }): void {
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
 * The arrangement and the folded groups of the list: the account's until the person changes them here, then theirs at
 * once while the save goes out. A saved view shows its own arrangement. A change while it shows belongs to that view and
 * waits for the person to update it; the account's stays as it was.
 */
export function useListPreferences(data: ThreadListData | null, view: ThreadListView | null) {
    const [picked, setPicked] = useState<Partial<ThreadArrangement>>({});
    const [pickedInView, setPickedInView] = useState<{ viewId: number; patch: Partial<ThreadArrangement> } | null>(null);
    const [pickedCollapsed, setPickedCollapsed] = useState<string[] | null>(null);
    const own: ThreadArrangement = { ...readArrangement({ ...data?.arrangement, grouping: data?.grouping }), ...picked };
    const inView = pickedInView !== null && pickedInView.viewId === view?.id ? pickedInView.patch : {};
    const arrangement: ThreadArrangement = view === null ? own : { ...stateOfView(view, own).arrangement, ...inView };
    const collapsed = pickedCollapsed ?? data?.collapsedGroups ?? DEFAULT_COLLAPSED;

    return {
        /** False for an older server, which groups by date only. */
        hasStates: data?.grouping !== undefined,
        own,
        arrangement,
        collapsed,
        arrange: (patch: Partial<ThreadArrangement>) => {
            if (view === null) {
                setPicked({ ...picked, ...patch });
                savePreferences(patch);
            } else {
                setPickedInView({ viewId: view.id, patch: { ...inView, ...patch } });
            }
        },
        /** Shows the saved view as it is saved, without the changes made on top of it. */
        resetView: () => setPickedInView(null),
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
export function useListMotion(data: ThreadListData | null, arrangement: ThreadArrangement, listGeneration = 0): ThreadListData | null {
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
        if (arrived.length > 0 || movesRows(shown, data, arrangement)) {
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
