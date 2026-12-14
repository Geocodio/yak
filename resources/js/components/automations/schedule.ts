import type { AutomationSchedule } from '@/types/automations';

/** Who looks: their time zone, and the locale that decides between a 12-hour and a 24-hour clock. Without a locale it is the one of the browser. */
export type Viewer = { zone: string; locale?: string };

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;
const DAY_NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
export const EVERY_DAY = [1, 2, 3, 4, 5, 6, 7];
export const WEEKDAYS = [1, 2, 3, 4, 5];

const two = (value: number): string => String(value).padStart(2, '0');

export function homeZone(): string {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC';
}

export function isTwelveHour(locale?: string): boolean {
    return new Intl.DateTimeFormat(locale, { hour: 'numeric' }).resolvedOptions().hour12 === true;
}

/** `08:30`, as a schedule stores it, in minutes after midnight. */
export function toMinutes(at: string | undefined): number {
    const [hours, minutes] = (at ?? '09:00').split(':').map(Number);

    return hours * 60 + minutes;
}

export function toAt(minutes: number): string {
    return `${two(Math.floor(minutes / 60))}:${two(minutes % 60)}`;
}

/** What stands in the time field. AM and PM are buttons next to it. */
export function typedTime(minutes: number, hasHalves: boolean): string {
    return hasHalves ? `${Math.floor(minutes / 60) % 12 || 12}:${two(minutes % 60)}` : toAt(minutes);
}

/**
 * Reads 8:30, 8.30, 830, 8, 8p, 8:30 pm and 20:30 on both clocks. On a 12-hour clock a bare time keeps the half of
 * the day of `current`. Null when it is not a time.
 */
export function parseTime(text: string, current: number, hasHalves: boolean): number | null {
    const match = /^(\d{1,2}?)[:.]?(\d{2})?\s*(?:([ap])\.?(?:m\.?)?)?$/.exec(text.trim().toLowerCase());
    if (match === null) {
        return null;
    }
    const half = match[3];
    const minutes = Number(match[2] ?? 0);
    let hours = Number(match[1]);
    if (minutes > 59 || hours > 23 || (half !== undefined && (hours < 1 || hours > 12))) {
        return null;
    }
    if (half !== undefined) {
        hours = (hours % 12) + (half === 'p' ? 12 : 0);
    } else if (hasHalves && hours >= 1 && hours <= 12) {
        hours = (hours % 12) + (current >= 720 ? 12 : 0);
    }

    return hours * 60 + minutes;
}

/** The names of the halves of the day, like AM and PM. */
export function halfNames(locale?: string): [string, string] {
    const name = (hour: number) => new Intl.DateTimeFormat(locale, { hour: 'numeric', hour12: true, timeZone: 'UTC' }).formatToParts(new Date(Date.UTC(2026, 0, 5, hour))).find((part) => part.type === 'dayPeriod')?.value;

    return [name(9) ?? 'AM', name(21) ?? 'PM'];
}

export function clockText(minutes: number, locale?: string): string {
    return new Intl.DateTimeFormat(locale, { timeStyle: 'short', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 5, 0, minutes)));
}

/** The label under the day strip: `6 AM` or `06`. */
export function hourMark(minutes: number, locale?: string): string {
    return isTwelveHour(locale) ? new Intl.DateTimeFormat(locale, { hour: 'numeric', timeZone: 'UTC' }).format(new Date(Date.UTC(2026, 0, 5, 0, minutes))) : two(Math.floor(minutes / 60));
}

/** The days a schedule runs on, Monday is 1. `dayOfWeek` is the single day of a schedule that was saved with one. */
export function daysOf(schedule: AutomationSchedule): number[] {
    if (schedule.every === 'day') {
        return EVERY_DAY;
    }

    return schedule.every === 'weekday' ? WEEKDAYS : (schedule.daysOfWeek ?? [schedule.dayOfWeek ?? 1]);
}

function ordinal(day: number): string {
    const ending = day > 10 && day < 14 ? 'th' : ({ 1: 'st', 2: 'nd', 3: 'rd' }[day % 10] ?? 'th');

    return `${day}${ending}`;
}

/** `Every weekday at 08:30`, in the clock of the locale. */
export function scheduleText(schedule: AutomationSchedule, locale?: string): string {
    const minutes = toMinutes(schedule.at);
    if (schedule.every === 'hour') {
        const past = minutes % 60;

        return past === 0 ? 'Every hour, on the hour' : `Every hour, ${past} ${past === 1 ? 'minute' : 'minutes'} past`;
    }
    const time = clockText(minutes, locale);
    if (schedule.every === 'month') {
        return `On the ${ordinal(schedule.dayOfMonth ?? 1)} of every month at ${time}`;
    }
    const days = daysOf(schedule);
    const names = days.map((day) => DAY_NAMES[day - 1]);
    const which = days.length === 7 ? 'day' : days.join() === WEEKDAYS.join() ? 'weekday' : names.length === 1 ? names[0] : `${names.slice(0, -1).join(', ')} and ${names.at(-1)}`;

    return `Every ${which} at ${time}`;
}

/** The clock on the wall of a zone, as if it were UTC, so days and hours can be counted. */
function wall(time: number, zone: string): number {
    const parts = Object.fromEntries(
        new Intl.DateTimeFormat('en-GB', { timeZone: zone, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric' }).formatToParts(time).map((part) => [part.type, Number(part.value)]),
    );

    return Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute);
}

function fromWall(wallTime: number, zone: string): number {
    const first = wallTime - (wall(wallTime, zone) - wallTime);

    const second = first + (wallTime - wall(first, zone));

    // A time that the clock skips has no match, and runs after the gap.
    return wall(second, zone) === wallTime ? second : Math.max(first, second);
}

/** The next runs. The server has the last word; this is what the person sees while they pick. */
export function nextRuns(schedule: AutomationSchedule, zone: string, now: number, count = 3): Date[] {
    const minutes = toMinutes(schedule.at);
    const startOfMinute = Math.floor(now / MINUTE) * MINUTE;
    const runs: Date[] = [];

    if (schedule.every === 'hour') {
        const offset = wall(startOfMinute, zone) - startOfMinute;
        let run = Math.floor((now + offset) / HOUR) * HOUR - offset + (minutes % 60) * MINUTE;
        for (; runs.length < count; run += HOUR) {
            if (run > now) {
                runs.push(new Date(run));
            }
        }

        return runs;
    }

    const today = Math.floor(wall(startOfMinute, zone) / DAY) * DAY;
    const days = daysOf(schedule);
    // Four months hold three runs of any schedule.
    for (let day = today; runs.length < count && day < today + 125 * DAY; day += DAY) {
        const date = new Date(day);
        if (schedule.every === 'month' ? date.getUTCDate() !== (schedule.dayOfMonth ?? 1) : !days.includes(date.getUTCDay() || 7)) {
            continue;
        }
        const run = fromWall(day + minutes * MINUTE, zone);
        if (run > now) {
            runs.push(new Date(run));
        }
    }

    return runs;
}

/** `Tomorrow 08:30`, in the time of the viewer. */
export function runText(run: Date, viewer: Viewer, now: number): string {
    const days = Math.floor(wall(run.getTime(), viewer.zone) / DAY) - Math.floor(wall(now, viewer.zone) / DAY);
    const day = days === 0 ? 'Today' : days === 1 ? 'Tomorrow' : new Intl.DateTimeFormat(viewer.locale, { timeZone: viewer.zone, ...(days < 7 ? { weekday: 'long' } : { weekday: 'short', day: 'numeric', month: 'short' }) }).format(run);

    return `${day} ${new Intl.DateTimeFormat(viewer.locale, { timeStyle: 'short', timeZone: viewer.zone }).format(run)}`;
}

/** Whether the clock of the schedule differs from the one of the viewer, now or in the other half of the year. Two zones with the same clock are no difference to a person. */
export function isElsewhere(schedule: AutomationSchedule, zone: string | null, viewer: Viewer, now: number): boolean {
    if (zone === null || zone === viewer.zone) {
        return false;
    }

    return [now, now + 182 * DAY].some((time) => {
        const difference = wall(time, zone) - wall(time, viewer.zone);

        return (schedule.every === 'hour' ? difference % HOUR : difference) !== 0;
    });
}

/** `America/New_York` is `New York` to a person. */
export function cityOf(zone: string): string {
    return (zone.split('/').at(-1) ?? zone).replaceAll('_', ' ');
}

/** When an automation starts, in words. The zone is named only when its clock is not the one of the viewer. */
export function whenText(row: { triggerText: string | null; schedule: AutomationSchedule | null; timezone: string | null }, viewer: Viewer = { zone: homeZone() }, now: number = Date.now()): string {
    if (row.triggerText !== null) {
        return row.triggerText;
    }
    if (row.schedule === null) {
        return 'Not set yet';
    }
    const text = scheduleText(row.schedule, viewer.locale);
    if (row.timezone === null || !isElsewhere(row.schedule, row.timezone, viewer, now)) {
        return text;
    }
    const next = nextRuns(row.schedule, row.timezone, now, 1)[0];

    return `${text} in ${cityOf(row.timezone)}${next ? ` (${new Intl.DateTimeFormat(viewer.locale, { timeStyle: 'short', timeZone: viewer.zone }).format(next)} for you)` : ''}`;
}
