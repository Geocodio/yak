import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { GroupLevel } from '@/components/viewMenu/groupedRows';
import { detailsSubmenu, groupSubmenu, type MenuSubmenu } from '@/components/viewMenu/menuSpec';
import { update } from '@/routes/settings/lists';
import type { ListArrangement } from '@/types/lists';

type Column = { key: string; label: string };

/**
 * How the person arranged a list page. A change shows in the menu at once and is saved on the account; the server then
 * sends the rows in the new order, so `levels` follows what is saved. `saved` is null in the phone app's web view, which
 * shows the list as it is and gets no menu entries for it.
 */
export function useListArrangement<Row>({ list, saved, groupings, columns }: { list: 'thread-log' | 'pr-reviews' | 'deployments' | 'repositories'; saved: ListArrangement | null; groupings: (GroupLevel<Row> & { key: string; label: string })[]; columns: Column[] }) {
    const [picked, setPicked] = useState<ListArrangement | null>(null);
    const [saveCount, setSaveCount] = useState(0);
    const arrangement = picked ?? saved ?? { group: null, subgroup: null, hidden: [] };
    const arrange = (patch: Partial<ListArrangement>) => {
        const next = { ...arrangement, ...patch };
        setPicked(next);
        router.patch(update.url(list), next, {
            preserveState: true,
            preserveScroll: true,
            onFinish: () => {
                setPicked((current) => (current === next ? null : current));
                setSaveCount((count) => count + 1);
            },
        });
    };
    const isShown = (column: string) => !arrangement.hidden.includes(column);
    const shownColumns = columns.filter(({ key }) => isShown(key));
    const levelKeys = [saved?.group, saved?.subgroup].filter((key): key is string => key != null);

    return {
        isShown,
        shownColumns,
        /** Changes with every save, for the `key` of an infinite scroll: the answer is page 1 again, also when nothing changed. */
        groupKey: JSON.stringify([saved, saveCount]),
        levels: levelKeys.flatMap((key) => groupings.find((grouping) => grouping.key === key) ?? []),
        groupEntries: saved === null ? [] : [groupSubmenu({ options: groupings, group: arrangement.group, subgroup: arrangement.subgroup, onChange: arrange })],
        columnEntries: (saved === null
            ? []
            : [detailsSubmenu({ label: 'Columns', options: columns, shown: shownColumns.map(({ key }) => key), onChange: (shown) => arrange({ hidden: columns.map(({ key }) => key).filter((key) => !shown.includes(key)) }) })]) satisfies MenuSubmenu[],
    };
}
