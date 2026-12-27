import type { NoteParts, ThreadNote } from '../../types/thread-notes.ts';
import { placeOf } from './notePlaces.ts';

export type TrayState = { state: 'none' | 'notes' | 'waiting' | 'working' | 'done'; count: number; notes: ThreadNote[] };

/** Places named before the rest are counted. */
const PLACES_SHOWN = 3;

/** `1 note` or `3 notes`. */
export function notesCountLabel(count: number): string {
    return `${count} ${count === 1 ? 'note' : 'notes'}`;
}

function newestKeyWhere(notes: ThreadNote[], matches: (setNotes: ThreadNote[]) => boolean): string | null {
    const keys = [...new Set(notes.flatMap((note) => (note.sendKey === null ? [] : [note.sendKey])))];
    const newest = (key: string): number => Math.max(...notes.filter((note) => note.sendKey === key).map((note) => note.number));

    return keys.filter((key) => matches(notes.filter((note) => note.sendKey === key))).sort((a, b) => newest(b) - newest(a))[0] ?? null;
}

/**
 * What the tray shows: ready notes first, else the newest set still sent (waiting in the queue, or being worked on),
 * else the set that was answered just now, until the tray has shown it.
 */
export function trayState(notes: ThreadNote[], waitingSendKeys: string[], runningSendKey: string | null, answeredSendKey: string | null): TrayState {
    const ready = notes.filter((note) => note.state === 'ready');

    if (ready.length > 0) {
        return { state: 'notes', count: ready.length, notes: ready };
    }

    const sentKey = newestKeyWhere(notes, (setNotes) => setNotes.some((note) => note.state === 'sent'));

    if (sentKey !== null) {
        const setNotes = notes.filter((note) => note.sendKey === sentKey);
        const isWaiting = waitingSendKeys.includes(sentKey) && sentKey !== runningSendKey;

        return { state: isWaiting ? 'waiting' : 'working', count: setNotes.length, notes: setNotes };
    }

    const answered = answeredSendKey === null ? [] : notes.filter((note) => note.sendKey === answeredSendKey);

    if (answered.length > 0 && answered.every((note) => note.state === 'done')) {
        return { state: 'done', count: answered.length, notes: answered };
    }

    return { state: 'none', count: 0, notes: [] };
}

/**
 * The places of a set of notes: `on DealCard.tsx` for one note, else `2 on DealCard.tsx, 1 on api.php`, three places
 * at most. The place on screen is `this page` or `this file`; a page of the running app is `page /contacts`.
 */
export function trayWhere(notes: NoteParts[], hereKey: string | null = null): string {
    // Counted by name, so places that read the same (two responses of one request) are said once.
    const counts = new Map<string, { name: string; count: number }>();

    for (const note of notes) {
        const place = placeOf(note);
        const name = place.key === hereKey ? place.hereLabel.toLowerCase() : place.phrase;
        const entry = counts.get(name) ?? { name, count: 0 };
        entry.count += 1;
        counts.set(name, entry);
    }

    const entries = [...counts.values()];

    if (notes.length === 1) {
        return `on ${entries[0].name}`;
    }

    const places = entries.map(({ name, count }) => `${count} on ${name}`);

    if (places.length <= PLACES_SHOWN) {
        return places.join(', ');
    }

    return `${places.slice(0, PLACES_SHOWN).join(', ')} and ${places.length - PLACES_SHOWN} more`;
}
