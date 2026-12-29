import { threadLine, type ThreadLine, type ThreadLineRow } from '../components/shell/threadLine.ts';
import { stateOf } from '../components/shell/threadStates.ts';
import type { ViewerState } from '../types/shell.ts';

/**
 * The state and the words of a thread among the search results. They are those of the sidebar, but a result stands under
 * no group title, so its words must also say that a thread ended, works or is snoozed.
 */
export function resultLine(row: ThreadLineRow): { state: ViewerState; text: string; tone: ThreadLine['tone'] } {
    const state = stateOf(row);
    const line = threadLine(row, false);

    if (line === null) {
        if (row.status !== 'closed') {
            return { state, text: 'Merged, still open', tone: null };
        }

        return row.pullRequests.some((pullRequest) => pullRequest.state === 'merged') ? { state: 'merged', text: 'Merged and closed', tone: null } : { state, text: 'Closed', tone: null };
    }
    if (row.snoozedUntil !== undefined) {
        return { state, text: `Snoozed until ${line.text.replace('Until ', '')}`, tone: null };
    }
    // A step alone, such as "Write the export", does not say that Yak works on it now.
    const isStep = state === 'working' && row.step !== null && row.step.startsWith(line.text);

    return { state, text: isStep ? `Working: ${line.text}` : line.text, tone: line.tone };
}
