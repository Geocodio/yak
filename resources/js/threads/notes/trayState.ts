import { isApiResponseNote, isAppNote, isCodeNote, type NoteParts, type ThreadNote } from '../../types/thread-notes.ts';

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
 * else the newest set whose notes are all answered.
 */
export function trayState(notes: ThreadNote[], waitingSendKeys: string[], runningSendKey: string | null): TrayState {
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

    const doneKey = newestKeyWhere(notes, (setNotes) => setNotes.every((note) => note.state === 'done'));

    if (doneKey !== null) {
        const setNotes = notes.filter((note) => note.sendKey === doneKey);

        return { state: 'done', count: setNotes.length, notes: setNotes };
    }

    return { state: 'none', count: 0, notes: [] };
}

/** The places of a set of notes: `on DealCard.tsx` for one note, else `2 on DealCard.tsx, 1 on api.php`, three places at most. A shared file is named by its file name, the running app by `the running app` and an API response by its method and path. */
export function trayWhere(notes: NoteParts[]): string {
    const fileName = (note: NoteParts): string => {
        if (isCodeNote(note)) {
            return note.anchor.path.split('/').pop() ?? note.anchor.path;
        }

        if (isApiResponseNote(note)) {
            return `${note.anchor.method} ${note.anchor.path}`;
        }

        return isAppNote(note) ? 'the running app' : note.anchor.fileName;
    };

    if (notes.length === 1) {
        return `on ${fileName(notes[0])}`;
    }

    const counts = new Map<string, number>();
    notes.forEach((note) => counts.set(fileName(note), (counts.get(fileName(note)) ?? 0) + 1));
    const places = [...counts.entries()].map(([name, count]) => `${count} on ${name}`);

    if (places.length <= PLACES_SHOWN) {
        return places.join(', ');
    }

    return `${places.slice(0, PLACES_SHOWN).join(', ')} and ${places.length - PLACES_SHOWN} more`;
}
