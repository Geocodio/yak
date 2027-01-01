import { useLayoutEffect, useRef, useState, type RefObject } from 'react';
import { placesBefore, playListMotion, type ListPlaces } from '@/components/shell/listMotion';
import { stateOfView } from '@/components/shell/savedViews';
import { DEFAULT_COLLAPSED, readArrangement, toggleCollapsed, type ThreadArrangement } from '@/components/shell/threadStates';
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

/**
 * The list as drawn. A refresh that changes the place of a row, or brings or takes one, moves the whole list as one; see
 * `playListMotion`. `listGeneration` grows with each answer for a newly picked tab or filter: that answer is a new list,
 * not rows that move, so it shows at once. Call `willFold` right before a change of `collapsed`, and the rows below the
 * group slide along with it.
 */
export function useListMotion(list: RefObject<HTMLElement | null>, data: ThreadListData | null, listGeneration: number, collapsed: string[]): { data: ThreadListData | null; willFold: () => void } {
    const [shown, setShown] = useState(data);
    const shownGeneration = useRef(listGeneration);
    const before = useRef<ListPlaces | null>(null);
    const isFold = useRef(false);
    // Each answer of the server brings a new array, which is not a fold.
    const foldedGroups = collapsed.join();

    // Before paint, so a refresh never shows the old rows for a frame.
    useLayoutEffect(() => {
        if (data === shown) {
            return;
        }
        before.current = shown !== null && shownGeneration.current === listGeneration ? placesBefore(list.current) : null;
        isFold.current = false;
        shownGeneration.current = listGeneration;
        setShown(data);
        // Only a new answer from the server is a change to draw.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [data]);

    useLayoutEffect(() => {
        if (before.current !== null && list.current !== null) {
            playListMotion(list.current, before.current, isFold.current);
        }
        before.current = null;
        isFold.current = false;
    }, [list, shown, foldedGroups]);

    return {
        data: data === null || shown === null ? data : shown,
        willFold: () => {
            before.current = placesBefore(list.current);
            isFold.current = true;
        },
    };
}
