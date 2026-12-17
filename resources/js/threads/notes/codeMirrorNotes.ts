import { RangeSet, StateEffect, StateField, type Extension } from '@codemirror/state';
import { Decoration, EditorView, GutterMarker, gutter, showTooltip, type Tooltip, type TooltipView } from '@codemirror/view';
import { createElement } from 'react';
import { createRoot } from 'react-dom/client';
import type { CodeNote } from '@/types/thread-notes';
import { NoteBubble } from './NotePin';
import { NoteEditor } from './NoteEditor';
import { lineLabel, selectionRange } from './noteRanges';

/** What the editor needs from the page; read when it is used, so the extension is built once per editor. */
export type NotesEditorHandlers = {
    isLayerOn: boolean;
    canAddNotes: boolean;
    onAdd: (range: { startLine: number; endLine: number }, lines: string[], body: string, isSentNow: boolean) => Promise<void>;
    onEdit: (id: number, body: string) => Promise<void>;
    onRemove: (id: number) => Promise<void>;
    /** The text of the note being written for these lines, on every change; null once the box closes without a note. */
    onDraftChange?: (range: { startLine: number; endLine: number }, body: string | null) => void;
};

type Item = { note: CodeNote; from: number; to: number; anchorStart: number };

type NotesFieldValue = { items: Item[]; openId: number | null };

/** Replaces the notes the editor draws; the notes of this file on its new side. */
export const setNotesEffect = StateEffect.define<CodeNote[]>();

const toggleNoteEffect = StateEffect.define<number>();

/** The line start a stored line number names, or null when the document is shorter. */
function lineStart(state: { doc: { lines: number; line: (number: number) => { from: number } } }, line: number): number | null {
    return line >= 1 && line <= state.doc.lines ? state.doc.line(line).from : null;
}

const notesField = StateField.define<NotesFieldValue>({
    create: () => ({ items: [], openId: null }),
    update(value, transaction) {
        let { items, openId } = value;

        if (transaction.docChanged) {
            // A pin stays on its own line while text is typed above it.
            items = items.map((item) => ({ ...item, from: transaction.state.doc.lineAt(transaction.changes.mapPos(item.from, 1)).from, to: transaction.state.doc.lineAt(transaction.changes.mapPos(item.to, 1)).from }));
        }

        for (const effect of transaction.effects) {
            if (effect.is(setNotesEffect)) {
                const known = new Map(items.map((item) => [item.note.id, item]));
                items = effect.value.flatMap((note) => {
                    const existing = known.get(note.id);

                    // A note keeps the place it moved to while the server still points at the same line.
                    if (existing !== undefined && existing.anchorStart === note.anchor.startLine) {
                        return [{ ...existing, note }];
                    }

                    const from = lineStart(transaction.state, note.anchor.startLine);
                    const to = lineStart(transaction.state, Math.min(note.anchor.endLine, transaction.state.doc.lines));

                    return from === null || to === null ? [] : [{ note, from, to, anchorStart: note.anchor.startLine }];
                });
                openId = items.some((item) => item.note.id === openId) ? openId : null;
            } else if (effect.is(toggleNoteEffect)) {
                openId = openId === effect.value ? null : effect.value;
            }
        }

        return items === value.items && openId === value.openId ? value : { items, openId };
    },
});

class PinMarker extends GutterMarker {
    constructor(
        readonly note: CodeNote,
        readonly line: number,
        readonly isLayerOn: boolean,
    ) {
        super();
    }

    override eq(other: PinMarker): boolean {
        return other.note.id === this.note.id && other.note.state === this.note.state && other.note.outcome === this.note.outcome && other.line === this.line && other.isLayerOn === this.isLayerOn && other.note.author?.colour === this.note.author?.colour;
    }

    override toDOM(view: EditorView): HTMLElement {
        const button = document.createElement('button');
        const outcome = this.note.state === 'done' ? (this.note.outcome === 'not_done' ? 'not_done' : 'done') : null;

        button.type = 'button';
        button.className = 'note-pin';
        button.textContent = outcome === 'done' ? '✓' : outcome === 'not_done' ? '–' : String(this.note.number);
        button.setAttribute('aria-label', `Note ${this.note.number}`);
        button.dataset.testid = 'note-pin';
        button.dataset.noteNumber = String(this.note.number);
        button.dataset.noteState = this.note.state;
        button.dataset.noteLine = String(this.line);

        if (this.isLayerOn && this.note.author?.colour) {
            button.dataset.personColour = String(this.note.author.colour);
        }

        button.addEventListener('click', () => view.dispatch({ effects: toggleNoteEffect.of(this.note.id) }));

        return button;
    }
}

function renderInto(root: ReturnType<typeof createRoot>, view: EditorView, handlers: { current: NotesEditorHandlers }): void {
    const { items, openId } = view.state.field(notesField);
    const item = items.find((candidate) => candidate.note.id === openId);

    root.render(item === undefined ? null : createElement('div', { className: 'p-2.5' }, createElement(NoteBubble, { note: item.note, isLayerOn: handlers.current.isLayerOn, onEdit: (body: string) => handlers.current.onEdit(item.note.id, body), onRemove: async () => { await handlers.current.onRemove(item.note.id); view.dispatch({ effects: toggleNoteEffect.of(item.note.id) }); } })));
}

/** The lines a selection covers; a selection that ends at the start of a line leaves that line out. */
function selectedLines(view: EditorView): { startLine: number; endLine: number; lines: string[] } | null {
    const { from, to } = view.state.selection.main;

    if (from === to) {
        return null;
    }

    const { doc } = view.state;
    const first = doc.lineAt(from).number;
    const last = doc.lineAt(to).from === to ? doc.lineAt(to - 1).number : doc.lineAt(to).number;
    const { startLine, endLine } = selectionRange(first, Math.max(first, last));

    return { startLine, endLine, lines: Array.from({ length: endLine - startLine + 1 }, (_, offset) => doc.line(startLine + offset).text) };
}

/** Draws a note's lines, a numbered pin in the gutter, the open note, and the Add note box over a selection. */
export function notesExtension(handlers: { current: NotesEditorHandlers }): Extension[] {
    const bubbleCreate = (view: EditorView): TooltipView => {
        const dom = document.createElement('div');
        dom.className = 'note-tooltip';
        const root = createRoot(dom);

        renderInto(root, view, handlers);

        return { dom, update: () => renderInto(root, view, handlers), destroy: () => queueMicrotask(() => root.unmount()) };
    };

    const selectionCreate = (view: EditorView): TooltipView => {
        const dom = document.createElement('div');
        dom.className = 'note-tooltip';
        const root = createRoot(dom);
        let isWriting = false;
        let shownKey = '';
        let draftRange: { startLine: number; endLine: number } | null = null;

        const endDraft = (): void => {
            if (draftRange !== null) {
                handlers.current.onDraftChange?.(draftRange, null);
                draftRange = null;
            }
        };

        const collapse = (): void => {
            isWriting = false;
            endDraft();
            view.dispatch({ selection: { anchor: view.state.selection.main.head } });
        };

        const render = (): void => {
            const selected = selectedLines(view);

            if (selected === null) {
                root.render(null);

                return;
            }

            root.render(
                isWriting
                    ? createElement('div', { className: 'p-2.5' }, createElement(NoteEditor, { label: `New note · ${lineLabel(selected.startLine, selected.endLine)}`, onCancel: collapse, onBodyChange: (body: string) => handlers.current.onDraftChange?.({ startLine: selected.startLine, endLine: selected.endLine }, body), canSendNow: true, onSave: async (body: string, isSentNow: boolean) => { await handlers.current.onAdd({ startLine: selected.startLine, endLine: selected.endLine }, selected.lines, body, isSentNow); collapse(); } }))
                    : createElement('button', { type: 'button', className: 'inline-flex h-[26px] cursor-pointer items-center whitespace-nowrap px-2.5 font-sans text-[12px]', 'data-testid': 'note-add-button', onClick: () => { isWriting = true; draftRange = { startLine: selected.startLine, endLine: selected.endLine }; handlers.current.onDraftChange?.(draftRange, ''); render(); } }, 'Add note'),
            );
        };

        render();

        return {
            dom,
            update: () => {
                const selected = selectedLines(view);
                const key = selected === null ? '' : `${selected.startLine}:${selected.endLine}`;

                if (key !== shownKey) {
                    shownKey = key;
                    isWriting = false;
                    endDraft();
                    render();
                }
            },
            destroy: () => {
                endDraft();
                queueMicrotask(() => root.unmount());
            },
        };
    };

    const lineClass = Decoration.line({ class: 'note-range', attributes: { 'data-testid': 'note-range' } });

    return [
        notesField,
        EditorView.decorations.compute([notesField], (state) => {
            const ranges = state.field(notesField).items.flatMap((item) => {
                const first = state.doc.lineAt(item.from).number;
                const last = state.doc.lineAt(item.to).number;

                return Array.from({ length: last - first + 1 }, (_, offset) => lineClass.range(state.doc.line(first + offset).from));
            });

            return Decoration.set(ranges, true);
        }),
        gutter({
            class: 'cm-notes-gutter',
            markers: (view) => RangeSet.of(view.state.field(notesField).items.map((item) => new PinMarker(item.note, view.state.doc.lineAt(item.from).number, handlers.current.isLayerOn).range(item.from)), true),
        }),
        showTooltip.compute([notesField], (state): Tooltip | null => {
            const { items, openId } = state.field(notesField);
            const open = items.find((item) => item.note.id === openId);

            return open === undefined ? null : { pos: open.from, above: false, create: bubbleCreate };
        }),
        showTooltip.compute(['selection'], (state): Tooltip | null => (handlers.current.canAddNotes && !state.selection.main.empty ? { pos: state.selection.main.head, above: true, create: selectionCreate } : null)),
    ];
}
