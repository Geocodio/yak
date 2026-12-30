const EMPTY = '–';

/** The time of day in the clock of the browser: `2:05 PM` or `14:05`. */
export function clockTime(at: string | number | Date): string {
    return new Date(at).toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' });
}

/**
 * Human duration from milliseconds: `830ms`, `12.4s`, `4m 12s`, `2h 05m`, `3.1d`.
 */
export function formatMs(ms: number | null): string {
    if (ms === null || !Number.isFinite(ms)) {
        return EMPTY;
    }

    const abs = Math.max(0, ms);

    if (abs < 1000) {
        return `${Math.round(abs)}ms`;
    }

    if (abs < 60_000) {
        return `${(abs / 1000).toFixed(1)}s`;
    }

    if (abs < 3_600_000) {
        const minutes = Math.floor(abs / 60_000);
        const seconds = Math.round((abs % 60_000) / 1000);

        return seconds === 0 ? `${minutes}m` : `${minutes}m ${seconds}s`;
    }

    if (abs < 86_400_000) {
        const hours = Math.floor(abs / 3_600_000);
        const minutes = Math.round((abs % 3_600_000) / 60_000);

        return `${hours}h ${String(minutes).padStart(2, '0')}m`;
    }

    return `${(abs / 86_400_000).toFixed(1)}d`;
}

export function formatCount(n: number | null): string {
    if (n === null || !Number.isFinite(n)) {
        return EMPTY;
    }

    return n.toLocaleString('en-US', { maximumFractionDigits: 1 });
}

/** Any measured number: like a count, but a small one such as a rate of 0.0042 keeps its digits. */
export function formatNumber(n: number | null): string {
    return n !== null && Math.abs(n) < 100 ? n.toLocaleString('en-US', { maximumSignificantDigits: 3 }) : formatCount(n);
}

export function formatUsd(n: number | null, digits = 2): string {
    if (n === null || !Number.isFinite(n)) {
        return EMPTY;
    }

    return `$${n.toLocaleString('en-US', { minimumFractionDigits: digits, maximumFractionDigits: digits })}`;
}

export function formatPct(n: number | null): string {
    if (n === null || !Number.isFinite(n)) {
        return EMPTY;
    }

    return `${n.toLocaleString('en-US', { maximumFractionDigits: 1 })}%`;
}

/**
 * `2026-09-12` (or any ISO date) → `Sep 12`. Date-only strings are parsed
 * as local midnight so the label never slips a day across time zones.
 */
export function formatDay(iso: string): string {
    const date = /^\d{4}-\d{2}-\d{2}$/.test(iso) ? new Date(`${iso}T00:00:00`) : new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
}

/** ISO timestamp → `Sep 12 14:00`. */
export function formatHour(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    const day = date.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    const time = date.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', hour12: false });

    return `${day} ${time}`;
}

/** ISO timestamp → age relative to now: `just now`, `42s ago`, `5m ago`, `3h ago`, `2d ago`. */
export function formatAgo(iso: string, now: number = Date.now()): string {
    const time = new Date(iso).getTime();

    if (Number.isNaN(time)) {
        return iso;
    }

    const seconds = Math.max(0, Math.floor((now - time) / 1000));

    if (seconds < 5) {
        return 'just now';
    }

    if (seconds < 60) {
        return `${seconds}s ago`;
    }

    if (seconds < 3600) {
        return `${Math.floor(seconds / 60)}m ago`;
    }

    if (seconds < 86_400) {
        return `${Math.floor(seconds / 3600)}h ago`;
    }

    return `${Math.floor(seconds / 86_400)}d ago`;
}

/**
 * Long-form elapsed time: `just now`, `5 minutes ago`, `3 hours ago`, `2 days ago`.
 */
export function formatAgoLong(iso: string, now: number = Date.now()): string {
    const time = new Date(iso).getTime();

    if (Number.isNaN(time)) {
        return iso;
    }

    const minutes = Math.floor(Math.max(0, now - time) / 60_000);
    const unit = (count: number, noun: string) => `${count} ${noun}${count === 1 ? '' : 's'} ago`;

    if (minutes < 1) {
        return 'just now';
    }

    if (minutes < 60) {
        return unit(minutes, 'minute');
    }

    if (minutes < 1440) {
        return unit(Math.floor(minutes / 60), 'hour');
    }

    return unit(Math.floor(minutes / 1440), 'day');
}

/**
 * Human file size: `812 B`, `14 KB`, `2.4 MB`, `128 GB`, `1.8 TB`.
 */
export function formatBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    if (bytes < 1024 * 1024) {
        return `${Math.round(bytes / 1024)} KB`;
    }

    const units = ['MB', 'GB', 'TB'];
    let size = bytes / (1024 * 1024);
    let unit = 0;

    while (size >= 1024 && unit < units.length - 1) {
        size /= 1024;
        unit++;
    }

    return `${size < 10 ? size.toFixed(1) : Math.round(size)} ${units[unit]}`;
}

/** ISO timestamp → a clock time for today, `Yesterday 4:12 PM` for yesterday, `Nov 3 4:12 PM` before that, with the year (`Nov 3, 2025 4:12 PM`) in another year. */
export function formatWhen(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    const time = date.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    const yesterday = new Date(now);
    yesterday.setDate(now.getDate() - 1);

    if (date.toDateString() === now.toDateString()) {
        return time;
    }

    if (date.toDateString() === yesterday.toDateString()) {
        return `Yesterday ${time}`;
    }

    const dayOptions: Intl.DateTimeFormatOptions = date.getFullYear() === now.getFullYear() ? { month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' };

    return `${date.toLocaleDateString('en-US', dayOptions)} ${time}`;
}

/** ISO timestamp → `Friday, December 4, 2026 at 9:16 PM · 2 hours ago`, the full hover label for a short clock time. */
export function formatFullTimestamp(iso: string, now: number = Date.now()): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return `${date.toLocaleString('en-US', { dateStyle: 'full', timeStyle: 'short' })} · ${formatAgoLong(iso, now)}`;
}

/** ISO timestamp → `Today`, `Yesterday`, `Wednesday, Dec 2`, or `Wednesday, Dec 2, 2025` in another year, by the local calendar day. */
export function formatDayLabel(iso: string, now: Date = new Date()): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    const yesterday = new Date(now);
    yesterday.setDate(now.getDate() - 1);

    if (date.toDateString() === now.toDateString()) {
        return 'Today';
    }

    if (date.toDateString() === yesterday.toDateString()) {
        return 'Yesterday';
    }

    const options: Intl.DateTimeFormatOptions = { weekday: 'long', month: 'short', day: 'numeric' };

    return date.toLocaleDateString('en-US', date.getFullYear() === now.getFullYear() ? options : { ...options, year: 'numeric' });
}
