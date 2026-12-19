import type { PullRequestMarker, ReadingSeries } from '@/types/automationBoard';

/** The numbers an automation recorded, and the geometry of the chart that draws them. Pure, so it is tested without a browser. */

const trim = (n: number): string => String(Math.round(n * 100) / 100);
const pad = (n: number): string => String(n).padStart(2, '0');

/** A recorded number with its unit: `10m 05s` for seconds, `1.5 GB` for anything else. */
export function formatReading(value: number, unit: string | null): string {
    const kind = (unit ?? '').trim().toLowerCase();
    const seconds = kind === 'ms' || kind === 'milliseconds' ? value / 1000 : kind === 'min' || kind === 'minutes' ? value * 60 : kind === 'h' || kind === 'hours' ? value * 3600 : ['s', 'sec', 'secs', 'seconds'].includes(kind) ? value : null;

    if (seconds !== null) {
        const whole = Math.round(Math.abs(seconds));
        const sign = seconds < 0 ? '-' : '';

        if (whole < 60) {
            return kind === 'ms' || kind === 'milliseconds' ? (Math.abs(value) < 1000 ? `${trim(value)}ms` : `${trim(seconds)}s`) : `${sign}${whole}s`;
        }

        return whole < 3600 ? `${sign}${Math.floor(whole / 60)}m ${pad(whole % 60)}s` : `${sign}${Math.floor(whole / 3600)}h ${pad(Math.floor((whole % 3600) / 60))}m`;
    }

    if (kind === '%' || kind === 'percent') {
        return `${trim(value)}%`;
    }

    return kind === '' ? trim(value) : `${trim(value)} ${unit}`;
}

export type SeriesSummary = { first: number; last: number; delta: number; deltaPercent: number | null; count: number };

/** Where the number started, where it is, and how far it moved. Null until something was recorded. */
export function summarizeSeries(points: ReadingSeries['points']): SeriesSummary | null {
    if (points.length === 0) {
        return null;
    }

    const first = points[0].value;
    const last = points[points.length - 1].value;

    return { first, last, delta: last - first, deltaPercent: first === 0 ? null : Math.round(((last - first) / Math.abs(first)) * 100), count: points.length };
}

/** `-30%`, `+4%` or `no change`, with the true minus sign. */
export function deltaText(summary: SeriesSummary): string {
    if (summary.deltaPercent === null) {
        return summary.delta === 0 ? 'no change' : summary.delta < 0 ? 'lower' : 'higher';
    }

    return summary.deltaPercent === 0 ? 'no change' : `${summary.deltaPercent < 0 ? '−' : '+'}${Math.abs(summary.deltaPercent)}%`;
}

/** The step of a y axis that gives three to five round ticks. */
export function niceStep(span: number): number {
    const raw = span / 3.5;
    const power = 10 ** Math.floor(Math.log10(raw));
    const fraction = raw / power;

    return (fraction < 1.5 ? 1 : fraction < 3 ? 2 : fraction < 7 ? 5 : 10) * power;
}

export type ChartSize = { width: number; height: number; left: number; right: number; top: number; bottom: number };
export const CHART_SIZE: ChartSize = { width: 600, height: 230, left: 44, right: 592, top: 14, bottom: 196 };

export type ChartPoint = { x: number; y: number; value: number; at: string; runId: number | null };
export type ChartMarker = PullRequestMarker & { x: number; y: number };
export type ChartModel = {
    points: ChartPoint[];
    yTicks: { value: number; y: number }[];
    xTicks: { at: string; x: number }[];
    line: string;
    area: string;
    baseline: number;
    markers: ChartMarker[];
};

const timeOf = (at: string): number => Date.parse(at);

/** The value of the line at a moment, by a straight line between the two readings around it. */
export function valueAt(points: { at: string; value: number }[], at: string): number {
    const t = timeOf(at);
    const next = points.findIndex((point) => timeOf(point.at) >= t);

    if (next <= 0) {
        return points[Math.max(0, next)].value;
    }

    const before = points[next - 1];
    const after = points[next];
    const span = timeOf(after.at) - timeOf(before.at);

    return span === 0 ? after.value : before.value + ((after.value - before.value) * (t - timeOf(before.at))) / span;
}

/** Everything the chart draws, in the units of its drawing box. Null when there is nothing to draw. */
export function chartModel(series: ReadingSeries, markers: PullRequestMarker[], size: ChartSize = CHART_SIZE): ChartModel | null {
    const { points } = series;

    if (points.length === 0) {
        return null;
    }

    const values = points.map((point) => point.value);
    const low = Math.min(...values);
    const high = Math.max(...values);
    const step = niceStep(Math.max(high - low, Math.abs(high) * 0.1, 1));
    const bottomValue = Math.floor((low - step * 0.25) / step) * step;
    const topValue = Math.ceil((high + step * 0.25) / step) * step;
    const y = (value: number): number => size.top + ((topValue - value) / (topValue - bottomValue)) * (size.bottom - size.top);
    const start = timeOf(points[0].at);
    const end = timeOf(points[points.length - 1].at);
    const x = (at: string): number => (end === start ? (size.left + size.right) / 2 : size.left + ((Math.min(Math.max(timeOf(at), start), end) - start) / (end - start)) * (size.right - size.left));
    const laid = points.map((point) => ({ ...point, x: x(point.at), y: y(point.value) }));
    const yTicks: ChartModel['yTicks'] = [];

    for (let value = bottomValue + step; value < topValue; value += step) {
        yTicks.push({ value: Math.round(value * 1e6) / 1e6, y: y(value) });
    }

    const labelled = Math.min(points.length, 6);
    const xTicks = Array.from({ length: labelled }, (_, i) => points[Math.round((i * (points.length - 1)) / Math.max(1, labelled - 1))]).map((point) => ({ at: point.at, x: x(point.at) }));
    const line = laid.map((point, i) => `${i === 0 ? 'M' : 'L'}${point.x.toFixed(1)} ${point.y.toFixed(1)}`).join(' ');
    const baseline = laid[0].y;
    const last = laid[laid.length - 1];

    return {
        points: laid,
        yTicks,
        xTicks,
        line,
        area: `M${laid[0].x.toFixed(1)} ${baseline.toFixed(1)} ${laid.map((point) => `L${point.x.toFixed(1)} ${point.y.toFixed(1)}`).join(' ')} L${last.x.toFixed(1)} ${baseline.toFixed(1)}Z`,
        baseline,
        markers: markers.filter((marker) => Number.isFinite(Date.parse(marker.at))).map((marker) => ({ ...marker, x: x(marker.at), y: y(valueAt(points, marker.at)) })),
    };
}

/** What a screen reader hears instead of the picture. */
export function chartLabel(series: ReadingSeries, summary: SeriesSummary, markers: PullRequestMarker[], day: (at: string) => string): string {
    const merged = markers.filter((marker) => marker.state === 'merged').length;
    const first = series.points[0];
    const last = series.points[series.points.length - 1];

    return `${series.name} went from ${formatReading(summary.first, series.unit)} on ${day(first.at)} to ${formatReading(summary.last, series.unit)} on ${day(last.at)}${merged > 0 ? `, with ${merged} merged pull request${merged === 1 ? '' : 's'} on the way` : ''}.`;
}
