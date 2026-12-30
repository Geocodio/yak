import type { TerrainStep } from '../../components/terrain/TerrainWait.tsx';
import type { ReviewAppState, ReviewCase, ReviewCopy, ReviewVideo } from './types.ts';

/** Something changes by itself soon, so the page asks often. Otherwise it asks now and then: that also keeps the copy awake. */
export function isBusy(state: ReviewAppState): boolean {
    const copies = [state.copies.head, state.copies.base];

    return copies.some((copy) => copy !== null && (copy.state === 'starting' || copy.state === 'waiting' || copy.shown?.status === 'setting'))
        || state.picking.state === 'picking'
        || state.ownRequests.some((request) => request.state === 'picking')
        || state.video.state === 'recording';
}

function steps<Key extends string>(labels: Record<Key, string>, current: Key): TerrainStep[] {
    const keys = Object.keys(labels) as Key[];

    return keys.map((key, index) => ({ key, label: labels[key], state: index < keys.indexOf(current) ? 'done' : key === current ? 'current' : 'upcoming' }));
}

export function copySteps(copy: ReviewCopy): TerrainStep[] {
    const current = copy.steps.findIndex((step) => step.key === copy.step);
    const state = copy.state === 'failed' ? 'failed' : 'current';

    return copy.steps.map((step, index) => ({ ...step, state: index < current ? 'done' : index === current ? state : 'upcoming' }));
}

/** After this time a start is not a short wait any more, and the page says that a person can leave. */
export const USUAL_START_MS = 5 * 60_000;

export function videoSteps(video: ReviewVideo): TerrainStep[] {
    return steps({ queue: 'Wait for a free place', start: 'Start the branch', film: 'Film the change', render: 'Make the video' }, video.step ?? 'queue');
}

/** Yak cannot give this pull request a running app, so the review opens on its files. An app that did not start can still be fixed. */
export function isWithoutApp(state: ReviewAppState | null): boolean {
    return state?.canRun === false || ['closed', 'no_recipe', 'refused'].includes(state?.copies.head?.code ?? '');
}

/** The case that a copy shows, as long as the case still exists. */
export function shownCase(state: ReviewAppState, copy: ReviewCopy | null): ReviewCase | null {
    return state.cases.find((row) => row.setId === copy?.shown?.setId && row.key === copy.shown.key) ?? null;
}

/** The place of an element for a question. It is one line of text, and the server takes at most 1000 characters. */
export function placeOf(anchor: { selector: string }): string {
    return `app:${anchor.selector.replace(/\s+/g, ' ')}`.slice(0, 1000);
}

export function sourceLabel(place: string): string {
    return place.startsWith('issue:') ? 'Issue' : place.startsWith('pr:') ? 'Description' : 'Code';
}

/** What Yak ran for a case, for the block that shows it. The setup of a case that did not run yet is what Yak will run. */
export function commandsOf(row: ReviewCase, copy: ReviewCopy | null): { command: string; output: string; ok: boolean }[] {
    const shown = copy?.shown;

    if (shown !== null && shown !== undefined && shown.setId === row.setId && shown.key === row.key && shown.ran.length > 0) {
        return shown.ran;
    }

    return [row.setup, row.kind === 'request' ? '' : (row.command ?? '')].filter((command) => command !== '').map((command) => ({ command, output: '', ok: true }));
}
