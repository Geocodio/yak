import type { CodeNote } from '@/types/thread-notes';
import { NoteMark } from '@/threads/notes/NoteMark';
import { NotePin } from '@/threads/notes/NotePin';

export type DiffSide = 'old' | 'new';

/** One line of a diff as the note code needs it. */
export type NoteLine = { kind: 'context' | 'added' | 'removed'; oldNumber: number | null; newNumber: number | null; text: string };

export type DiffSelection = { side: DiffSide; anchorLine: number; focusLine: number };

/** The text of every line on screen, by side and line number. A range of notes can only cover lines that are all shown. */
export type VisibleLines = { old: Map<number, string>; new: Map<number, string> };

export function visibleLinesOf(lines: NoteLine[]): VisibleLines {
    const visible: VisibleLines = { old: new Map(), new: new Map() };

    for (const line of lines) {
        if (line.oldNumber !== null) {
            visible.old.set(line.oldNumber, line.text);
        }
        if (line.newNumber !== null) {
            visible.new.set(line.newNumber, line.text);
        }
    }

    return visible;
}

export const lineKey = (side: DiffSide, number: number): string => `${side}:${number}`;

/** The side of the diff a stored note belongs to: notes on the whole file read against the new lines. */
export const sideOfNote = (note: CodeNote): DiffSide => (note.anchor.side === 'old' ? 'old' : 'new');

/** Where each note of this file draws: the lines it tints and the one visible line that carries its pin. */
export function placeNotes(notes: CodeNote[], visible: VisibleLines): { covered: Map<string, CodeNote[]>; pins: Map<string, CodeNote[]> } {
    const covered = new Map<string, CodeNote[]>();
    const pins = new Map<string, CodeNote[]>();

    for (const note of notes) {
        const side = sideOfNote(note);
        let isPinned = false;

        for (let line = note.anchor.startLine; line <= note.anchor.endLine; line++) {
            if (!visible[side].has(line)) {
                continue;
            }

            covered.set(lineKey(side, line), [...(covered.get(lineKey(side, line)) ?? []), note]);

            if (!isPinned) {
                pins.set(lineKey(side, line), [...(pins.get(lineKey(side, line)) ?? []), note]);
                isPinned = true;
            }
        }
    }

    return { covered, pins };
}

/** What the rows of a diff need to select lines and draw notes; absent when notes are not wanted. */
export type DiffNoteUi = {
    /** False on the review page: the rows have no pins, and a click anywhere on a line selects it. */
    hasPins?: false;
    canAdd: boolean;
    isLayerOn: boolean;
    selection: { side: DiffSide; startLine: number; endLine: number } | null;
    covered: Map<string, CodeNote[]>;
    pins: Map<string, CodeNote[]>;
    justDone: Set<number>;
    openId: number | null;
    onSelect: (side: DiffSide, line: number, extend: boolean) => void;
    onToggle: (id: number) => void;
    onEdit: (id: number, body: string) => Promise<void>;
    onRemove: (id: number) => Promise<void>;
};

const keysOf = (line: NoteLine): string[] => [...(line.oldNumber === null ? [] : [lineKey('old', line.oldNumber)]), ...(line.newNumber === null ? [] : [lineKey('new', line.newNumber)])];

/** The classes and test id a row takes from the notes that cover it and the selection over it. */
export function rowNoteProps(ui: DiffNoteUi | undefined, line: NoteLine | null, sides: DiffSide[]): { className: string; 'data-testid'?: string } {
    if (ui === undefined || line === null) {
        return { className: '' };
    }

    const keys = keysOf(line).filter((key) => sides.includes(key.split(':')[0] as DiffSide));
    const isSelected = ui.selection !== null && keys.some((key) => {
        const [side, number] = key.split(':');

        return side === ui.selection?.side && Number(number) >= ui.selection.startLine && Number(number) <= ui.selection.endLine;
    });
    const covering = keys.flatMap((key) => ui.covered.get(key) ?? []);

    return {
        className: [isSelected ? 'note-range-selected' : '', covering.length > 0 ? 'note-range' : '', covering.some((note) => ui.justDone.has(note.id)) ? 'note-just-done' : ''].filter(Boolean).join(' '),
        ...(covering.length > 0 ? { 'data-testid': 'note-range' } : {}),
    };
}

/** The pins of a row, with the attribute a floating box finds the row by. */
export function NoteSlot({ ui, line, sides }: { ui: DiffNoteUi | undefined; line: NoteLine | null; sides: DiffSide[] }) {
    if (ui === undefined || line === null) {
        return null;
    }

    const keys = keysOf(line).filter((key) => sides.includes(key.split(':')[0] as DiffSide));
    const pins = keys.flatMap((key) => ui.pins.get(key) ?? []);

    return (
        <span className="flex items-center gap-1 px-1" data-note-slot={keys.join(' ')}>
            {pins.map((note) => (
                <span key={note.id} className="inline-flex items-center gap-1.5">
                    {note.state === 'done' && <NoteMark note={note} isLayerOn={ui.isLayerOn} hasLabel={false} />}
                    <NotePin note={note} isOpen={ui.openId === note.id} onToggle={() => ui.onToggle(note.id)} isLayerOn={ui.isLayerOn} onEdit={(body) => ui.onEdit(note.id, body)} onRemove={() => ui.onRemove(note.id)} />
                </span>
            ))}
        </span>
    );
}
