import type { BoardMessage, BoardRow, BoardRowState, PublicTextCheck, Step, ThreadBoard } from '@/types/redesign';

/** The colours of the board; each one always stands next to an icon or words. */
export type BoardTone = 'idle' | 'info' | 'accent' | 'ok' | 'fail' | 'merged';

const TONES: Record<BoardRowState, BoardTone> = {
    planned: 'idle',
    starting: 'info',
    waiting: 'idle',
    working: 'info',
    needs_you: 'accent',
    checks: 'info',
    ready: 'ok',
    merged: 'merged',
    done: 'ok',
    closed: 'idle',
    stopped: 'idle',
    failed: 'fail',
};

const LIVE_STATES: BoardRowState[] = ['starting', 'waiting', 'working', 'needs_you', 'checks'];

export function toneOf(state: BoardRowState): BoardTone {
    return TONES[state];
}

/** Whether the time of the row still runs. A row with findings left open waits for a person, but its own work has ended. */
export function isLive(row: Pick<BoardRow, 'state' | 'stateText'>): boolean {
    return LIVE_STATES.includes(row.state) && !hasFindingsOpen(row);
}

const plural = (count: number, one: string, many: string = `${one}s`): string => `${count} ${count === 1 ? one : many}`;

/** In merge order; rows without a place keep the order they came in, after the others. */
export function inMergeOrder(rows: BoardRow[]): BoardRow[] {
    return rows
        .map((row, index) => ({ row, index }))
        .sort((a, b) => (a.row.position ?? Infinity) - (b.row.position ?? Infinity) || a.index - b.index)
        .map(({ row }) => row);
}

/** What the header says: the plan before the start, then how far the work is. */
export function boardTitle(board: Pick<ThreadBoard, 'isWaitingForStart' | 'isPlan' | 'rows'>): string {
    const { rows } = board;
    const count = (states: BoardRowState[]): number => rows.filter((row) => states.includes(row.state)).length;
    const hasPullRequests = board.isPlan || rows.some((row) => row.pullRequest !== null);

    if (board.isWaitingForStart) {
        return `Plan: ${plural(rows.length, 'pull request')}`;
    }

    const merged = count(['merged']);
    const finished = count(['ready', 'merged', 'done']);

    if (merged === rows.length) {
        return rows.length === 1 ? 'Merged' : 'All merged';
    }
    if (merged > 0 && finished === rows.length) {
        return `${merged} of ${rows.length} merged`;
    }
    if (!hasPullRequests) {
        return finished === rows.length ? `${plural(rows.length, 'sub-thread')} done` : `${finished} of ${rows.length} done`;
    }

    return finished === rows.length ? `${plural(rows.length, 'pull request')} ready` : `${finished} of ${rows.length} ready`;
}

const CHECK_WORDS = { passing: 'checks passed', pending: 'checks are running', failing: 'checks failed', no_answer: 'no answer from CI', none: 'no checks' } as const;

/** The quiet line under a name: the work before the start, what happens now, then what it changed. An open row shows the reason of a failure in its own list. */
export function rowLine(row: BoardRow, isOpen = false): string {
    const line = workLine(row, isOpen);

    // Once the work ended it does not matter who drove it.
    return row.takenOver === null || row.takenOver === line || ['merged', 'closed', 'stopped'].includes(row.state) ? line : `${row.takenOver}. ${line}`;
}

function workLine(row: BoardRow, isOpen: boolean): string {
    if (row.state === 'planned') {
        return row.title;
    }
    if (row.state === 'needs_you') {
        return asksYou(row) ? 'Waits for your answer' : row.stateText;
    }
    if (row.state === 'failed') {
        const reason = lastMessage(row, 'failure')?.text;

        return reason === undefined || isOpen ? row.stateText : reason;
    }
    if (row.pullRequest !== null && ['ready', 'checks'].includes(row.state)) {
        const files = row.pullRequest.changedFiles === null ? null : plural(row.pullRequest.changedFiles, 'file');
        const checks = CHECK_WORDS[row.pullRequest.ciStatus];

        return files === null ? `${checks[0].toUpperCase()}${checks.slice(1)}` : `${files}, ${checks}`;
    }
    if (row.state === 'done') {
        return row.resultSummary ?? row.stateText;
    }
    if (row.state === 'merged') {
        return row.pullRequest?.changedFiles == null ? 'Merged' : `${plural(row.pullRequest.changedFiles, 'file')}, merged`;
    }
    if (row.state === 'closed' && row.pullRequest !== null) {
        return 'Closed without merging';
    }
    if (row.state === 'closed' || row.state === 'stopped') {
        return row.title;
    }

    return row.stateText;
}

const asksYou = (row: Pick<BoardRow, 'stateText'>): boolean => row.stateText === 'Asks you';

/** The checks passed, but Yak still works on the review. */
const REVIEW_WORDS = ['Fixing review feedback', 'Yak reviewing'] as const;

/** What Yak does on the review of a row whose checks passed; null for every other row, also one whose checks still run. */
export function reviewWorkOf(row: { state?: BoardRowState; stateText?: string }): (typeof REVIEW_WORDS)[number] | null {
    return row.state === 'checks' ? (REVIEW_WORDS.find((words) => words === row.stateText) ?? null) : null;
}

/** Yak stopped on the review of the row and left findings to a person; `SubThreadState::FINDINGS_OPEN` gives these words. */
export function hasFindingsOpen(row: { state?: BoardRowState; stateText?: string }): boolean {
    return row.state === 'waiting' && row.stateText === 'Review findings open';
}

/** The state in one or two words, for the pill of a row and for the screen reader. Only the person who is asked reads "Asks you". */
export function stateWord(row: Pick<BoardRow, 'state' | 'stateText'>): string {
    if (row.state === 'waiting' && row.stateText.startsWith('Asks ')) {
        return row.stateText;
    }
    if (hasFindingsOpen(row)) {
        return 'Findings open';
    }

    const reviewWork = reviewWorkOf(row);

    if (reviewWork !== null) {
        return reviewWork;
    }

    const words: Record<BoardRowState, string> = {
        planned: 'Not started',
        starting: 'Starting',
        waiting: 'Waiting',
        working: 'Working',
        needs_you: asksYou(row) ? 'Asks you' : 'Needs you',
        checks: 'Checks running',
        ready: 'Ready',
        merged: 'Merged',
        closed: 'Closed',
        stopped: 'Stopped',
        failed: 'Failed',
        done: 'Done',
    };

    return words[row.state];
}

export function lastMessage(row: Pick<BoardRow, 'messages'>, kind: string): BoardMessage | null {
    return row.messages.filter((message) => message.kind === kind).at(-1) ?? null;
}

/** "Plan · 4 of 6 done"; null when the sub-thread keeps no list. */
export function stepsWords(steps: Step[]): string | null {
    return steps.length === 0 ? null : `Plan · ${steps.filter((step) => step.state === 'done').length} of ${steps.length} done`;
}

/** The open and draft pull requests in merge order. */
export function openPullRequestsOf(rows: BoardRow[]): BoardRow[] {
    return inMergeOrder(rows).filter((row) => row.pullRequest !== null && (row.pullRequest.state === 'open' || row.pullRequest.state === 'draft'));
}

/** Which one to merge first, and why; null when the order does not matter to say. */
export function orderSentence(board: Pick<ThreadBoard, 'rows'>): string | null {
    const ordered = inMergeOrder(board.rows).filter((row) => row.position !== null);
    const left = ordered.filter((row) => row.state !== 'merged' && row.state !== 'closed');

    if (left.length < 2) {
        return null;
    }

    const why = left.find((row) => row.why !== null)?.why ?? null;

    if (why === null) {
        return 'You can merge them in any order.';
    }

    return `Merge ${left[0].name} ${left.length === ordered.length ? 'first' : 'next'}. ${why}`;
}

/** Whether the order of the rows matters, so the first one says so. */
export function mergeFirstKey(board: Pick<ThreadBoard, 'rows'>): string | null {
    const left = inMergeOrder(board.rows).filter((row) => row.position !== null && row.state !== 'merged' && row.state !== 'closed');

    return left.length > 1 && left.some((row) => row.why !== null) ? left[0].key : null;
}

const MESSAGE_WORDS: Record<string, { sent: string; received: string }> = {
    brief: { sent: 'Brief sent', received: 'Brief sent' },
    message: { sent: 'Message sent', received: 'Sent a message' },
    question: { sent: 'Asked a question', received: 'Asked a question' },
    answer: { sent: 'Answer sent', received: 'Answered' },
    result: { sent: 'Result sent', received: 'Reported back' },
    failure: { sent: 'Could not finish', received: 'Could not finish' },
};

/** "Reported back after 1m 31s" for the last result, the plain words for every other message. */
export function messageTitle(message: BoardMessage, took: string | null): string {
    const words = (MESSAGE_WORDS[message.kind] ?? MESSAGE_WORDS.message)[message.direction];

    return took !== null && message.kind === 'result' ? `${words} after ${took}` : words;
}

/** A long list keeps the steps around the active one; the rest waits behind "Show all". */
export function visibleSteps(steps: Step[], limit = 8): { steps: Step[]; hidden: number } {
    if (steps.length <= limit) {
        return { steps, hidden: 0 };
    }

    const active = steps.findIndex((step) => step.state !== 'done');
    const start = Math.min(Math.max(0, (active === -1 ? steps.length : active) - 2), steps.length - limit);

    return { steps: steps.slice(start, start + limit), hidden: steps.length - limit };
}

/** The rows that hold a text the person has not met yet, and every text seen so far. A row the person closed stays closed for a text it already held. */
export function openForNewChecks(rows: Pick<BoardRow, 'key' | 'publicTextChecks'>[], known: ReadonlySet<string>): { keys: string[]; known: Set<string> } {
    const seen = new Set(known);
    const keys = rows.filter((row) => row.publicTextChecks.some((check) => !seen.has(check.id))).map((row) => row.key);
    rows.forEach((row) => row.publicTextChecks.forEach((check) => seen.add(check.id)));

    return { keys, known: seen };
}

/** The most characters one text for a public repo may have; the server refuses more. */
export const PUBLIC_TEXT_LIMIT = 20000;

/** The words around one check: what it is called, what the buttons say, and what leaving it out does. A viewer who cannot send gets the name of the person who decides in the words of a brief. */
export function checkWords(
    check: Pick<PublicTextCheck, 'kind' | 'repo'>,
    viewer: { canDrive: boolean; decider: string | null } = { canDrive: true, decider: null },
): { title: string; intro: string; send: string; leaveOut: string; consequence: string } {
    const leaveOut = "Don't send";
    const origin = `from a private thread, and ${check.repo} is public.`;
    const warning = 'What you send can show up in a public pull request, so take out anything private first.';

    if (check.kind === 'brief') {
        if (!viewer.canDrive) {
            return {
                title: `This brief waits for ${viewer.decider ?? 'a person'}`,
                intro: `Yak wrote this brief ${origin} ${viewer.decider ?? 'A person'} checks it for private details before Yak starts.`,
                send: 'Send and start',
                leaveOut,
                consequence: 'Yak skips this sub-thread.',
            };
        }

        return { title: 'Check this brief before Yak starts', intro: `Yak wrote this brief ${origin} ${warning}`, send: 'Send and start', leaveOut, consequence: 'Yak skips this sub-thread.' };
    }

    const intro = `Yak wrote this ${origin} ${warning}`;

    if (check.kind === 'rerun') {
        return { title: `Check the new try for ${check.repo}`, intro, send: 'Send and run again', leaveOut, consequence: 'Leaving it out drops this text. The sub-thread stays as it is.' };
    }

    if (check.kind === 'answer') {
        return { title: `Check the answer for ${check.repo}`, intro, send: 'Send answer', leaveOut, consequence: 'Leaving it out drops this answer. The questions stay open.' };
    }

    return { title: `Check the message for ${check.repo}`, intro, send: 'Send', leaveOut, consequence: 'Leaving it out only drops this message.' };
}

/** The name of one check among those of its row, so that two checks never share a label. */
export function checkLabel(check: Pick<PublicTextCheck, 'kind' | 'repo'>, index: number, count: number): string {
    const noun = { brief: 'Brief', message: 'Message', rerun: 'New try', answer: 'Answer' }[check.kind];

    return count > 1 ? `${noun} ${index + 1} of ${count} for ${check.repo}` : `${noun} for ${check.repo}`;
}

/** The characters the server counts: the trimmed text, one for each character and not for each UTF-16 unit. */
export const publicTextLength = (text: string): number => [...text.trim()].length;

/** Why the text cannot be sent yet, in words; null when it can. */
export function publicTextProblem(text: string): string | null {
    const length = publicTextLength(text);

    if (length === 0) {
        return 'Write the text to send, or leave it out.';
    }
    if (length > PUBLIC_TEXT_LIMIT) {
        const over = length - PUBLIC_TEXT_LIMIT;

        return `${over.toLocaleString('en-US')} ${over === 1 ? 'character' : 'characters'} over the limit of ${PUBLIC_TEXT_LIMIT.toLocaleString('en-US')}. Shorten it.`;
    }

    return null;
}

/** A step a recording fixed ends in "(fixed)"; the title without it, and whether it was there. Case and trailing punctuation do not matter. */
export function splitFixedStep(title: string): { title: string; isFixed: boolean } {
    const match = title.match(/^(.*?)\s*\(fixed\)[\s.!,;:]*$/i);

    return match === null ? { title, isFixed: false } : { title: match[1] ?? title, isFixed: true };
}
