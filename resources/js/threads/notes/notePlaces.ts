import { isApiResponseNote, isAppNote, isCodeNote, type NoteParts, type ThreadNote } from '../../types/thread-notes.ts';
import { lineLabel } from './noteRanges.ts';

/**
 * Where a note was left: a key that tells places apart, its heading in the list (`Page /contacts`, `DealCard.tsx`), its
 * name in a sentence (`page /contacts`, `DealCard.tsx`), its bare name (the path or file name) and what "here" is called there.
 */
export type NotePlace = { key: string; heading: string; phrase: string; label: string; hereLabel: string };

/** A place of the list with its notes, in note order. */
export type NoteGroup<Note> = { place: NotePlace; isHere: boolean; notes: Note[] };

/** The place a note was left: the file of a code note, the shared file, the page of the running app or the API response. */
export function placeOf(note: NoteParts): NotePlace {
    if (isCodeNote(note)) {
        const name = note.anchor.path.split('/').pop() ?? note.anchor.path;

        return { key: codePlaceKey(note.anchor.repo, note.anchor.path), heading: name, phrase: name, label: name, hereLabel: 'This file' };
    }

    if (isApiResponseNote(note)) {
        const name = `${note.anchor.method} ${note.anchor.path}`;

        return { key: `api:${note.anchor.responseId}`, heading: name, phrase: name, label: name, hereLabel: 'This response' };
    }

    if (isAppNote(note)) {
        const page = note.anchor.app === null ? 'page' : `${note.anchor.app} page`;

        return { key: appPlaceKey(note.anchor.app, note.anchor.path), heading: `${page.charAt(0).toUpperCase()}${page.slice(1)} ${note.anchor.path}`, phrase: `${page} ${note.anchor.path}`, label: note.anchor.path, hereLabel: 'This page' };
    }

    return { key: sharedFilePlaceKey(note.anchor.artifactId), heading: note.anchor.fileName, phrase: note.anchor.fileName, label: note.anchor.fileName, hereLabel: 'This file' };
}

/** The place key of a page of the running app; `app` is null for the default app. */
export function appPlaceKey(app: string | null, path: string): string {
    return `app:${app ?? ''}:${path}`;
}

export function sharedFilePlaceKey(artifactId: string): string {
    return `file:${artifactId}`;
}

export function codePlaceKey(repo: string, path: string): string {
    return `code:${repo}:${path}`;
}

/** The notes by place: the place on screen first, then the others in the order of their first note. */
export function groupByPlace<Note extends NoteParts<'number'>>(notes: Note[], hereKey: string | null): NoteGroup<Note>[] {
    const groups = new Map<string, NoteGroup<Note>>();

    for (const note of [...notes].sort((a, b) => a.number - b.number)) {
        const place = placeOf(note);
        const group = groups.get(place.key) ?? { place, isHere: place.key === hereKey, notes: [] };
        group.notes.push(note);
        groups.set(place.key, group);
    }

    return [...groups.values()].sort((a, b) => Number(b.isHere) - Number(a.isHere));
}

/** What in the place a note points at: `Lines 22 to 24`, the element's text or tag, or the response. */
export function pinnedTo(note: ThreadNote): string {
    if (isCodeNote(note)) {
        const lines = lineLabel(note.anchor.startLine, note.anchor.endLine);

        return note.anchor.side === 'old' ? `Removed ${lines}` : `${lines.charAt(0).toUpperCase()}${lines.slice(1)}`;
    }

    if (isApiResponseNote(note)) {
        return note.anchor.status === null ? note.anchor.requestName : `${note.anchor.requestName} · ${note.anchor.status}`;
    }

    const text = note.anchor.text.trim();

    return text === '' ? `${note.anchor.tag} element` : `“${text.length > 40 ? `${text.slice(0, 40)}…` : text}”`;
}
