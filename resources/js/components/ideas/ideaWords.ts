import type { Idea, IdeaRest } from '@/types/ideas';
import { formatAgoLong } from '../../lib/format.ts';

const DAY = 86_400_000;
const two = (value: number): string => String(value).padStart(2, '0');
const localDay = (date: Date): string => `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}`;
const dateOf = (day: string): Date => new Date(`${day}T00:00:00`);

/** The days the choices stand for, counted on the calendar of the person who looks. */
export function restDays(now: Date = new Date()): { tomorrow: string; nextWeek: string; nextMonth: string } {
    const inDays = (days: number) => localDay(new Date(now.getFullYear(), now.getMonth(), now.getDate() + days));
    // A month without this day ends the rest on its last day.
    const lastOfNextMonth = new Date(now.getFullYear(), now.getMonth() + 2, 0).getDate();

    return { tomorrow: inDays(1), nextWeek: inDays(7), nextMonth: localDay(new Date(now.getFullYear(), now.getMonth() + 1, Math.min(now.getDate(), lastOfNextMonth))) };
}

/** `2027-03-01` as `March 1`, with the year when it is another one. */
export function dayWords(day: string, now: Date = new Date()): string {
    const date = dateOf(day);

    return date.toLocaleDateString('en-US', { month: 'long', day: 'numeric', ...(date.getFullYear() === now.getFullYear() ? {} : { year: 'numeric' }) });
}

export function restWords(rest: Pick<IdeaRest, 'until' | 'isMine' | 'byName'>, now: Date = new Date()): string {
    if (rest.until !== null) {
        return `Rests until ${dayWords(rest.until, now)}`;
    }

    return rest.isMine || rest.byName === null ? 'Rests until you open it' : `Rests until ${firstName(rest.byName)} opens it`;
}

/** The line above an idea whose day came. */
export function awakeWords(rest: IdeaRest, now: Date = new Date()): string {
    const who = rest.isMine ? 'You' : rest.byName === null ? 'Somebody' : firstName(rest.byName);
    const day = rest.until === null || rest.until === localDay(now) ? 'today' : `on ${dayWords(rest.until, now)}`;

    return `${who} asked to see this again ${day}.`;
}

/** How long it rested, in the largest unit that fits. */
export function restedWords(since: string, now: Date = new Date()): string {
    const days = Math.floor((now.getTime() - Date.parse(since)) / DAY);
    const count = (amount: number, unit: string) => `Rested for ${amount} ${unit}${amount === 1 ? '' : 's'}`;

    if (days < 1) {
        return 'Rested for less than a day';
    }

    return days < 14 ? count(days, 'day') : days < 61 ? count(Math.floor(days / 7), 'week') : count(Math.floor(days / 30.4), 'month');
}

/** The one short state of a card. What needs a person comes first. */
export function stateWords(idea: Pick<Idea, 'asks' | 'isWorking' | 'isClosed' | 'state' | 'rest' | 'touchedAt'>, now: Date = new Date()): string {
    if (idea.asks !== null) {
        return idea.asks === 'Asks you' ? 'Asks you something' : idea.asks;
    }
    if (idea.isWorking) {
        return 'Yak is working';
    }
    if (idea.state === 'resting' && idea.rest !== null) {
        return restWords(idea.rest, now);
    }

    const ago = formatAgoLong(idea.touchedAt, now.getTime());

    return idea.isClosed ? `Closed, ${ago}` : ago.charAt(0).toUpperCase() + ago.slice(1);
}

export function firstName(name: string): string {
    return name.split(' ')[0];
}
