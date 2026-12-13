import type { BoardRow, BoardSpan } from '@/types/redesign';

export type SpanKind = BoardSpan['kind'];

export const SPAN_WORDS: Record<SpanKind, string> = { waiting: 'Waiting', working: 'Working', checks: 'Checks', recording: 'Recording' };

const SECOND = 1000;
const MINUTE = 60 * SECOND;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;
const TICK_STEPS = [15 * SECOND, 30 * SECOND, MINUTE, 2 * MINUTE, 5 * MINUTE, 10 * MINUTE, 15 * MINUTE, 30 * MINUTE, HOUR, 2 * HOUR, 3 * HOUR, 6 * HOUR, 12 * HOUR, DAY, 2 * DAY, 7 * DAY];

export type TimeScale = { from: number; to: number; ticks: number[] };

const endOf = (span: BoardSpan, now: number): number => Math.max(Date.parse(span.from), span.to === null ? now : Date.parse(span.to));

/** The time that all lanes share, from the first span to the last end or now, with at most `maxTicks` round times. Null without a span. */
export function timeScale(rows: Pick<BoardRow, 'spans'>[], now: number, maxTicks = 5): TimeScale | null {
    const spans = rows.flatMap((row) => row.spans);

    if (spans.length === 0) {
        return null;
    }

    const from = Math.min(...spans.map((span) => Date.parse(span.from)));
    const to = Math.max(from + MINUTE, ...spans.map((span) => endOf(span, now)));
    const step = TICK_STEPS.find((candidate) => (to - from) / candidate <= maxTicks) ?? Math.ceil((to - from) / maxTicks / DAY) * DAY;
    const ticks: number[] = [];

    // Ticks stand on round clock times; whole days start at local midnight.
    const offset = new Date(from).getTimezoneOffset() * MINUTE;

    for (let tick = Math.ceil((from - offset) / step) * step + offset; tick <= to; tick += step) {
        ticks.push(tick);
    }

    return { from, to, ticks };
}

/** Where a time sits on the scale, in percent. */
export function percentOf(scale: TimeScale, time: number): number {
    return Math.min(100, Math.max(0, ((time - scale.from) / (scale.to - scale.from)) * 100));
}

/** Left edge and width of a bar in percent. */
export function barOf(scale: TimeScale, span: BoardSpan, now: number): { left: number; width: number } {
    const left = percentOf(scale, Date.parse(span.from));

    return { left, width: percentOf(scale, endOf(span, now)) - left };
}

export function spanMilliseconds(span: BoardSpan, now: number): number {
    return endOf(span, now) - Date.parse(span.from);
}

/** How long a row waited, worked, checked and recorded in all. */
export function totalsOf(row: Pick<BoardRow, 'spans'>, now: number): Record<SpanKind, number> {
    const totals: Record<SpanKind, number> = { waiting: 0, working: 0, checks: 0, recording: 0 };
    row.spans.forEach((span) => {
        totals[span.kind] += spanMilliseconds(span, now);
    });

    return totals;
}

export type WallClock = { working: number; checks: number; waiting: number; total: number };

/**
 * Where the time of the whole job went. At every moment the job does one thing: it works while any row works or
 * records, else it waits for checks while any row does, and else it waits. Null before anything started.
 */
export function wallClockOf(rows: Pick<BoardRow, 'spans'>[], now: number): WallClock | null {
    const spans = rows.flatMap((row) => row.spans).map((span) => ({ kind: span.kind, from: Date.parse(span.from), to: endOf(span, now) }));

    if (spans.length === 0) {
        return null;
    }

    const edges = [...new Set(spans.flatMap((span) => [span.from, span.to]))].sort((a, b) => a - b);
    const clock: WallClock = { working: 0, checks: 0, waiting: 0, total: edges[edges.length - 1] - edges[0] };

    edges.slice(1).forEach((to, index) => {
        const from = edges[index];
        const kinds = spans.filter((span) => span.from <= from && span.to >= to).map((span) => span.kind);
        clock[kinds.includes('working') || kinds.includes('recording') ? 'working' : kinds.includes('checks') ? 'checks' : 'waiting'] += to - from;
    });

    return clock;
}

/** "under 1 min", "4 min", "1 h 5 min": rounded, so a running time does not flicker. */
export function roughDuration(milliseconds: number): string {
    const minutes = Math.round(milliseconds / MINUTE);

    if (milliseconds < MINUTE) {
        return 'under 1 min';
    }
    if (minutes < 60) {
        return `${minutes} min`;
    }
    if (minutes < 24 * 60) {
        return minutes % 60 === 0 ? `${minutes / 60} h` : `${Math.floor(minutes / 60)} h ${minutes % 60} min`;
    }

    const days = Math.round(minutes / (24 * 60));

    return `${days} ${days === 1 ? 'day' : 'days'}`;
}

/** From the first start to the last end, or to now while a row is live. Null before anything started. */
export function elapsedOf(rows: Pick<BoardRow, 'startedAt' | 'finishedAt'>[], now: number): number | null {
    const started = rows.flatMap((row) => (row.startedAt === null ? [] : [Date.parse(row.startedAt)]));

    if (started.length === 0) {
        return null;
    }

    const isRunning = rows.some((row) => row.startedAt !== null && row.finishedAt === null);
    const end = isRunning ? now : Math.max(...rows.flatMap((row) => (row.finishedAt === null ? [] : [Date.parse(row.finishedAt)])));

    return Math.max(0, end - Math.min(...started));
}
