import { rowsUnder } from './threadRowState.ts';
import type { ThreadListData, ThreadListRow } from '@/types/shell';

const LISTS = ['starred', 'needsYou', 'needsOwner', 'threads', 'snoozed', 'errorFixes'] as const;

function idsOf(rows: ThreadListRow[], into: Set<string>): Set<string> {
    for (const row of rows) {
        into.add(row.id);
        idsOf(row.children ?? [], into);
        idsOf(row.builds ?? [], into);
    }

    return into;
}

/** The row of a thread or sub-thread, wherever the list has it. */
export function findRow(data: ThreadListData | null, threadId: string | null): ThreadListRow | null {
    const rows = data === null ? [] : [...LISTS, 'merged' as const].flatMap((list) => data[list] ?? []).flatMap((row) => [row, ...rowsUnder(row)]);

    return rows.find((row) => row.id === threadId) ?? null;
}

function keepInList(previous: ThreadListRow[], next: ThreadListRow[], held: ReadonlySet<string>, inNext: ReadonlySet<string>): ThreadListRow[] {
    const previousById = new Map(previous.map((row) => [row.id, row]));
    const merged = next.map((row) => {
        const before = previousById.get(row.id);

        if (before === undefined) {
            return row;
        }

        return {
            ...row,
            ...((before.children ?? []).length > 0 && { children: keepInList(before.children, row.children ?? [], held, inNext) }),
            ...(before.builds !== undefined && { builds: keepInList(before.builds, row.builds ?? [], held, inNext) }),
        };
    });

    previous.forEach((row, index) => {
        if (held.has(row.id) && !inNext.has(row.id)) {
            merged.splice(Math.min(index, merged.length), 0, row);
        }
    });

    return merged;
}

/**
 * A new answer of the thread list, with the held rows of the answer before put back where they were. A thread is held
 * while it closes from its own page, so its row stays until the close animation has folded it away. A held row that the
 * new answer still has, anywhere, is left as the answer has it.
 */
export function keepHeldRows(previous: ThreadListData | null, next: ThreadListData, held: ReadonlySet<string>): ThreadListData {
    if (previous === null || held.size === 0) {
        return next;
    }

    const inNext = new Set<string>();
    LISTS.forEach((list) => idsOf(next[list] ?? [], inNext));
    const result = { ...next };
    LISTS.forEach((list) => {
        // Every list keeps its own kind of row: a held row goes back into the list it came from.
        Object.assign(result, { [list]: keepInList(previous[list] ?? [], next[list] ?? [], held, inNext) });
    });

    return result;
}

function withoutInList(rows: ThreadListRow[], hidden: ReadonlySet<string>): ThreadListRow[] {
    return rows.filter((row) => !hidden.has(row.id)).map((row) => ({
        ...row,
        ...((row.children ?? []).length > 0 && { children: withoutInList(row.children, hidden) }),
        ...(row.builds !== undefined && { builds: withoutInList(row.builds, hidden) }),
    }));
}

/**
 * The thread list without the rows of threads the person just left as they end, such as a thread whose merge closes
 * it: the close runs in the background, and the row goes at once instead of when the sandbox has stopped.
 */
export function withoutHiddenRows(data: ThreadListData, hidden: ReadonlySet<string>): ThreadListData {
    if (hidden.size === 0) {
        return data;
    }

    const result = { ...data };
    LISTS.forEach((list) => {
        Object.assign(result, { [list]: withoutInList(data[list] ?? [], hidden) });
    });

    return result;
}
