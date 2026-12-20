import type { ListRow } from './listRows.ts';

export type RowGroupKey = 'attention' | 'yours' | 'team' | 'built-in';

export type RowGroup = { key: RowGroupKey; title: string; rows: ListRow[] };

const TITLES: Record<RowGroupKey, string> = { attention: 'Needs attention', yours: 'Yours', team: 'Your team', 'built-in': 'Built in' };

/**
 * A row needs attention when its last run failed, it is paused, or something on the page waits for the viewer on it.
 * Those rows leave their own group so a built-in job that breaks is not buried under the quiet ones.
 */
export function groupRows(rows: ListRow[], waitingIds: string[] = []): RowGroup[] {
    const groups: Record<RowGroupKey, ListRow[]> = { attention: [], yours: [], team: [], 'built-in': [] };

    for (const row of rows) {
        const needsAttention = row.status === 'failing' || row.status === 'paused' || (row.id !== null && waitingIds.includes(row.id));
        groups[needsAttention ? 'attention' : row.isBuiltIn ? 'built-in' : row.isMine ? 'yours' : 'team'].push(row);
    }

    return (Object.keys(groups) as RowGroupKey[]).filter((key) => groups[key].length > 0).map((key) => ({ key, title: TITLES[key], rows: groups[key] }));
}
