/** A snooze for days ends at this hour of the day, on the clock of the person. */
const WAKE_HOUR = 9;
const MAX_YEARS = 5;
const MINUTE = 60_000;
const DAY = 86_400_000;
const WEEKDAYS = ['sunday', 'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday'];
const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];

export type SnoozeChoice = { key: string; label: string; until: Date };

const at = (year: number, month: number, day: number): Date => new Date(year, month, day, WAKE_HOUR);
const inDays = (now: Date, days: number): Date => at(now.getFullYear(), now.getMonth(), now.getDate() + days);
/** The next such weekday, never today. */
const onWeekday = (now: Date, weekday: number): Date => inDays(now, (weekday - now.getDay() + 7) % 7 || 7);
/** The day a name or the start of one stands for, from three letters on; -1 for none. */
const named = (names: string[], text: string): number => (text.length < 3 ? -1 : names.findIndex((name) => name.startsWith(text)));

function inMonths(now: Date, months: number): Date {
    // A month without this day gives its last one.
    const last = new Date(now.getFullYear(), now.getMonth() + months + 1, 0).getDate();

    return at(now.getFullYear(), now.getMonth() + months, Math.min(now.getDate(), last));
}

/** The date, or null for one that the calendar does not have, such as February 30. */
function onDate(year: number, month: number, day: number): Date | null {
    const date = at(year, month, day);

    return date.getMonth() === month && date.getDate() === day ? date : null;
}

/** What a person typed as a time: "1 hour", "3 days", "next tuesday", "jan 12" or "2027-01-12". Null when there is none in it. */
export function parseDay(text: string, now: Date = new Date()): Date | null {
    const words = text.trim().toLowerCase().replaceAll(/,|\.(?!\d)/g, '').replaceAll(/\s+/g, ' ').replace(/^(?:until|in|for|on) /, '');

    if (words === 'today' || words === 'yesterday' || words === 'tomorrow') {
        return inDays(now, { yesterday: -1, today: 0, tomorrow: 1 }[words]);
    }
    if (words === 'next week') {
        return onWeekday(now, 1);
    }
    if (words === 'next month') {
        return at(now.getFullYear(), now.getMonth() + 1, 1);
    }

    const clock = /^(\d{1,4}|an?) ?(?:(h|hrs?|hours?)|m|mins?|minutes?)$/.exec(words);
    if (clock !== null) {
        const amount = /^\d/.test(clock[1]) ? Number(clock[1]) : 1;

        return new Date(now.getTime() + amount * (clock[2] === undefined ? 1 : 60) * MINUTE);
    }

    const span = /^(\d{1,4}|an?) ?(d|days?|w|weeks?|months?|y|years?)?$/.exec(words);
    if (span !== null && (span[2] !== undefined || /^\d/.test(span[1]))) {
        const amount = /^\d/.test(span[1]) ? Number(span[1]) : 1;
        const unit = (span[2] ?? 'd')[0];

        return unit === 'd' || unit === 'w' ? inDays(now, amount * (unit === 'w' ? 7 : 1)) : inMonths(now, amount * (unit === 'y' ? 12 : 1));
    }

    const iso = /^(\d{4})-(\d{2})-(\d{2})$/.exec(words);
    if (iso !== null) {
        return onDate(Number(iso[1]), Number(iso[2]) - 1, Number(iso[3]));
    }

    const weekday = named(WEEKDAYS, words.replace(/^(?:next|this) /, ''));
    if (weekday !== -1) {
        return onWeekday(now, weekday);
    }

    const date = /^([a-z]+) (\d{1,2})(?:st|nd|rd|th)?(?: (\d{4}))?$/.exec(words) ?? /^(\d{1,2})(?:st|nd|rd|th)? ([a-z]+)(?: (\d{4}))?$/.exec(words);
    if (date === null) {
        return null;
    }
    const [monthName, day] = /^\d/.test(date[1]) ? [date[2], Number(date[1])] : [date[1], Number(date[2])];
    const month = named(MONTHS, monthName);
    if (month === -1) {
        return null;
    }
    if (date[3] !== undefined) {
        return onDate(Number(date[3]), month, day);
    }
    const thisYear = onDate(now.getFullYear(), month, day);

    // A day without a year is the next one there is.
    return thisYear !== null && thisYear >= inDays(now, 0) ? thisYear : onDate(now.getFullYear() + 1, month, day);
}

/** Can a thread sleep until this moment? Later than now, and not further ahead than the server takes. */
export function isSnoozable(until: Date, now: Date = new Date()): boolean {
    return until > now && until < at(now.getFullYear() + MAX_YEARS, now.getMonth(), now.getDate());
}

/** What the menu offers: the usual days while nothing is typed, else the day in the text, or why there is none. */
export function snoozeChoices(text: string, now: Date = new Date()): { choices: SnoozeChoice[]; problem: string | null } {
    if (text.trim() === '') {
        const usual = ['Tomorrow', '3 days', 'Next week', '2 weeks', 'Next month'].map((label) => ({ key: label.toLowerCase().replace(' ', '-'), label: /^\d/.test(label) ? `In ${label}` : label, until: parseDay(label, now) as Date }));

        return { choices: usual.sort((a, b) => a.until.getTime() - b.until.getTime()), problem: null };
    }

    const until = parseDay(text, now);
    if (until === null) {
        return { choices: [], problem: 'No time in that. Try “1 hour”, “friday” or “jan 12”.' };
    }

    return isSnoozable(until, now) ? { choices: [{ key: 'typed', label: until.toLocaleDateString('en-US', { weekday: 'long' }), until }], problem: null } : { choices: [], problem: OUT_OF_RANGE };
}

export const OUT_OF_RANGE = 'Pick a later time, within five years.';

export const snoozeTime = (until: Date): string => until.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });

/** Does it end at the usual hour, which `snoozeDay` leaves out? */
export const isAtWakeHour = (until: Date): boolean => until.getHours() === WAKE_HOUR && until.getMinutes() === 0;

/** `Tue, Dec 29`, with the year once the day alone could be taken for a nearer one. Another hour than the usual one is named too: `Tue, Dec 29, 1:30 AM`, or only `3:30 PM` for today. */
export function snoozeDay(until: Date, now: Date = new Date()): string {
    if (!isAtWakeHour(until) && until.toDateString() === now.toDateString()) {
        return snoozeTime(until);
    }

    const day = until.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', ...(until.getTime() - now.getTime() > 330 * DAY && { year: 'numeric' }) });

    return isAtWakeHour(until) ? day : `${day}, ${snoozeTime(until)}`;
}
