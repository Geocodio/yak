import { isCodeNote, type NoteParts } from '../../types/thread-notes.ts';
import type { DraftAnchor } from '../presence/liveLayer.ts';

/** The most lines one note may cover. */
export const MAX_NOTE_LINES = 200;

/** `line 22` or `lines 22 to 24`. */
export function lineLabel(startLine: number, endLine: number): string {
    return startLine === endLine ? `line ${startLine}` : `lines ${startLine} to ${endLine}`;
}

/** The selected lines in order. A selection longer than the limit keeps the end the person is working at. */
export function selectionRange(anchorLine: number, focusLine: number): { startLine: number; endLine: number } {
    const startLine = Math.min(anchorLine, focusLine);
    const endLine = Math.max(anchorLine, focusLine);

    if (endLine - startLine + 1 <= MAX_NOTE_LINES) {
        return { startLine, endLine };
    }

    return focusLine < anchorLine ? { startLine: anchorLine - MAX_NOTE_LINES + 1, endLine: anchorLine } : { startLine, endLine: startLine + MAX_NOTE_LINES - 1 };
}

/** Every line a note of this file covers on this side, mapped to its notes. A new-side view also shows notes made on the whole file. */
export function notesOnLines<Note extends NoteParts<'id'>>(notes: Note[], path: string, side: 'old' | 'new'): Map<number, Note[]> {
    const lines = new Map<number, Note[]>();

    for (const note of notes) {
        if (!isCodeNote(note)) {
            continue;
        }

        const { anchor } = note;
        const isOnSide = side === 'old' ? anchor.side === 'old' : anchor.side === 'new' || anchor.side === 'file';

        if (anchor.path !== path || !isOnSide) {
            continue;
        }

        for (let line = anchor.startLine; line <= anchor.endLine; line++) {
            lines.set(line, [...(lines.get(line) ?? []), note]);
        }
    }

    return lines;
}

export function firstLineOf(note: NoteParts): number {
    return isCodeNote(note) ? note.anchor.startLine : 0;
}

/** The lines of a diff on screen, by side and line number. */
type ShownLines = { old: Map<number, unknown>; new: Map<number, unknown> };

/**
 * Where teammates' drafts of this file hang: the first visible line of each draft's range, keyed `side:line`.
 * A draft on the whole file reads against the new lines; one whose lines are not shown, or of another file, is dropped.
 */
export function placeDrafts<Draft extends { anchor: DraftAnchor }>(drafts: Draft[], file: { repo: string; path: string }, visible: ShownLines): Map<string, Draft[]> {
    const placed = new Map<string, Draft[]>();

    for (const draft of drafts) {
        const { anchor } = draft;

        if (anchor.kind !== 'lines' || anchor.repo !== file.repo || anchor.path !== file.path) {
            continue;
        }

        const side = anchor.side === 'old' ? 'old' : 'new';

        for (let line = anchor.startLine; line <= anchor.endLine; line++) {
            if (visible[side].has(line)) {
                placed.set(`${side}:${line}`, [...(placed.get(`${side}:${line}`) ?? []), draft]);
                break;
            }
        }
    }

    return placed;
}
