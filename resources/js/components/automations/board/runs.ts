import type { BoardCard, BoardRun } from '@/types/automationBoard';
import type { BoxId } from './boardModel.ts';
import { diffChipText, diffStats, lineDiff } from './diff.ts';

/** How a run reads on the strip and in the replay. Pure, so it is tested without a browser. */

export type RunKind = 'result' | 'quiet' | 'skipped' | 'asked' | 'failed' | 'running' | 'waiting';

export const RUN_KIND_LABELS: Record<RunKind, string> = {
    result: 'Found something',
    quiet: 'Nothing to report',
    skipped: 'Stopped by the check',
    asked: 'Asked a question',
    failed: 'Failed',
    running: 'Working',
    waiting: 'Waiting for a sandbox',
};

/** The order of the legend under the strip. */
export const RUN_KIND_ORDER: RunKind[] = ['result', 'quiet', 'skipped', 'asked', 'failed', 'running', 'waiting'];

export function runKind(run: Pick<BoardRun, 'state' | 'isAsking'>): RunKind {
    if (run.isAsking) {
        return 'asked';
    }

    return run.state;
}

/** What the run says about itself, with a plain sentence for the ones that settle without one. */
export function runHeadline(run: Pick<BoardRun, 'state' | 'isAsking' | 'headline'>): string {
    if (run.headline !== null && run.headline.trim() !== '') {
        return run.headline;
    }

    return { result: 'Found something', quiet: 'Nothing to report', skipped: 'Stopped by the check', asked: 'Waiting for your answer', failed: 'Failed', running: 'Working', waiting: 'Starts when a sandbox frees up' }[runKind(run)];
}

/** The runs on the strip: the newest `count`, oldest on the left. */
export function stripRuns(runs: BoardRun[], count = 30): BoardRun[] {
    return runs.slice(0, count).reverse();
}

/**
 * The label under each square: the day of the month, with the month on the first square and where it changes, and the time when
 * another run is on the same day. With more than 14 squares every other day label is left out, but never one that names a month.
 */
export function stripLabels(runs: Pick<BoardRun, 'at'>[]): { day: string; time: string | null }[] {
    const dates = runs.map((run) => new Date(run.at));
    const dayKey = (date: Date): string => `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;

    return dates.map((date, at) => {
        const isMonthMark = at === 0 || date.getMonth() !== dates[at - 1].getMonth();
        const isThinned = runs.length > 14 && at % 2 === 1 && at !== runs.length - 1;
        const isShared = dates.some((other, index) => index !== at && dayKey(other) === dayKey(date));
        const time = isShared ? date.toLocaleTimeString('en-US', { hour: 'numeric', ...(date.getMinutes() === 0 ? {} : { minute: '2-digit' }) }) : null;

        if (isThinned && !isMonthMark) {
            return { day: '', time: null };
        }

        return { day: isMonthMark ? date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' }) : String(date.getDate()), time };
    });
}

/** Whether the board has anything to replay for this run: it ran somewhere other than waiting for a sandbox. */
export const canReplay = (run: BoardRun): boolean => run.state !== 'waiting';

export type ReplayStep = { from: BoxId | null; to: BoxId; caption: string };

const plural = (n: number, one: string): string => `${n} ${one}${n === 1 ? '' : 's'}`;

/** The path a run took through the board, one step per line it lit up, each with the words that go with it. */
export function replayPlan(card: Pick<BoardCard, 'steps' | 'tell'>, run: BoardRun, startedText: string): ReplayStep[] {
    const hasGate = card.steps.length > 0;
    const steps: ReplayStep[] = [{ from: null, to: 'when', caption: startedText }];
    const first: BoxId = hasGate ? 'gate' : 'prompt';

    if (run.state === 'skipped') {
        steps.push({ from: 'when', to: first, caption: runHeadline(run) });

        return steps;
    }

    steps.push({ from: 'when', to: first, caption: hasGate ? 'The check found something to do' : 'It started' });

    if (hasGate) {
        steps.push({ from: 'gate', to: 'prompt', caption: 'The check let it through' });
    }

    if (run.memory !== null || run.state === 'running' || run.state === 'result' || run.state === 'quiet') {
        const change = run.memory === null ? null : diffChipText(diffStats(lineDiff(run.memory.before, run.memory.after)));
        steps.push({ from: 'prompt', to: 'mem', caption: change === null ? 'Claude read its memory' : `Claude read its memory and changed it (${change})` });
    }

    if (run.state === 'failed') {
        steps.push({ from: 'prompt', to: 'prompt', caption: `It failed: ${runHeadline(run)}` });

        return steps;
    }

    const started = run.threads.length;
    const drafted = run.drafts.filter((draft) => draft.state === 'waiting' || draft.state === 'started' || draft.state === 'skipped').length;

    if (started > 0 || drafted > 0) {
        steps.push({ from: 'prompt', to: 'threads', caption: [started > 0 ? `Started ${plural(started, 'thread')}` : null, drafted > 0 ? `drafted ${plural(drafted, 'thread')} for you` : null].filter((part) => part !== null).join(', ') });
    }

    if (run.isAsking) {
        steps.push({ from: 'prompt', to: 'ask', caption: `Asked: ${runHeadline(run)}` });
    }

    if (run.state === 'result' && card.tell.length > 0) {
        steps.push({ from: 'prompt', to: 'tell', caption: `Told ${card.tell.map((person) => person.name).join(', ')}` });
    }

    return steps;
}

/** Where a replay ends: every box it reached and every line it took. Under Reduce Motion the board shows this at once. */
export function replayEnd(steps: ReplayStep[]): { reached: BoxId[]; edges: string[] } {
    return {
        reached: [...new Set(steps.flatMap((step) => (step.from === null ? [step.to] : [step.from, step.to])))],
        edges: steps.filter((step) => step.from !== null && step.from !== step.to).map((step) => `${step.from}>${step.to}`),
    };
}

/** The chip of a started thread: its pull request when it has one, else where the thread stands. */
export function startedChip(thread: { kind: 'fix' | 'research'; isOpen: boolean; pullRequest: { number: number; state: 'open' | 'merged' | 'closed' } | null }): { label: string; tone: 'merged' | 'brand' | 'fail' | 'accent' | 'ok' | 'mute' } {
    if (thread.pullRequest !== null) {
        const { number, state } = thread.pullRequest;

        return { label: `#${number} ${state}`, tone: state === 'merged' ? 'merged' : state === 'closed' ? 'fail' : 'brand' };
    }

    if (thread.isOpen) {
        return { label: 'working', tone: 'accent' };
    }

    return thread.kind === 'research' ? { label: 'reported', tone: 'ok' } : { label: 'closed', tone: 'mute' };
}
