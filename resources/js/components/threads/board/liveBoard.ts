import { childDisplayState } from '@/threads/panels/agents/agentsState';
import type { BoardRow, ThreadBoard } from '@/types/redesign';
import type { ThreadEventState } from '@/types/thread-events';

/** The rows as they were loaded, with the step a working sub-thread reported since. Another state comes with the next read of the board. */
function withLiveSteps(rows: BoardRow[], children: ThreadEventState['children']): BoardRow[] {
    return rows.map((row) => {
        const live = row.threadId === null ? undefined : children[row.threadId]?.data;

        if (live === undefined || childDisplayState(live.state, live.kind) !== 'working' || !['starting', 'working'].includes(row.state)) {
            return row;
        }

        return { ...row, state: 'working', stateText: live.step ?? (row.state === 'working' ? row.stateText : 'Working') };
    });
}

/** The board every part of the page shows, so the card, the header and the side panel say the same at the same moment. */
export function withLiveRows(board: ThreadBoard | null, children: ThreadEventState['children']): ThreadBoard | null {
    return board === null ? null : { ...board, rows: withLiveSteps(board.rows, children) };
}
