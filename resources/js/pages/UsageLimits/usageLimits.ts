import type { Threshold, UsageAccount, UsageMeter, UsageWeek, UsageWindow } from '../../types/usageLimits.ts';

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

export const THRESHOLDS: Threshold[] = [75, 90, 100];
export const DEFAULT_THRESHOLD: Threshold = 90;
/** An account whose last reading is older than this is shown as idle. */
export const FRESH_MINUTES = 15;

const parse = (iso: string): number => Date.parse(iso);

// ---------------------------------------------------------------- time formats

/** "48 min", "2 h 18 min", "1 d 18 h": the two largest units that are not zero. */
export function formatSpan(totalMinutes: number): string {
    const minutes = Math.max(0, Math.round(totalMinutes));

    if (minutes < 60) {
        return `${minutes} min`;
    }

    if (minutes < 24 * 60) {
        const rest = minutes % 60;

        return rest === 0 ? `${Math.floor(minutes / 60)} h` : `${Math.floor(minutes / 60)} h ${rest} min`;
    }

    let days = Math.floor(minutes / (24 * 60));
    let hours = Math.round((minutes % (24 * 60)) / 60);

    if (hours === 24) {
        days += 1;
        hours = 0;
    }

    return hours === 0 ? `${days} d` : `${days} d ${hours} h`;
}

export const clockTime = (time: number): string => new Date(time).toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
export const weekdayName = (time: number): string => new Date(time).toLocaleDateString('en-US', { weekday: 'short' });
export const shortDate = (time: number): string => new Date(time).toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
/** "Thu at 09:00" */
export const weekdayAt = (time: number): string => `${weekdayName(time)} at ${clockTime(time)}`;
/** "Wed 20:20" */
const weekdayClock = (time: number): string => `${weekdayName(time)} ${clockTime(time)}`;

export const times = (count: number): string => (count === 0 ? 'Never' : count === 1 ? '1 time' : `${count} times`);

// ------------------------------------------------------------------- severity

export type Severity = 'info' | 'warn' | 'fail';

export const severity = (percent: number): Severity => (percent >= 90 ? 'fail' : percent >= 75 ? 'warn' : 'info');
export const severityColor = (percent: number): string => `var(--${severity(percent)})`;

// -------------------------------------------------------------------- meters

export type MeterKey = 'five_hour' | 'seven_day' | 'fable';
export type MeterView = {
    key: MeterKey;
    label: string;
    percent: number;
    isReset: boolean;
    resetText: string;
    atLimit: boolean;
};

/** A meter as it reads now: a window whose reset has passed counts as 0%. */
function meterView(key: MeterKey, meter: UsageMeter, now: number): MeterView {
    const resetsAt = parse(meter.resetsAt);
    const isReset = resetsAt <= now;
    const percent = isReset ? 0 : meter.percent;
    const resetText = isReset
        ? `Reset ${key === 'five_hour' ? `at ${clockTime(resetsAt)}` : weekdayAt(resetsAt)}. Nothing has run since.`
        : key === 'five_hour'
          ? `Resets in ${formatSpan((resetsAt - now) / MINUTE)}, at ${clockTime(resetsAt)}`
          : `Resets ${weekdayAt(resetsAt)}, in ${formatSpan((resetsAt - now) / MINUTE)}`;

    return { key, label: METER_LABELS[key], percent, isReset, resetText, atLimit: !isReset && (meter.percent >= 100 || meter.status === 'rejected') };
}

const METER_LABELS: Record<MeterKey, string> = { five_hour: '5-hour limit', seven_day: 'Weekly limit', fable: 'Fable limit' };

/** The meters of an account: 5-hour, weekly, and the Fable limit when the account reports one. */
export function meterViews(account: UsageAccount, now: number): MeterView[] {
    return [
        account.hasFiveHour && account.current.fiveHour !== null ? meterView('five_hour', account.current.fiveHour, now) : null,
        account.current.sevenDay !== null ? meterView('seven_day', account.current.sevenDay, now) : null,
        account.current.fable ? meterView('fable', account.current.fable, now) : null,
    ].filter((view): view is MeterView => view !== null);
}

export type CardState = {
    isStopped: boolean;
    hasReading: boolean;
    isFresh: boolean;
    readText: string;
    chip: { label: string; tone: 'fail' | 'warn'; icon: 'stopped' | 'limit' | 'near' } | null;
    atLimit: boolean;
};

/** The Fable limit stops only work on Fable, so the card's chip and state follow the 5-hour and weekly limits. */
export function cardState(account: UsageAccount, now: number): CardState {
    const views = meterViews(account, now).filter((view) => view.key !== 'fable');
    const isStopped = account.status !== 'active';
    const readAt = account.readAt === null ? null : parse(account.readAt);
    const ageMinutes = readAt === null ? 0 : Math.max(0, (now - readAt) / MINUTE);
    const isFresh = readAt !== null && ageMinutes <= FRESH_MINUTES;
    const atLimit = views.some((view) => view.atLimit);
    const top = Math.max(0, ...views.map((view) => view.percent));

    return {
        isStopped,
        hasReading: views.length > 0,
        isFresh,
        readText: readAt === null ? 'No reading yet' : isStopped ? `Last reading, ${shortDate(readAt)} at ${clockTime(readAt)}` : isFresh ? (ageMinutes < 1 ? 'Read just now' : `Read ${formatSpan(ageMinutes)} ago`) : `Last read ${formatSpan(ageMinutes)} ago, no tasks since`,
        chip: isStopped ? { label: 'Stopped working', tone: 'fail', icon: 'stopped' } : atLimit || top >= 100 ? { label: 'Limit reached', tone: 'fail', icon: 'limit' } : top >= 90 ? { label: 'Near limit', tone: 'fail', icon: 'near' } : null,
        atLimit: !isStopped && (atLimit || top >= 100),
    };
}

// ----------------------------------------------------------------------- pace

/** The weekly pace line of a card: a warning when the week runs out early, a calm line otherwise. */
export function cardPace(account: UsageAccount, now: number): { kind: 'warn' | 'calm'; text: string } | null {
    const weekly = account.current.sevenDay;

    if (account.pace === null || weekly === null || parse(weekly.resetsAt) <= now) {
        return null;
    }

    if (account.pace.runsOutAt !== null) {
        const runsOut = parse(account.pace.runsOutAt);

        return { kind: 'warn', text: `At this pace it runs out around ${weekdayClock(runsOut)}, ${formatSpan((parse(weekly.resetsAt) - runsOut) / MINUTE)} before it resets.` };
    }

    return account.pace.endPercent === null ? null : { kind: 'calm', text: `On pace to end the week near ${account.pace.endPercent}%.` };
}

/** The pace sentence under the chart title. */
export function chartPace(account: UsageAccount, now: number): string {
    const weekly = account.current.sevenDay;

    if (account.pace === null || weekly === null || parse(weekly.resetsAt) <= now) {
        return '';
    }

    return account.pace.runsOutAt !== null ? `At this pace it runs out around ${weekdayClock(parse(account.pace.runsOutAt))}.` : account.pace.endPercent === null ? '' : `On pace for about ${account.pace.endPercent}% at the reset.`;
}

export function chartSub(account: UsageAccount, now: number): string {
    const weekly = account.current.sevenDay;
    const reset = weekly === null ? '' : `Weekly limit resets ${weekdayAt(parse(weekly.resetsAt))}.`;

    return [reset, chartPace(account, now)].filter(Boolean).join(' ');
}

// ----------------------------------------------------------------- aggregates

export const thresholdText = (threshold: Threshold): string => (threshold === 100 ? 'at 100%' : `at ${threshold}%+`);

const peakReaches = (peak: number, threshold: Threshold): boolean => peak >= threshold;

export type AccountSummary = {
    hasFiveHour: boolean;
    windowsAbove: number;
    windowCount: number;
    windowsPercent: number;
    weeksAbove: number;
    weekCount: number;
    limitCount: number;
    waitMinutes: number;
};

export function summarise(account: UsageAccount, threshold: Threshold): AccountSummary {
    const windows = account.hasFiveHour ? account.windows : [];
    const windowsAbove = windows.filter((window) => peakReaches(window.peak, threshold)).length;

    return {
        hasFiveHour: account.hasFiveHour,
        windowsAbove,
        windowCount: windows.length,
        windowsPercent: windows.length === 0 ? 0 : Math.round((100 * windowsAbove) / windows.length),
        weeksAbove: account.weeks.filter((week) => peakReaches(week.peak, threshold)).length,
        weekCount: account.weeks.length,
        limitCount: windows.filter((window) => window.limitReached).length + account.weeks.filter((week) => week.limitReached).length,
        waitMinutes: windows.reduce((sum, window) => sum + window.waitMinutes, 0) + account.weeks.reduce((sum, week) => sum + week.waitMinutes, 0),
    };
}

export const waitText = (minutes: number): string => (minutes <= 0 ? 'None' : formatSpan(minutes));

export type WeekRow = {
    week: UsageWeek;
    range: string;
    windowsAbove: number;
    windowCount: number;
    limitCount: number;
    waitMinutes: number;
};

/** The weeks of an account, newest first, each with the 5-hour windows that started inside it. */
export function weekRows(account: UsageAccount, threshold: Threshold): WeekRow[] {
    return account.weeks
        .map((week) => {
            const start = parse(week.startsAt);
            const end = parse(week.endsAt);
            const windows = account.hasFiveHour ? account.windows.filter((window) => parse(window.startsAt) >= start && parse(window.startsAt) < end) : [];

            return {
                week,
                range: `${shortDate(start)} to ${shortDate(end)}`,
                windowsAbove: windows.filter((window) => peakReaches(window.peak, threshold)).length,
                windowCount: windows.length,
                limitCount: windows.filter((window) => window.limitReached).length + (week.limitReached ? 1 : 0),
                waitMinutes: windows.reduce((sum, window) => sum + window.waitMinutes, 0) + week.waitMinutes,
            };
        })
        .reverse();
}

export type MiniPeaks = { thresholdY: number; bars: { x: number; y: number; height: number; isHigh: boolean; isCurrent: boolean }[]; label: string; top: number };

/** The 56 x 24 column sketch of the weekly peaks in the comparison table. */
export function miniPeaks(weeks: UsageWeek[], threshold: Threshold): MiniPeaks {
    const top = Math.max(0, ...weeks.map((week) => week.peak));

    return {
        thresholdY: 22 - (threshold / 100) * 20,
        bars: weeks.map((week, index) => {
            const height = Math.max(2, (Math.min(100, week.peak) / 100) * 20);

            return { x: index * 11 + 1, y: 22 - height, height, isHigh: peakReaches(week.peak, threshold), isCurrent: week.isCurrent };
        }),
        label: weeks.length === 0 ? 'No weekly peaks yet' : `Weekly peaks, oldest first: ${weeks.map((week) => `${week.peak}%`).join(', ')}${weeks.at(-1)?.isCurrent ? ' so far' : ''}`,
        top,
    };
}

// ------------------------------------------------------------------- history

export type HistoryProgress = { daysRecorded: number; isFilling: boolean; startedOn: string; completeOn: string };

export function historyProgress(firstSampleAt: string | null, historyDays: number, now: number): HistoryProgress | null {
    if (firstSampleAt === null) {
        return null;
    }

    const first = parse(firstSampleAt);
    const daysRecorded = Math.min(historyDays, Math.max(1, Math.floor((now - first) / DAY) + 1));

    return { daysRecorded, isFilling: now - first < historyDays * DAY, startedOn: shortDate(first), completeOn: shortDate(first + historyDays * DAY) };
}

// --------------------------------------------------------------------- chart

export type ChartLayout = { width: number; left: number; right: number; weeklyTop: number; weeklyBottom: number; fiveTop: number; fiveBottom: number; axis: number; height: number; fontSize: number; columnGap: number };

export const WIDE_LAYOUT: ChartLayout = { width: 1000, left: 40, right: 52, weeklyTop: 28, weeklyBottom: 168, fiveTop: 214, fiveBottom: 324, axis: 344, height: 352, fontSize: 10, columnGap: 1.6 };
export const NARROW_LAYOUT: ChartLayout = { width: 332, left: 28, right: 38, weeklyTop: 28, weeklyBottom: 150, fiveTop: 196, fiveBottom: 296, axis: 316, height: 324, fontSize: 10, columnGap: 0.5 };

export type SnapPoint = {
    x: number;
    /** The weekly line's height at this point, in viewBox units; null when there is none. */
    weeklyY: number | null;
    weeklyX: number;
    column: { x: number; y: number; width: number; height: number } | null;
    tooltip: { when: string; rows: { value: string; label: string; swatch: 'column' | 'weekly' }[]; limit: string | null; columnIsHigh: boolean };
};

export type ChartModel = {
    viewBox: string;
    layout: ChartLayout;
    hasFiveHour: boolean;
    top: number;
    bottom: number;
    nowX: number;
    futureWidth: number;
    rightX: number;
    grid: { y: number; textY: number; label: string }[];
    boundaries: number[];
    labels: { x: number; anchor: 'start' | 'middle' | 'end'; text: string; bold: boolean }[];
    linePath: string;
    areaPath: string;
    projection: { path: string; endX: number; endY: number } | null;
    peaks: { x: number; y: number; labelY: number; label: string }[];
    columns: { x: number; y: number; width: number; height: number; isHigh: boolean; isLive: boolean }[];
    thresholdWeeklyY: number;
    thresholdFiveY: number;
    highColor: string;
    lowColor: string;
    snaps: SnapPoint[];
    ariaLabel: string;
};

export const highColor = (threshold: Threshold): string => (threshold >= 90 ? 'var(--fail)' : 'var(--warn)');
export const LOW_COLOR = 'color-mix(in oklab, var(--text-3) 50%, var(--panel))';

const round1 = (value: number): number => Math.round(value * 10) / 10;

/** The chart of one account over its last five weekly windows, in viewBox units. Null when there is no week to draw. */
export function chartModel(account: UsageAccount, threshold: Threshold, now: number, layout: ChartLayout): ChartModel | null {
    const lastWeek = account.weeks.at(-1);

    if (lastWeek === undefined) {
        return null;
    }

    const hasFiveHour = account.hasFiveHour && account.windows.length > 0;
    const rangeEnd = parse(lastWeek.endsAt);
    const rangeStart = rangeEnd - 35 * DAY;
    const plotWidth = layout.width - layout.left - layout.right;
    const rightX = layout.width - layout.right;
    const t0 = Math.min(now, rangeEnd);
    const X = (time: number): number => round1(layout.left + ((Math.min(Math.max(time, rangeStart), rangeEnd) - rangeStart) / (35 * DAY)) * plotWidth);
    const weeklyY = (value: number): number => round1(layout.weeklyBottom - (Math.min(100, value) / 100) * (layout.weeklyBottom - layout.weeklyTop));
    const fiveY = (value: number): number => round1(layout.fiveBottom - (Math.min(100, value) / 100) * (layout.fiveBottom - layout.fiveTop));
    const fiveHeight = layout.fiveBottom - layout.fiveTop;
    const bottom = hasFiveHour ? layout.fiveBottom + 6 : layout.weeklyBottom + 6;
    const axis = hasFiveHour ? layout.axis : layout.weeklyBottom + 20;
    const nowX = X(t0);
    const series = account.weeklySeries.map((point) => ({ time: parse(point.at), percent: point.percent })).filter((point) => point.time >= rangeStart && point.time <= rangeEnd);

    // The weekly line: each week climbs from its first reading, holds until the reset and drops to 0.
    let linePath = '';
    let areaPath = '';

    account.weeks.forEach((week, index) => {
        const start = parse(week.startsAt);
        const end = parse(week.endsAt);
        const points = series.filter((point) => point.time >= start && point.time <= end);

        if (points.length === 0) {
            return;
        }

        const coordinates: [number, number][] = [];
        let previous: { time: number; percent: number } | null = null;

        for (const point of points) {
            if (previous !== null && point.time - previous.time > 12 * HOUR) {
                coordinates.push([X(point.time - 1), weeklyY(previous.percent)]);
            }

            coordinates.push([X(point.time), weeklyY(point.percent)]);
            previous = point;
        }

        const last = points[points.length - 1];
        const holdTo = week.isCurrent || end > now ? t0 : end;
        coordinates.push([X(holdTo), weeklyY(last.percent)]);

        const d = coordinates.map(([x, y]) => `${x} ${y}`).join(' L ');
        linePath += `${linePath === '' ? 'M' : index > 0 ? ` L ${X(start)} ${weeklyY(0)} L` : ' L'} ${d}`;
        areaPath += `M ${coordinates[0][0]} ${weeklyY(0)} L ${d} L ${coordinates[coordinates.length - 1][0]} ${weeklyY(0)} Z `;
    });

    const currentWeek = account.weeks.find((week) => week.isCurrent);
    const currentWeekly = account.current.sevenDay;
    let projection: ChartModel['projection'] = null;

    if (currentWeek !== undefined && currentWeekly !== null && account.pace !== null && !currentWeekly.isReset) {
        const runsOut = account.pace.runsOutAt !== null ? parse(account.pace.runsOutAt) : null;
        const endX = runsOut !== null ? X(runsOut) : X(rangeEnd);
        const endY = runsOut !== null ? weeklyY(100) : weeklyY(account.pace.endPercent ?? currentWeekly.percent);
        projection = { path: `M ${nowX} ${weeklyY(currentWeekly.percent)} L ${endX} ${endY}`, endX, endY };
    }

    const peaks = account.weeks.flatMap((week) => {
        const points = series.filter((point) => point.time >= parse(week.startsAt) && point.time <= parse(week.endsAt));
        const best = points.reduce<{ time: number; percent: number } | null>((top, point) => (top === null || point.percent >= top.percent ? point : top), null);

        return best === null ? [] : [{ x: X(best.time), y: weeklyY(best.percent), labelY: weeklyY(best.percent) - 9, label: `${week.peak}%` }];
    });

    const columnWidth = Math.max(1.2, ((5 * HOUR) / (35 * DAY)) * plotWidth - layout.columnGap);
    const windows = hasFiveHour ? account.windows : [];
    const columns = windows.map((window) => {
        const height = Math.max(1, (Math.min(100, window.peak) / 100) * fiveHeight);

        return { x: X(parse(window.startsAt)), y: round1(layout.fiveBottom - height), width: round1(columnWidth), height: round1(height), isHigh: window.peak >= threshold, isLive: parse(window.endsAt) > now };
    });

    const labels: ChartModel['labels'] = account.weeks
        .map((week, index) => ({ x: X(parse(week.startsAt)), anchor: (index === 0 ? 'start' : 'middle') as 'start' | 'middle', text: shortDate(parse(week.startsAt)), bold: false }))
        .filter((label, index) => index === 0 || Math.abs(label.x - nowX) > layout.fontSize * 4.5);

    if (rightX - nowX > layout.fontSize * 5.5) {
        labels.push({ x: rightX, anchor: 'end', text: shortDate(rangeEnd), bold: false });
    }

    labels.push({ x: nowX, anchor: 'middle', text: 'Now', bold: true });

    const snaps: SnapPoint[] = hasFiveHour
        ? windows.map((window, index) => snapForWindow(window, columns[index], threshold, now, X, weeklyY, columnWidth))
        : series.map((point) => ({
              x: X(point.time),
              weeklyX: X(point.time),
              weeklyY: weeklyY(point.percent),
              column: null,
              tooltip: { when: `${weekdayName(point.time)} ${shortDate(point.time)}, ${clockTime(point.time)}`, rows: [{ value: `${point.percent}%`, label: 'Weekly use', swatch: 'weekly' }], limit: null, columnIsHigh: false },
          }));

    return {
        viewBox: `0 0 ${layout.width} ${hasFiveHour ? layout.height : layout.weeklyBottom + 28}`,
        layout: { ...layout, axis },
        hasFiveHour,
        top: layout.weeklyTop - 6,
        bottom,
        nowX,
        futureWidth: round1(rightX - nowX),
        rightX,
        grid: [0, 50, 100].flatMap((value) => (hasFiveHour ? [weeklyY(value), fiveY(value)] : [weeklyY(value)]).map((y) => ({ y, textY: y + 3.5, label: value === 100 ? '100%' : String(value) }))),
        boundaries: account.weeks.slice(1).map((week) => X(parse(week.startsAt))),
        labels,
        linePath,
        areaPath,
        projection,
        peaks,
        columns,
        thresholdWeeklyY: weeklyY(threshold),
        thresholdFiveY: fiveY(threshold),
        highColor: highColor(threshold),
        lowColor: LOW_COLOR,
        snaps,
        ariaLabel: `${account.name}, last 5 weeks. Weekly peaks, oldest first: ${account.weeks.map((week) => `${week.peak}%`).join(', ')}. ${hasFiveHour ? `${windows.filter((window) => window.peak >= threshold).length} of ${windows.length} five-hour windows ${thresholdText(threshold)}. ` : 'This plan has no 5-hour limit. '}The table below lists every week.`,
    };
}

function snapForWindow(window: UsageWindow, column: { x: number; y: number; height: number }, threshold: Threshold, now: number, X: (time: number) => number, weeklyY: (value: number) => number, columnWidth: number): SnapPoint {
    const start = parse(window.startsAt);
    const end = parse(window.endsAt);
    const isLive = end > now;
    const sameDay = weekdayName(start) === weekdayName(end);
    const rows: SnapPoint['tooltip']['rows'] = [{ value: `${window.peak}%`, label: isLive ? '5-hour use so far' : '5-hour peak', swatch: 'column' }];

    if (window.weeklyAfter !== null) {
        rows.push({ value: `${window.weeklyAfter}%`, label: 'Weekly use after it', swatch: 'weekly' });
    }

    return {
        x: round1(column.x + columnWidth / 2),
        weeklyX: X(Math.min(parse(window.lastReadAt), now)),
        weeklyY: window.weeklyAfter === null ? null : weeklyY(window.weeklyAfter),
        column: { x: round1(column.x - 1.5), y: round1(column.y - 1.5), width: round1(columnWidth + 3), height: round1(column.height + 1.5) },
        tooltip: {
            when: `${weekdayName(start)} ${shortDate(start)}, ${clockTime(start)} to ${isLive ? 'now' : `${sameDay ? '' : `${weekdayName(end)} `}${clockTime(end)}`}`,
            rows,
            limit: window.limitReached ? `5-hour limit reached.${window.waitMinutes > 0 ? ` Work waited ${formatSpan(window.waitMinutes)}.` : ''}` : null,
            columnIsHigh: window.peak >= threshold,
        },
    };
}

/** The snap point nearest to an x position of the chart, or -1 when there is none. */
export function nearestSnap(snaps: { x: number }[], x: number): number {
    let best = -1;

    snaps.forEach((snap, index) => {
        if (best === -1 || Math.abs(snap.x - x) < Math.abs(snaps[best].x - x)) {
            best = index;
        }
    });

    return best;
}

// ---------------------------------------------------------------------- cover

/** The clock time a cover lasts until, as the dialog and the callouts say it: "14:30", or "Sat 01:00" on another day. */
export function coverUntilText(until: string, now: number): string {
    const at = parse(until);
    const sameDay = new Date(at).toDateString() === new Date(now).toDateString();

    return sameDay ? clockTime(at) : `${weekdayName(at)} ${clockTime(at)}`;
}

/** A one-line summary of an account's use for the cover dialog, e.g. "5-hour 18% · weekly 53% · Fable 64%". */
export function usageSummary(account: UsageAccount, now: number): string {
    const views = meterViews(account, now);

    if (views.length === 0) {
        return 'No reading yet';
    }

    return views.map((view) => `${{ five_hour: '5-hour', seven_day: 'weekly', fable: 'Fable' }[view.key]} ${view.percent}%`).join(' · ').replace(/^./, (first) => first.toUpperCase());
}
