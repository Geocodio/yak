import { isPullRequestLive } from '../../lib/pullRequests.ts';
import { hasFindingsOpen, reviewWorkOf, stateWord, type BoardTone } from '../threads/board/boardWords.ts';
import { STATE_LABELS, STATE_ORDER, stateOf } from './threadStates.ts';
import type { BoardRowState } from '@/types/redesign';
import type { ThreadListRow } from '@/types/shell';

export const plural = (count: number, one: string): string => `${count} ${one}${count === 1 ? '' : 's'}`;

/** Every row that stands under this one: its sub-threads, and the builds of an idea with theirs. */
export const rowsUnder = (row: Pick<ThreadListRow, 'children' | 'builds'>): ThreadListRow[] => [...row.children, ...(row.builds ?? []).flatMap((build) => [build, ...build.children])];

/**
 * What the family of a main thread does now, in one short sentence with its colour; null when the repository says more.
 * The order is the one of the thread's header: a failure, work, checks, what waits, then what is ready.
 */
export function familyState(row: Pick<ThreadListRow, 'status' | 'pullRequests'> & { children: Pick<ThreadListRow, 'state' | 'stateText'>[] }): { text: string; tone: BoardTone } | null {
    const count = (state: string): number => row.children.filter((child) => child.state === state).length;
    const live = row.pullRequests.filter(isPullRequestLive);
    const pending = live.filter(({ ciStatus }) => ciStatus === 'pending').length;
    const toReview = live.filter(({ ciStatus }) => ciStatus === 'passing' || ciStatus === 'none').length;

    if (row.status !== 'running' && count('failed') > 0) {
        return { text: `${plural(count('failed'), 'sub-thread')} failed`, tone: 'fail' };
    }

    const left = row.children.filter(hasFindingsOpen).length;

    if (row.status !== 'running' && left > 0) {
        return { text: `Findings open on ${plural(left, 'sub-thread')}`, tone: 'accent' };
    }
    if (count('working') > 0) {
        return { text: `${plural(count('working'), 'sub-thread')} working`, tone: 'info' };
    }
    if (count('starting') > 0) {
        return { text: `Starting ${plural(count('starting'), 'sub-thread')}`, tone: 'info' };
    }
    if (row.pullRequests.length > 1 && pending > 0) {
        return { text: `CI runs on ${plural(pending, 'pull request')}`, tone: 'info' };
    }
    const fixing = row.children.filter((child) => reviewWorkOf(child) === 'Fixing feedback').length;
    const reviewing = row.children.filter((child) => reviewWorkOf(child) === 'Yak is checking').length;
    const checking = count('checks') - fixing - reviewing;

    if (checking > 0) {
        return { text: `CI runs on ${plural(checking, 'sub-thread')}`, tone: 'info' };
    }
    if (fixing > 0) {
        return { text: `Fixing feedback on ${plural(fixing, 'sub-thread')}`, tone: 'info' };
    }
    if (reviewing > 0) {
        return { text: `Yak is checking ${plural(reviewing, 'sub-thread')}`, tone: 'info' };
    }
    if (count('waiting') > 0) {
        return { text: `${plural(count('waiting'), 'sub-thread')} waiting`, tone: 'idle' };
    }
    if (row.pullRequests.length > 1) {
        if (live.length > 0) {
            return toReview > 0 ? { text: `${plural(toReview, 'pull request')} to review`, tone: 'ok' } : { text: live.some(({ ciStatus }) => ciStatus === 'failing') ? 'CI failed' : 'No answer from CI', tone: 'fail' };
        }

        return row.pullRequests.every(({ state }) => state === 'merged') ? { text: 'All merged', tone: 'merged' } : { text: 'Pull requests closed', tone: 'idle' };
    }
    if (row.children.length > 0 && count('done') === row.children.length) {
        return { text: `${plural(row.children.length, 'sub-thread')} done`, tone: 'ok' };
    }

    return null;
}

/** The states of a part that does nothing now and asks for nothing. */
const RESTING: BoardRowState[] = ['planned', 'waiting', 'merged', 'done', 'closed', 'stopped'];

/** Whether every part of the family rests, so that the main row says enough about all of them. */
export function familyRests(children: Pick<ThreadListRow, 'state' | 'stateText'>[]): boolean {
    return children.every((child) => RESTING.includes(child.state ?? 'waiting') && !hasFindingsOpen(child));
}

/** Whether no build of an idea does anything now or asks the person for anything. */
export const buildsRest = (builds: ThreadListRow[]): boolean => builds.every((build) => build.isDusty === true || ['waiting_on_others', 'merged', 'closed'].includes(stateOf(build)));

/** What the tooltip says after the name of the state; null when the name says it all. */
export function stateDetail(row: ThreadListRow): string | null {
    const detail =
        row.stateLine ||
        row.needsYouLabel ||
        (row.isPausedForUpdate ? 'Paused for update' : null) ||
        (row.status === 'waiting_for_repository' ? 'Waiting for repository setup' : null) ||
        (row.isQueued === true ? 'Waits for a free place' : null) ||
        (stateOf(row) === 'working' ? row.step : null) ||
        familyState(row)?.text;

    // A teammate's failure asks nothing of the viewer, so the line of the state does not name it.
    const failure = row.isFailed && !detail?.endsWith('Failed') ? 'Failed' : null;

    return [failure, detail === STATE_LABELS[stateOf(row)] ? null : detail].filter(Boolean).join(' · ') || null;
}

/** "3: 1 working, 2 done", or "3 done" when all are the same, for the sub-threads of a main thread; null without any. */
export function subThreadSummary(children: Pick<ThreadListRow, 'state' | 'stateText'>[]): string | null {
    if (children.length === 0) {
        return null;
    }
    const counts = new Map<string, number>();
    for (const { state = 'waiting', stateText = '' } of children) {
        const row = { state, stateText };
        // Only the review tells rows of one state apart; whom a row asks does not. "1 reviewing" needs no name.
        const words = stateWord(reviewWorkOf(row) !== null || hasFindingsOpen(row) ? row : { state, stateText: '' });
        const word = words === 'CI is running' ? 'CI running' : words.replace(/^Yak (is )?/, '').toLowerCase();
        counts.set(word, (counts.get(word) ?? 0) + 1);
    }

    return countsInWords(counts, children.length);
}

function countsInWords(counts: Map<string, number>, total: number): string {
    const states = [...counts].map(([word, count]) => `${count} ${word}`).join(', ');

    return counts.size === 1 ? states : `${total}: ${states}`;
}

/** The same for the builds of an idea, in the words for the states of a main thread; null without any. */
export function buildSummary(builds: ThreadListRow[]): string | null {
    const counts = new Map(STATE_ORDER.map((state) => [state === 'checks_running' ? 'CI running' : STATE_LABELS[state].toLowerCase(), builds.filter((build) => stateOf(build) === state).length] as const).filter(([, count]) => count > 0));

    return builds.length === 0 ? null : countsInWords(counts, builds.length);
}
