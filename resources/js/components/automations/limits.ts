/** One limit that automations follow, as the team settings page shows it. The keys are those of `App\Services\Automations\Guardrails`. */
export type LimitRow = { key: string; label: string; help: string; unit: string; hasCeiling: boolean };

export type LimitValues = Record<string, number | string>;

export const LIMIT_ROWS: LimitRow[] = [
    { key: 'runs_per_day', label: 'Runs per day', help: 'How often one automation may run in a day. A run past it is skipped, and the run list says why.', unit: 'a day', hasCeiling: true },
    { key: 'threads_per_run', label: 'Threads per run', help: 'How many threads one run may start or draft.', unit: 'a run', hasCeiling: true },
    { key: 'open_at_once', label: 'Its threads open at once', help: 'It starts no more while this many of its threads are still open.', unit: 'threads', hasCeiling: true },
    { key: 'merge_rate_closed', label: 'Pause when unmerged', help: 'It pauses when this many of its last pull requests ended closed without merging.', unit: 'closed', hasCeiling: false },
    { key: 'merge_rate_window', label: 'Out of its last', help: 'The number of finished pull requests that count for that.', unit: 'pull requests', hasCeiling: false },
    { key: 'same_work_days', label: 'Same work again after', help: 'It does not start the same work twice within this many days.', unit: 'days', hasCeiling: false },
    { key: 'failure_pause', label: 'Pause after failed runs', help: 'It pauses after this many failed runs in a row.', unit: 'in a row', hasCeiling: false },
    { key: 'attention_days', label: 'Pause when unseen', help: 'It pauses when nobody has looked at its work for this many days.', unit: 'days', hasCeiling: false },
];

export const EVENT_BATCHES: { value: 'each' | 'hour' | 'day'; label: string }[] = [
    { value: 'each', label: 'For each event' },
    { value: 'hour', label: 'Hourly' },
    { value: 'day', label: 'Daily' },
];

/** The text of an input as a whole number of at least 1, or null while it is not one. */
export function readLimit(text: string): number | null {
    const value = Number(text.trim());

    return text.trim() !== '' && Number.isInteger(value) && value >= 1 ? value : null;
}

/** Whether the person changed anything since the values that the server holds. */
export function isChanged(current: { defaults: LimitValues; ceilings: Record<string, number> }, saved: { defaults: LimitValues; ceilings: Record<string, number> }): boolean {
    return JSON.stringify(sorted(current)) !== JSON.stringify(sorted(saved));
}

function sorted(values: { defaults: LimitValues; ceilings: Record<string, number> }): [string, unknown][][] {
    return [Object.entries(values.defaults).sort(([a], [b]) => a.localeCompare(b)), Object.entries(values.ceilings).sort(([a], [b]) => a.localeCompare(b))];
}

/** A default cannot go above the ceiling of its own limit: the one that the server would cut it to. */
export function cutAtCeiling(key: string, value: number, ceilings: Record<string, number>): number {
    const ceiling = ceilings[key];

    return ceiling === undefined ? value : Math.min(value, ceiling);
}

/** `Yak allows up to 12`, said next to a ceiling. */
export function ceilingHint(key: string, shipped: Record<string, number>): string | null {
    return shipped[key] === undefined ? null : `Yak allows up to ${shipped[key]}`;
}

/** The time of a digest as a person types it, kept only when it is a clock time. */
export function isClockTime(value: string): boolean {
    return /^([01]\d|2[0-3]):[0-5]\d$/.test(value);
}

export const DIGEST_CHANNELS: { value: 'yak' | 'slack' | 'email'; label: string; help: string }[] = [
    { value: 'yak', label: 'In Yak', help: 'A thread with your digest, and a push if you have it on.' },
    { value: 'slack', label: 'Slack', help: 'A direct message from Yak.' },
    { value: 'email', label: 'Email', help: 'To the address you sign in with.' },
];
