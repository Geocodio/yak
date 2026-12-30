import { formatAgoLong } from '../../lib/format.ts';
import { isPullRequestLive } from '../../lib/pullRequests.ts';
import { snoozeDay } from '../../lib/snoozeDays.ts';
import { familyState, plural } from './threadRowState.ts';
import { NO_OWNER_LABEL, STATE_LABELS, stateOf } from './threadStates.ts';
import type { ThreadListRow, ViewerState } from '@/types/shell';

/** The second line of a row. `number` is the pull request that the words are about; they start with a capital without one. */
export type ThreadLine = { number: number | null; text: string; tone: 'accent' | 'fail' | null };

/** The parts of a row that its line is made of. */
export type ThreadLineRow = Pick<ThreadListRow, 'status' | 'viewerState' | 'stateLine' | 'needsYouReason' | 'needsYouLabel' | 'needsYouDetail' | 'step' | 'isFailed' | 'isQueued' | 'isPausedForUpdate' | 'isDusty' | 'snoozedUntil' | 'lastActivityAt' | 'pullRequests'> & {
    children: Pick<ThreadListRow, 'state' | 'stateText'>[];
};

/** About as many characters as the line has room for. */
const ROOM = 40;

/** What the server says about a pull request, as the words that follow its number. */
const PULL_REQUEST_WORDS: Record<string, string> = {
    'Checks passed · your review': 'ready for your review',
    'Review requested': 'waits for your review',
    'To review': 'ready for review',
    'You approved': 'ready to merge',
    'Changes requested': 'changes requested',
    Conflicts: 'merge conflicts',
    'Checks failed': 'checks failed',
    'Review findings open': 'review findings open',
    'Branch behind': 'behind its base branch',
    'Draft · checks passed': 'a draft, checks passed',
    'Checking with GitHub': 'checking with GitHub',
    'Checks running': 'checks are running',
    'Checks running · Yak reviewing': 'checks are running',
    'Yak reviewing': 'Yak is reviewing',
    'Needs another approval': 'needs another approval',
    'Fixing merge conflicts': 'fixing merge conflicts',
    'Fixing review feedback': 'fixing review feedback',
};

/** `one` is what the line counts: a sub-thread, or a build of an idea. */
const FAMILY_WORDS: Record<string, (count: number, one: string) => string> = {
    'needs you': (count, one) => `${plural(count, one)} ${count === 1 ? 'needs' : 'need'} you`,
    'review for you': (count, one) => `${plural(count, one)} to review`,
    'ready to merge': (count, one) => `${plural(count, one)} ready to merge`,
    'your turn': (count, one) => `${plural(count, one)} ${count === 1 ? 'waits' : 'wait'} for you`,
    working: (count, one) => `${plural(count, one)} working`,
    'checks running': (count, one) => `Checks run on ${plural(count, one)}`,
    'waiting on others': (count, one) => `${plural(count, one)} waiting`,
};

function pullRequestWords(line: string, isSecondReview: boolean): string | null {
    if (line === 'Yak reviewing' && isSecondReview) {
        return 'Yak checks the fixes';
    }
    if (line.startsWith('You approved · ')) {
        return line.replace('You approved · ', 'ready to merge, ');
    }

    return line.startsWith('Review by ') ? line.replace('Review by ', 'waits for ') : (PULL_REQUEST_WORDS[line] ?? null);
}

/** What the server says about the thread itself. The reason that a person has to act stands there in its own words. */
function threadWords(line: string, detail: string | null): string {
    const [, count, one, state] = line.match(/^(\d+) of \d+ (sub-thread|build)s · (.+)$/) ?? [];

    if (state in FAMILY_WORDS) {
        return FAMILY_WORDS[state](Number(count), one);
    }
    if (detail && ['Asked you a question', 'Asks a question', 'Blocked'].includes(line)) {
        return detail;
    }
    // An error alone does not say that the thread stopped, and a question alone does not say who asks.
    if (detail && (line === 'Failed' || line.endsWith(' asks you'))) {
        return `${line}: ${detail}`;
    }

    return line === 'Queued' ? 'Waits for a free place' : line === 'Recording walkthrough' ? 'Recording the walkthrough' : line.replace('Step held · ', 'Step held: ');
}

/** A step that is too long for the row ends at its first pause, unless hardly anything stands before that. */
function shortStep(step: string): string {
    const start = step.split(/[:;,] | \(/, 1)[0];

    return step.length <= ROOM || start.length < 10 ? step : start;
}

/** What a row says that the server gave no line: what works in it, or how it ended. */
function ownWords(row: ThreadLineRow): Pick<ThreadLine, 'text' | 'tone'> {
    const state = stateOf(row);

    if (row.isFailed) {
        return { text: 'Failed', tone: 'fail' };
    }
    if (row.isPausedForUpdate) {
        return { text: 'Paused for update', tone: null };
    }
    if (row.status === 'waiting_for_repository') {
        return { text: 'Waiting for repository setup', tone: null };
    }
    if (row.isQueued === true) {
        return { text: 'Waits for a free place', tone: null };
    }
    if (row.step && state === 'working') {
        return { text: shortStep(row.step), tone: null };
    }

    const family = familyState(row);
    const tone = family?.tone === 'fail' || family?.tone === 'accent' ? family.tone : null;

    if (state === 'your_turn' && (family === null || /(done|merged|closed)$/.test(family.text))) {
        const when = row.lastActivityAt === null ? null : formatAgoLong(row.lastActivityAt);

        return { text: [family?.text ?? 'Finished', when].filter(Boolean).join(family === null ? ' ' : ', '), tone };
    }

    return { text: family?.text ?? (state === 'waiting_on_others' ? NO_OWNER_LABEL : STATE_LABELS[state]), tone };
}

/** The line of a thread that goes on: about its pull request while there is one, or else about the thread itself. */
function currentLine(row: ThreadLineRow, state: ViewerState): ThreadLine {
    const line = row.stateLine || row.needsYouLabel;
    const live = row.pullRequests.filter(isPullRequestLive);

    if (line && line !== 'Finished') {
        const tone = state === 'needs_you' && row.isFailed ? 'fail' : state === 'needs_you' || state === 'review_for_you' ? 'accent' : null;
        const words = pullRequestWords(line, live[0]?.review?.tone != null);

        if (words === null) {
            return { number: null, text: threadWords(line, row.needsYouDetail), tone };
        }

        return live.length === 1 ? { number: live[0].number, text: words, tone } : { number: null, text: capital(words), tone };
    }
    if (state === 'your_turn' && !row.isFailed && row.pullRequests.length === 1 && row.pullRequests[0].state === 'closed') {
        return { number: row.pullRequests[0].number, text: 'closed without merging', tone: null };
    }

    return { number: null, ...ownWords(row) };
}

/**
 * What a main row says under its title: what happens now, or what it asks of the person. Null for a thread that ended,
 * whose icon says it all, unless a person can claim it. The tooltip has the words of the server.
 */
export function threadLine(row: ThreadLineRow, withNumber = true, isClaimable = false): ThreadLine | null {
    const state = stateOf(row);

    if (row.snoozedUntil !== undefined) {
        return { number: null, text: `Until ${snoozeDay(new Date(row.snoozedUntil))}`, tone: null };
    }
    if ((state === 'merged' || state === 'closed') && !isClaimable) {
        return null;
    }

    const line = currentLine(row, state);
    const tone = row.isDusty ? null : line.tone;

    return withNumber || line.number === null ? { ...line, tone } : { number: null, text: capital(line.text), tone };
}

const capital = (words: string): string => words.charAt(0).toUpperCase() + words.slice(1);

/** The pull requests at the end of a title without a line: "#854", or how many there are. Null without any. */
export function pullRequestsAtTheEnd(pullRequests: Pick<ThreadListRow['pullRequests'][number], 'number' | 'state'>[]): string | null {
    if (pullRequests.length < 2) {
        return pullRequests.length === 0 ? null : `#${pullRequests[0].number}`;
    }

    const live = pullRequests.filter(isPullRequestLive).length;
    const merged = pullRequests.filter(({ state }) => state === 'merged').length;

    return live > 0 ? `${live} open` : merged > 0 ? plural(merged, 'change') : `${pullRequests.length} closed`;
}
