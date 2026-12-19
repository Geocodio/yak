import { RangeSet, StateField, type Extension } from '@codemirror/state';
import { isCodeNote, type CodeNote } from '@/types/thread-notes';
import { EditorState } from '@codemirror/state';
import { EditorView, GutterMarker, gutter } from '@codemirror/view';
import { useEffect, useMemo, useRef, useState } from 'react';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { detectLanguage } from '@/components/editor/languageForFile';
import { themeHighlighting } from '@/components/editor/themeHighlighting';
import { LineDraft } from '@/threads/notes/DraftBubble';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import type { ThreadData } from '@/types/threads';
import { notesExtension, setNotesEffect, type NotesEditorHandlers } from '@/threads/notes/codeMirrorNotes';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import type { OpenFileData } from '@/types/thread-files';
import { changedLines } from './changedLines';
import { languageLabel } from './languageLabel';

class ChangedMarker extends GutterMarker {
    override toDOM(): HTMLElement {
        const element = document.createElement('div');
        element.style.cssText = 'width:3px;height:100%;background:var(--color-ok)';
        element.dataset.testid = 'file-changed-line';

        return element;
    }
}

const marker = new ChangedMarker();

function changedLineGutter(headContent: string | null): Extension {
    const field = StateField.define<RangeSet<GutterMarker>>({
        create: (state) => markersFor(headContent, state),
        update: (value, transaction) => (transaction.docChanged ? markersFor(headContent, transaction.state) : value),
    });

    return [field, gutter({ class: 'cm-changed-gutter', markers: (view) => view.state.field(field), initialSpacer: () => marker })];
}

function markersFor(headContent: string | null, state: EditorState): RangeSet<GutterMarker> {
    const ranges = changedLines(headContent, state.doc.toString())
        .filter((line) => line <= state.doc.lines)
        .map((line) => marker.range(state.doc.line(line).from));

    return RangeSet.of(ranges, true);
}

export type FileEditorProps = {
    file: OpenFileData;
    draft: string;
    canEdit: boolean;
    onDraftChange: (content: string) => void;
    onSave: () => void;
    /** The thread's notes; the ones on this file are drawn in the editor. */
    notes?: ThreadNotesHandle;
    /** The repository the file belongs to, named on every note made here. */
    repo?: string;
    isLayerOn?: boolean;
    /** Whether a person may select lines and pin a note to them. */
    canAddNotes?: boolean;
    /** A line to bring into view once, such as the line of a note a person asked to see. */
    focusLine?: number | null;
    /** The thread, so teammates' drafts on this file's lines can show. */
    thread?: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>;
};

const NO_THREAD = { id: '', sharedWorkStartedAt: null };

/** The element of one line, or null while that line is not drawn. */
function lineElement(view: EditorView, line: number): HTMLElement | null {
    if (line < 1 || line > view.state.doc.lines) {
        return null;
    }

    const { from } = view.state.doc.line(line);

    if (from < view.viewport.from || from > view.viewport.to) {
        return null;
    }

    const { node } = view.domAtPos(from);

    return (node instanceof HTMLElement ? node : node.parentElement)?.closest<HTMLElement>('.cm-line') ?? null;
}

/** CodeMirror editor for one file. Mounted lazily so CodeMirror stays out of the main bundle. */
export default function FileEditor({ file, draft, canEdit, onDraftChange, onSave, notes, repo = '', isLayerOn = false, canAddNotes = false, focusLine = null, thread }: FileEditorProps) {
    const [language, setLanguage] = useState<Extension[] | null>(null);
    const isDirty = draft !== file.content;
    const [cursor, setCursor] = useState({ line: 1, column: 1 });
    const [view, setView] = useState<EditorView | null>(null);
    const [, setViewTick] = useState(0);
    const handlers = useRef<NotesEditorHandlers>({ isLayerOn, canAddNotes, onAdd: async () => {}, onEdit: async () => {}, onRemove: async () => {} });
    const scrolledTo = useRef<string | null>(null);
    const hasNotes = notes !== undefined;
    handlers.current = {
        isLayerOn,
        canAddNotes,
        onAdd: async (range, lines, body, isSentNow) => void (await notes?.add({ body, surface: 'code', anchor: { repo, path: file.path, side: 'file', startLine: range.startLine, endLine: range.endLine, lines } }, isSentNow)),
        onEdit: async (id, body) => void (await notes?.update(id, body)),
        onRemove: async (id) => notes?.remove(id),
        onDraftChange: (range, body) => (body === null ? liveLayer.endDraft() : liveLayer.sendDraft({ kind: 'lines', repo, path: file.path, side: 'file', startLine: range.startLine, endLine: range.endLine }, body)),
    };
    const live = useLiveSpot(thread ?? NO_THREAD, hasNotes ? { target: `code:${file.path}`, path: null } : null);
    const teammateDrafts = live.drafts.flatMap((entry) => (entry.anchor.kind === 'lines' && entry.anchor.repo === repo && entry.anchor.path === file.path && entry.anchor.side !== 'old' ? [{ person: entry.person, text: entry.text, line: entry.anchor.startLine }] : []));
    const fileNotes = useMemo(() => (notes?.notes ?? []).filter((note): note is CodeNote => isCodeNote(note) && note.anchor.path === file.path && note.anchor.side !== 'old'), [notes?.notes, file.path]);

    useEffect(() => {
        view?.dispatch({ effects: setNotesEffect.of(fileNotes) });
    }, [view, fileNotes]);

    useEffect(() => {
        const key = `${file.path}:${focusLine}`;

        if (view === null || focusLine === null || scrolledTo.current === key) {
            return;
        }

        scrolledTo.current = key;
        view.dispatch({ effects: EditorView.scrollIntoView(view.state.doc.line(Math.min(focusLine, view.state.doc.lines)).from, { y: 'center' }) });
    }, [view, focusLine, file.path]);

    useEffect(() => {
        let cancelled = false;
        const detected = detectLanguage(file.path.split('/').pop() ?? file.path);
        if (!detected) {
            setLanguage([]);
            return;
        }
        detected
            .load()
            .then((loaded) => !cancelled && setLanguage([loaded]))
            .catch(() => !cancelled && setLanguage([]));

        return () => {
            cancelled = true;
        };
    }, [file.path]);

    const extensions = useMemo(
        () => (language === null ? null : [
                ...language,
                themeHighlighting,
                EditorView.updateListener.of((update) => {
                    if (update.viewportChanged || update.docChanged) {
                        setViewTick((tick) => tick + 1);
                    }
                    if (update.selectionSet || update.docChanged) {
                        const head = update.state.selection.main.head;
                        const line = update.state.doc.lineAt(head);
                        setCursor({ line: line.number, column: head - line.from + 1 });
                    }
                }), changedLineGutter(file.headContent), EditorState.readOnly.of(!canEdit), ...(hasNotes ? notesExtension(handlers) : [])]),
        [language, file.headContent, canEdit, hasNotes],
    );

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="file-editor">
            <div className="min-h-0 flex-1">
                {extensions !== null && (
                    <CodeEditor
                        key={`${file.path}:${file.baseSha256}`}
                        value={draft}
                        onChange={onDraftChange}
                        onSave={canEdit ? onSave : undefined}
                        ariaLabel={`Editing ${file.path}`}
                        languageExtensions={extensions as Extension[]}
                        onReady={setView}
                    />
                )}
            </div>
            {view !== null && teammateDrafts.map((entry) => <LineDraft key={entry.person.id} person={entry.person} text={entry.text} anchor={lineElement(view, entry.line)} />)}
            <div className="flex items-center gap-4 border-t border-hair px-4 py-1.5 text-[12px] text-muted" data-testid="files-status-bar">
                <span data-testid="file-cursor">
                    Ln {cursor.line}, Col {cursor.column}
                </span>
                <span>UTF-8</span>
                <span data-testid="file-language">{languageLabel(file.path)}</span>
                <span className="ml-auto" data-testid="file-save-state">
                    {isDirty ? 'Unsaved' : 'Saved'}
                </span>
            </div>
        </div>
    );
}
