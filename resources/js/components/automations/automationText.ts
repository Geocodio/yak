import type { AutomationRunMark, AutomationRunState } from '@/types/automations';

export const RUNS_SHOWN = 24;

export type MarkKind = 'quiet' | 'found' | 'failed' | 'skipped' | 'busy';

/** How one run reads in the strip, its tooltip and the legend. Colour is never the only signal: every mark has a name. */
export const RUN_KINDS: Record<AutomationRunState, { kind: MarkKind; label: string }> = {
    quiet: { kind: 'quiet', label: 'Nothing to report' },
    result: { kind: 'found', label: 'Found something' },
    failed: { kind: 'failed', label: 'Failed' },
    skipped: { kind: 'skipped', label: 'Stopped by the check' },
    waiting: { kind: 'busy', label: 'Waiting to start' },
    running: { kind: 'busy', label: 'Running now' },
};

export const LEGEND: { kind: MarkKind; label: string }[] = [
    { kind: 'quiet', label: 'Nothing to report' },
    { kind: 'found', label: 'Found something' },
    { kind: 'failed', label: 'Failed' },
    { kind: 'skipped', label: 'Stopped by the check' },
];

/** The last 24 runs, oldest first, padded on the left so the strip keeps one width. `null` is a slot with no run. */
export function stripSlots(runs: AutomationRunMark[]): (AutomationRunMark | null)[] {
    const shown = runs.slice(0, RUNS_SHOWN).reverse();

    return [...Array<null>(RUNS_SHOWN - shown.length).fill(null), ...shown];
}

/** One sentence for a screen reader that says what the strip shows. */
export function stripSummary(runs: AutomationRunMark[]): string {
    if (runs.length === 0) {
        return 'No runs yet';
    }
    const counts = new Map<string, number>();
    for (const run of runs.slice(0, RUNS_SHOWN)) {
        const label = RUN_KINDS[run.state].label;
        counts.set(label, (counts.get(label) ?? 0) + 1);
    }

    return `Last ${Math.min(runs.length, RUNS_SHOWN)} runs: ${[...counts].map(([label, count]) => `${count} ${label.toLowerCase()}`).join(', ')}`;
}

/** The line next to "Only me" and "Team". */
export function whoLine(isPrivate: boolean, canBeTeam: boolean, canBePrivate: boolean): string {
    if (isPrivate) {
        return canBeTeam ? 'Only you see it and the threads it opens.' : 'Team needs a shared account, and Yak has none yet. An admin can add one.';
    }

    return canBePrivate ? 'Everyone sees it and the threads it opens.' : 'Everyone sees it. Only the person who set it up can keep it to themselves.';
}
