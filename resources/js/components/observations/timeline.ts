import type { ObservationRow, ObservationWeek } from '@/types/observations';

/** One line of the timeline: the newest observation, and the ones that repeat its decision on the same day. */
export type TimelineEntry = { key: string; latest: ObservationRow; rows: ObservationRow[] };

export type TimelineDay = { key: string; date: Date; entries: TimelineEntry[] };

export type WeekDay = { key: string; date: Date; acted: number; declined: number };

/** The local calendar day, so a day on the page is the viewer's own. */
export function dayKey(date: Date): string {
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
}

/**
 * Days with their entries, newest first. Times that Yak took no action fold into one entry when the repository, the
 * reason and what they point at are the same. An opened thread always keeps its own entry.
 */
export function timelineOf(rows: ObservationRow[]): TimelineDay[] {
    const days = new Map<string, TimelineDay>();
    const entries = new Map<string, TimelineEntry>();

    for (const row of rows) {
        const date = new Date(row.createdAt);
        const day = dayKey(date);

        if (!days.has(day)) {
            days.set(day, { key: day, date, entries: [] });
        }

        // Without a thread to point at, email and Sentry rows are separate stories: only the reason is shared.
        const about = row.taskId ?? (['ci', 'previews'].includes(row.sourceGroup) ? 'shared' : row.title);
        const key = row.outcome === 'acted' ? `${day}|${row.id}` : `${day}|${row.repo ?? ''}|${row.sourceGroup}|${row.reason}|${about}`;
        const known = entries.get(key);

        if (known === undefined) {
            const entry = { key, latest: row, rows: [row] };
            entries.set(key, entry);
            days.get(day)?.entries.push(entry);
        } else {
            known.rows.push(row);
        }
    }

    return [...days.values()];
}

/** `5 times` when one thing repeats, `and 2 more` when the entry stands for different things, or null for a single row. */
export function repeatLabel(entry: TimelineEntry): string | null {
    const different = new Set(entry.rows.map((row) => row.title)).size;

    return entry.rows.length === 1 ? null : different === 1 ? `${entry.rows.length} times` : `and ${different - 1} more`;
}

/** Seven local days up to today. An hour before the first one counts on the first, where the viewer's day starts later than the server's. */
export function weekDays(hours: ObservationWeek['hours'], now: Date = new Date()): WeekDay[] {
    const days = Array.from({ length: 7 }, (_, index): WeekDay => {
        const date = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6 + index);

        return { key: dayKey(date), date, acted: 0, declined: 0 };
    });

    for (const hour of hours) {
        const key = dayKey(new Date(hour.at));
        const day = days.find((candidate) => candidate.key === key) ?? (key < days[0].key ? days[0] : days[6]);
        day.acted += hour.acted;
        day.declined += hour.declined;
    }

    return days;
}

/** The moment a local day ends, as the `until` filter takes it. */
export function endOfDay(date: Date): string {
    return new Date(date.getFullYear(), date.getMonth(), date.getDate() + 1).toISOString().replace(/\.\d+Z$/, 'Z');
}

/** The clock time of a moment, in the viewer's locale. */
export function clock(iso: string): string {
    return new Date(iso).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
}

/** The time of a follow-up: the clock on the day of the row it belongs to, else the day too (`Today 1:59 PM`, `Dec 11 1:59 PM`). */
export function followUpWhen(iso: string, parentIso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    if (dayKey(date) === dayKey(new Date(parentIso))) {
        return clock(iso);
    }

    const day = dayKey(date) === dayKey(now)
        ? 'Today'
        : date.toLocaleDateString('en-US', date.getFullYear() === now.getFullYear() ? { month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' });

    return `${day} ${clock(iso)}`;
}

/** What a link to the source reads as: the kind of page on GitHub, else the kind of source, else the source's own name. */
export function sourceLinkLabel(sourceGroup: string, url: string, sourceLabel: string): string {
    let path = '';

    try {
        const link = new URL(url);
        path = link.hostname === 'github.com' ? link.pathname : '';
    } catch {
        path = '';
    }

    if (/^\/[^/]+\/[^/]+\/pull\/\d+/.test(path)) {
        return 'Pull request';
    }

    if (/^\/[^/]+\/[^/]+\/actions\/runs\/\d+\/job\/\d+/.test(path)) {
        return 'GitHub job';
    }

    return sourceGroup === 'sentry' ? 'Sentry issue' : sourceGroup === 'previews' ? 'Preview' : sourceLabel;
}
