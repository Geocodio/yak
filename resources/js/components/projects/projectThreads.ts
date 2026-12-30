import { sortByState, stateOf } from '../shell/threadStates.ts';
import type { ThreadListData, ThreadListRow, ViewerState } from '@/types/shell';

const WAITS: ViewerState[] = ['needs_you', 'review_for_you', 'ready_to_merge', 'your_turn'];

/** Whether the next step of a thread is the viewer's. Mirrors `SidebarProjectsData::waitsForViewer()`, so the page and the sidebar count the same. */
export const waitsForYou = (row: ThreadListRow): boolean => WAITS.includes(stateOf(row)) && row.isDusty !== true;

/** The open threads of a project: those that wait for the person first, by how much they need them. */
export function splitThreads<Row extends ThreadListRow>(rows: Row[]): { waiting: Row[]; others: Row[] } {
    return { waiting: sortByState(rows.filter(waitsForYou)) as Row[], others: sortByState(rows.filter((row) => !waitsForYou(row))) as Row[] };
}

/** The threads of the person that are in no project, for "Bring in a thread". Finished and claimable ones stay out. */
export function threadsToBringIn(list: ThreadListData | null, viewerStarterKey: string | null): ThreadListRow[] {
    const seen = new Set<string>();

    return [...(list?.starred ?? []), ...(list?.needsYou ?? []), ...(list?.threads ?? [])].filter(
        (row) => row.project === undefined && row.status !== 'closed' && (!row.isPrivate || row.starter.key === viewerStarterKey) && !seen.has(row.id) && seen.add(row.id) !== undefined,
    );
}

/** "Today", or the date: a project shows days, not minutes. */
export function dayOf(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    return date.toDateString() === now.toDateString() ? 'Today' : date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', ...(date.getFullYear() !== now.getFullYear() && { year: 'numeric' }) });
}

/** What a new thread gets, in words: "The new thread gets 4 files, the instructions and 2 decisions." */
export function startHint(fileCount: number, hasInstructions: boolean, decisionCount: number): string {
    const parts = [fileCount > 0 && `${fileCount} ${fileCount === 1 ? 'file' : 'files'}`, hasInstructions && 'the instructions', decisionCount > 0 && `${decisionCount} ${decisionCount === 1 ? 'decision' : 'decisions'}`].filter((part) => part !== false);

    return parts.length === 0 ? 'A new thread in this project.' : `The new thread gets ${parts.length === 1 ? parts[0] : `${parts.slice(0, -1).join(', ')} and ${parts[parts.length - 1]}`}.`;
}
