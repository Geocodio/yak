import { cn } from '@geocodio/console-ui';
import { isCodeNote, type CodeNote } from '@/types/thread-notes';
import { ChevronsUpDown, MapPin } from 'lucide-react';
import { diffWordsWithSpace, parsePatch } from 'diff';
import hljs from 'highlight.js/lib/core';
import cpp from 'highlight.js/lib/languages/cpp';
import css from 'highlight.js/lib/languages/css';
import javascript from 'highlight.js/lib/languages/javascript';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import php from 'highlight.js/lib/languages/php';
import swift from 'highlight.js/lib/languages/swift';
import typescript from 'highlight.js/lib/languages/typescript';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';
import { Fragment, memo, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import type { ThreadDiffFile, ThreadDiffFilePatch } from '@/types/thread-changes';
import { FloatingBox } from '@/threads/notes/FloatingBox';
import { LineDraft } from '@/threads/notes/DraftBubble';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import type { PersonRef } from '@/types/people';
import type { ThreadData } from '@/types/threads';
import { NoteEditor } from '@/threads/notes/NoteEditor';
import { lineLabel, placeDrafts, selectionRange } from '@/threads/notes/noteRanges';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { useJson } from '../useJson';
import { splitAtMarkers, unplacedMarkers, type MarkerPlace } from '../review/inlineMarkers';
import { formatImageBytes } from '../images/imageFiles';
import { DiffSkeleton } from './DiffSkeleton';
import { patchUrl } from './useThreadDiff';
import { lineKey, NoteSlot, placeNotes, rowNoteProps, visibleLinesOf, type DiffNoteUi, type DiffSelection, type DiffSide } from './diffNotes';

const LANGUAGE_BY_EXTENSION: Record<string, string> = {
    php: 'php',
    ts: 'typescript',
    tsx: 'typescript',
    js: 'javascript',
    json: 'json',
    md: 'markdown',
    css: 'css',
    html: 'xml',
    yml: 'yaml',
    swift: 'swift',
    ino: 'cpp',
    cpp: 'cpp',
    c: 'cpp',
    h: 'cpp',
};

hljs.registerLanguage('php', php);
hljs.registerLanguage('typescript', typescript);
hljs.registerLanguage('javascript', javascript);
hljs.registerLanguage('json', json);
hljs.registerLanguage('markdown', markdown);
hljs.registerLanguage('css', css);
hljs.registerLanguage('cpp', cpp);
hljs.registerLanguage('swift', swift);
hljs.registerLanguage('xml', xml);
hljs.registerLanguage('yaml', yaml);

type Segment = { text: string; isChanged: boolean };
type Line = { kind: 'context' | 'added' | 'removed'; oldNumber: number | null; newNumber: number | null; text: string; segments: Segment[] | null };
/** Unchanged lines between hunks. `newTo` is null for the tail, whose length is only known once the file is loaded. */
type Gap = { kind: 'gap'; id: string; newFrom: number; newTo: number | null; delta: number };
type Block = { kind: 'lines'; lines: Line[] } | Gap;

function parseBlocks(patch: string): Block[] {
    const blocks: Block[] = [];
    let previousOldEnd = 1;
    let previousNewEnd = 1;

    for (const hunk of parsePatch(patch).flatMap((parsed) => parsed.hunks)) {
        // A zero-length range names the line before it, so the first line it covers is one further on.
        const oldStart = hunk.oldLines === 0 ? hunk.oldStart + 1 : hunk.oldStart;
        const newStart = hunk.newLines === 0 ? hunk.newStart + 1 : hunk.newStart;
        if (newStart > previousNewEnd) {
            blocks.push({ kind: 'gap', id: `gap-${blocks.length}`, newFrom: previousNewEnd, newTo: newStart - 1, delta: previousOldEnd - previousNewEnd });
        }

        const lines: Line[] = [];
        let oldNumber = hunk.oldStart;
        let newNumber = hunk.newStart;

        for (const raw of hunk.lines) {
            const marker = raw[0];
            const text = raw.slice(1);
            if (marker === '-') {
                lines.push({ kind: 'removed', oldNumber: oldNumber++, newNumber: null, text, segments: null });
            } else if (marker === '+') {
                lines.push({ kind: 'added', oldNumber: null, newNumber: newNumber++, text, segments: null });
            } else if (marker === ' ') {
                lines.push({ kind: 'context', oldNumber: oldNumber++, newNumber: newNumber++, text, segments: null });
            }
        }

        pairWordChanges(lines);
        blocks.push({ kind: 'lines', lines });
        previousOldEnd = oldStart + hunk.oldLines;
        previousNewEnd = newStart + hunk.newLines;
    }

    if (blocks.length > 0) {
        blocks.push({ kind: 'gap', id: 'gap-tail', newFrom: previousNewEnd, newTo: null, delta: previousOldEnd - previousNewEnd });
    }

    return blocks;
}

/** Pairs each run of removed lines with the added run that follows and marks the words that differ. */
function pairWordChanges(lines: Line[]): void {
    let index = 0;
    while (index < lines.length) {
        if (lines[index].kind !== 'removed') {
            index++;
            continue;
        }
        const removedStart = index;
        while (index < lines.length && lines[index].kind === 'removed') {
            index++;
        }
        const addedStart = index;
        while (index < lines.length && lines[index].kind === 'added') {
            index++;
        }
        const pairs = Math.min(addedStart - removedStart, index - addedStart);
        for (let offset = 0; offset < pairs; offset++) {
            const removed = lines[removedStart + offset];
            const added = lines[addedStart + offset];
            const parts = diffWordsWithSpace(removed.text, added.text);
            removed.segments = parts.filter((part) => !part.added).map((part) => ({ text: part.value, isChanged: part.removed === true }));
            added.segments = parts.filter((part) => !part.removed).map((part) => ({ text: part.value, isChanged: part.added === true }));
        }
    }
}

const ROW_TINT: Record<Line['kind'], string> = { context: '', added: 'bg-ok/10', removed: 'bg-fail/10' };
const NUMBER_TINT: Record<Line['kind'], string> = { context: 'text-muted/80', added: 'bg-ok/20 text-ok', removed: 'bg-fail/20 text-fail' };
const SIGN_TINT: Record<Line['kind'], string> = { context: '', added: 'text-ok', removed: 'text-fail' };
const WORD_TINT: Record<'added' | 'removed', string> = { added: 'bg-ok/25', removed: 'bg-fail/25' };
const MARKER: Record<Line['kind'], string> = { context: ' ', added: '+', removed: '−' };

/** Kept between renders: the colours of a long file cost more than all the rest of its diff. */
const Code = memo(function Code({ line, language }: { line: Line; language: string | null }) {
    if (line.segments !== null && line.kind !== 'context') {
        return (
            <>
                {line.segments.map((segment, index) => (
                    <span key={index} className={cn('rounded-[3px]', segment.isChanged && WORD_TINT[line.kind as 'added' | 'removed'])}>
                        {segment.text}
                    </span>
                ))}
            </>
        );
    }
    if (language !== null) {
        return <span dangerouslySetInnerHTML={{ __html: hljs.highlight(line.text, { language, ignoreIllegals: true }).value }} />;
    }
    return <>{line.text}</>;
});

const NUMBER_CLASS = 'select-none px-1.5 text-right tabular-nums';

/** A line number. With notes on, the number of a line that can be pinned is a button that selects it. */
function NumberCell({ line, side, ui }: { line: Line; side: DiffSide; ui?: DiffNoteUi }) {
    const number = side === 'old' ? line.oldNumber : line.newNumber;
    const className = cn(NUMBER_CLASS, NUMBER_TINT[line.kind]);

    if (ui?.canAdd !== true || number === null || (side === 'old' && line.kind !== 'removed')) {
        return <span className={className}>{number ?? ''}</span>;
    }

    return (
        <button type="button" className={cn(className, 'flex items-start justify-end cursor-pointer hover:text-accent-text')} aria-label={`Select line ${number}`} data-testid={`diff-line-${side}-${number}`} onClick={(event) => ui.onSelect(side, number, event.shiftKey)}>
            {number}
        </button>
    );
}

/** Where the lines have no pins, the whole row selects its line. The number is the button for the keyboard. */
function rowPick(ui: DiffNoteUi | undefined, line: Line | null, side: DiffSide): { onClick?: (event: MouseEvent) => void; onMouseDown?: (event: MouseEvent) => void } {
    const number = side === 'old' ? line?.oldNumber : line?.newNumber;

    if (ui?.hasPins !== false || !ui.canAdd || typeof number !== 'number') {
        return {};
    }

    return {
        onClick: (event) => {
            // The end of a drag over the text is a copy, not a click on the line.
            if ((event.target as Element).closest('button') === null && (event.shiftKey || window.getSelection()?.isCollapsed !== false)) {
                ui.onSelect(side, number, event.shiftKey);
            }
        },
        // Shift would select the text between two clicks.
        onMouseDown: (event) => event.shiftKey && event.preventDefault(),
    };
}

function Cell({ line, side, language, ui }: { line: Line | null; side: DiffSide; language: string | null; ui?: DiffNoteUi }) {
    const noteProps = rowNoteProps(ui, line, [side]);

    return (
        <div {...rowPick(ui, line, side)} className={cn(ui?.hasPins === false && line !== null && 'cursor-pointer', 'grid min-w-full w-max grid-cols-[40px_18px_1fr]', line === null ? 'bg-panel-2/60' : ROW_TINT[line.kind], noteProps.className)} data-testid={noteProps['data-testid']}>
            {line === null ? <span className={NUMBER_CLASS} /> : <NumberCell line={line} side={side} ui={ui} />}
            <span className={cn('select-none text-center', line !== null && SIGN_TINT[line.kind])}>{line === null ? '' : MARKER[line.kind]}</span>
            <span className="whitespace-pre px-1.5">{line !== null && <Code line={line} language={language} />}</span>
        </div>
    );
}

/** The pins of each row, in a column of their own beside the scrolling code so a pin never covers a character. */
function PinColumn({ lines, sides, ui }: { lines: (Line | null)[]; sides: DiffSide[]; ui: DiffNoteUi }) {
    return (
        <div className="shrink-0" data-testid="diff-pin-column">
            {lines.map((line, index) => (
                <div key={index} className={cn('flex h-5 items-center', line === null ? 'bg-panel-2/60' : ROW_TINT[line.kind], rowNoteProps(ui, line, sides).className)}>
                    <NoteSlot ui={ui} line={line} sides={sides} />
                </div>
            ))}
        </div>
    );
}

function Unified({ lines, language, ui, isWrapped = false }: { lines: Line[]; language: string | null; ui?: DiffNoteUi; isWrapped?: boolean }) {
    return (
        <div className="flex">
            <div className="min-w-0 flex-1 overflow-x-auto">
                {lines.map((line, index) => {
                    const noteProps = rowNoteProps(ui, line, ['old', 'new']);

                    return (
                        <div key={index} {...rowPick(ui, line, line.kind === 'removed' ? 'old' : 'new')} className={cn('grid', isWrapped ? 'grid-cols-[40px_40px_18px_minmax(0,1fr)]' : 'min-w-full w-max grid-cols-[40px_40px_18px_1fr]', ui?.hasPins === false && 'cursor-pointer', ROW_TINT[line.kind], noteProps.className)} data-testid={noteProps['data-testid']}>
                            <NumberCell line={line} side="old" ui={ui} />
                            <NumberCell line={line} side="new" ui={ui} />
                            <span className={cn('select-none text-center', SIGN_TINT[line.kind])}>{MARKER[line.kind]}</span>
                            <span className={cn('px-1.5', isWrapped ? 'whitespace-pre-wrap wrap-anywhere' : 'whitespace-pre')}>
                                <Code line={line} language={language} />
                            </span>
                        </div>
                    );
                })}
            </div>
            {ui !== undefined && ui.hasPins !== false && <PinColumn lines={lines} sides={['old', 'new']} ui={ui} />}
        </div>
    );
}

/** Left and right cells per row: context on both sides, removed runs beside the added run that follows. */
function splitRows(lines: Line[]): [Line | null, Line | null][] {
    const rows: [Line | null, Line | null][] = [];
    let index = 0;
    while (index < lines.length) {
        if (lines[index].kind === 'context') {
            rows.push([lines[index], lines[index]]);
            index++;
            continue;
        }
        const removed: Line[] = [];
        const added: Line[] = [];
        while (index < lines.length && lines[index].kind === 'removed') {
            removed.push(lines[index++]);
        }
        while (index < lines.length && lines[index].kind === 'added') {
            added.push(lines[index++]);
        }
        for (let row = 0; row < Math.max(removed.length, added.length); row++) {
            rows.push([removed[row] ?? null, added[row] ?? null]);
        }
    }
    return rows;
}

function Split({ lines, language, ui }: { lines: Line[]; language: string | null; ui?: DiffNoteUi }) {
    const rows = splitRows(lines);

    return (
        <div className="grid grid-cols-2 divide-x divide-hair" data-testid="changes-diff-split">
            {(['old', 'new'] as const).map((side, column) => (
                <div key={side} className="flex">
                    <div className="min-w-0 flex-1 overflow-x-auto">
                        {rows.map((row, index) => (
                            <Cell key={index} line={row[column]} side={side} language={language} ui={ui} />
                        ))}
                    </div>
                    {ui !== undefined && ui.hasPins !== false && <PinColumn lines={rows.map((row) => row[column])} sides={[side]} ui={ui} />}
                </div>
            ))}
        </div>
    );
}

function contextLines(content: string[], gap: Gap): Line[] {
    const to = gap.newTo ?? content.length;
    const lines: Line[] = [];
    for (let number = gap.newFrom; number <= to && number <= content.length; number++) {
        lines.push({ kind: 'context', oldNumber: number + gap.delta, newNumber: number, text: content[number - 1], segments: null });
    }
    return lines;
}

function GapRow({ gap, count, isLoading, error, onExpand }: { gap: Gap; count: number | null; isLoading: boolean; error: string | null; onExpand: () => void }) {
    const noun = count === null ? 'the remaining lines' : `${count} hidden ${count === 1 ? 'line' : 'lines'}`;

    return (
        <button
            type="button"
            onClick={onExpand}
            disabled={isLoading}
            className="flex w-full cursor-pointer items-center gap-2 border-y border-hair bg-panel-2 px-2.5 py-[3px] text-left font-sans text-[12px] text-muted first:border-t-0 last:border-b-0 hover:text-accent-text disabled:cursor-default"
            data-testid="changes-diff-gap"
            data-gap={gap.id}
        >
            <ChevronsUpDown size={12} aria-hidden />
            {error ?? (isLoading ? 'Loading lines' : `Show ${noun}`)}
        </button>
    );
}

/** Something drawn between two rows of the diff: a review finding under the line it points at. */
export type InlineMarker = MarkerPlace & { id: string; node: ReactNode };

export type LinePicking = { selection: DiffSelection | null; onSelect: (selection: DiffSelection, lines: string[]) => void };

type Props = {
    threadId: string;
    file: ThreadDiffFile;
    /** The patch to show, for a diff that does not come from the thread's stored files; the file is then not fetched. */
    patch?: string | null;
    /** Findings drawn under their lines; one whose line is not on screen is drawn above the diff. */
    inline?: InlineMarker[];
    mode: 'unified' | 'split';
    /** Whether hidden lines can be read from the sandbox's copy of the file. */
    canExpand?: boolean;
    /** The thread's notes; their pins and ranges are drawn over the lines they point at. */
    notes?: ThreadNotesHandle;
    isLayerOn?: boolean;
    /** Whether a person may select lines and pin a note to them. */
    canAddNotes?: boolean;
    /** Selects lines for a comment that stands under them in `inline`, in place of the thread's notes. */
    picking?: LinePicking;
    /** Reads the whole file, for the hidden lines of a diff that has no thread. */
    loadContent?: () => Promise<string>;
    /** Breaks long lines in the unified view, in place of a scroll bar for each run of lines. */
    isWrapped?: boolean;
    /** Opens or closes every stretch of hidden lines at once. */
    isAllShown?: boolean;
    /** Teammates' drafts on this file's lines show, and mine are told to them, only while this is the file the person has open. */
    live?: { thread: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>; isActive: boolean };
};

const NO_NOTES: Map<string, CodeNote[]> = new Map();

async function threadContent(threadId: string, path: string): Promise<string> {
    const response = await fetch(`/threads/${threadId}/files/content?${new URLSearchParams({ scope: 'repo', path })}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    const body = (await response.json().catch(() => ({}))) as { content?: string | null };

    if (!response.ok || typeof body.content !== 'string') {
        throw new Error('The hidden lines could not be loaded. The sandbox may be asleep.');
    }

    return body.content;
}

const NO_THREAD = { id: '', sharedWorkStartedAt: null };

/** A teammate's draft on the row that carries its first line; the row is looked up again whenever the rows change. */
function RowDraft({ root, slotKey, person, text, watch }: { root: React.RefObject<HTMLDivElement | null>; slotKey: string; person: PersonRef; text: string; watch: string }) {
    const [anchor, setAnchor] = useState<HTMLElement | null>(null);

    useEffect(() => {
        setAnchor(root.current?.querySelector<HTMLElement>(`[data-note-slot~="${slotKey}"]`) ?? null);
    }, [root, slotKey, watch]);

    return <LineDraft person={person} text={text} anchor={anchor} />;
}

/** A selection that grows with shift only over lines that are all on screen; otherwise it starts again at the clicked line. */
function extendSelection(selection: DiffSelection | null, side: DiffSide, line: number, extend: boolean, visible: Map<number, string>): DiffSelection {
    if (extend && selection !== null && selection.side === side) {
        const { startLine, endLine } = selectionRange(selection.anchorLine, line);
        const isWhole = Array.from({ length: endLine - startLine + 1 }, (_, offset) => startLine + offset).every((number) => visible.has(number));

        if (isWhole) {
            return { side, anchorLine: selection.anchorLine, focusLine: line };
        }
    }

    return { side, anchorLine: line, focusLine: line };
}

export function DiffViewer({ threadId, file, mode, patch: givenPatch, inline = [], canExpand = false, notes, isLayerOn = false, canAddNotes = false, picking, loadContent, isWrapped = false, isAllShown, live }: Props) {
    const { data: fetched, isLoading, error } = useJson<ThreadDiffFilePatch>(patchUrl(threadId, file.id), givenPatch === undefined);
    const data = givenPatch === undefined ? fetched : { path: file.path, oldPath: file.oldPath, status: file.status, isBinary: file.isBinary, isTooLarge: file.isTooLarge, patch: givenPatch };
    const patch = data?.patch ?? null;
    const blocks = useMemo(() => {
        try {
            return patch === null ? [] : parseBlocks(patch);
        } catch {
            return null;
        }
    }, [patch]);
    const extension = file.path.split('.').pop()?.toLowerCase() ?? '';
    const language = LANGUAGE_BY_EXTENSION[extension] ?? null;
    const [expandedGaps, setExpandedGaps] = useState<Set<string>>(new Set());
    const [content, setContent] = useState<string[] | null>(null);
    const [isLoadingContent, setIsLoadingContent] = useState(false);
    const [contentError, setContentError] = useState<string | null>(null);

    useEffect(() => {
        if (expandedGaps.size === 0 || content !== null || isLoadingContent) {
            return;
        }
        setIsLoadingContent(true);
        (loadContent ?? (() => threadContent(threadId, file.path)))()
            .then((text) => {
                const lines = text.split('\n');
                setContent(lines.length > 0 && lines[lines.length - 1] === '' ? lines.slice(0, -1) : lines);
            })
            .catch((failure: unknown) => {
                setContentError(failure instanceof Error ? failure.message : 'The hidden lines could not be loaded.');
                setExpandedGaps(new Set());
            })
            .finally(() => setIsLoadingContent(false));
    }, [expandedGaps, content, isLoadingContent, loadContent, threadId, file.path]);

    useEffect(() => {
        if (isAllShown !== undefined) {
            setExpandedGaps(isAllShown ? new Set((blocks ?? []).flatMap((block) => (block.kind === 'gap' ? [block.id] : []))) : new Set());
        }
    }, [isAllShown, blocks]);

    const root = useRef<HTMLDivElement>(null);
    const [selection, setSelection] = useState<DiffSelection | null>(null);
    const [isWriting, setIsWriting] = useState(false);
    const [openNoteId, setOpenNoteId] = useState<number | null>(null);
    const [selectionSlot, setSelectionSlot] = useState<HTMLElement | null>(null);
    const [justDone, setJustDone] = useState<Set<number>>(new Set());
    const previousStates = useRef<Map<number, string> | null>(null);

    // Every line on screen: the hunks and the gaps that were opened.
    const visible = useMemo(() => {
        const shown: Line[] = [];

        for (const block of blocks ?? []) {
            if (block.kind === 'lines') {
                shown.push(...block.lines);
            } else if (expandedGaps.has(block.id) && content !== null) {
                shown.push(...contextLines(content, block));
            }
        }

        return visibleLinesOf(shown);
    }, [blocks, expandedGaps, content]);
    const fileNotes = useMemo(() => (notes?.notes ?? []).filter((note): note is CodeNote => isCodeNote(note) && note.anchor.repo === file.repo && note.anchor.path === file.path), [notes?.notes, file.repo, file.path]);
    const placed = useMemo(() => placeNotes(fileNotes, visible), [fileNotes, visible]);
    const range = selection === null ? null : selectionRange(selection.anchorLine, selection.focusLine);
    const isLive = notes !== undefined && live?.isActive === true;
    const liveSpot = useLiveSpot(live?.thread ?? NO_THREAD, isLive ? { target: `code:${file.path}`, path: null } : null);
    const teammateDrafts = useMemo(() => placeDrafts(liveSpot.drafts, file, visible), [liveSpot.drafts, file, visible]);
    const draftAnchor = isLive && isWriting && range !== null && selection !== null ? ({ kind: 'lines', repo: file.repo, path: file.path, side: selection.side, startLine: range.startLine, endLine: range.endLine } as const) : null;
    const draftKey = draftAnchor === null ? '' : `${draftAnchor.side}:${draftAnchor.startLine}:${draftAnchor.endLine}`;

    // A note box I open is told to teammates on this file while it is open, and taken back when it closes.
    useEffect(() => {
        if (draftAnchor === null) {
            return;
        }

        liveLayer.sendDraft(draftAnchor, '');

        return () => liveLayer.endDraft();
        // draftKey stands for the anchor; the object changes on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [draftKey]);

    // A note that turns done while the page is open fades its lines once; the first load never does.
    useEffect(() => {
        const current = new Map(fileNotes.map((note) => [note.id, note.state as string]));
        const previous = previousStates.current;
        previousStates.current = current;
        const fresh = previous === null ? [] : fileNotes.filter((note) => note.state === 'done' && previous.has(note.id) && previous.get(note.id) !== 'done').map((note) => note.id);

        if (fresh.length === 0) {
            return;
        }

        setJustDone(new Set(fresh));
        const timer = window.setTimeout(() => setJustDone(new Set()), 2600);

        return () => window.clearTimeout(timer);
    }, [fileNotes]);

    // The floating Add note button and the editor hang from the right end of the last selected row.
    useEffect(() => {
        setSelectionSlot(range === null || selection === null ? null : (root.current?.querySelector<HTMLElement>(`[data-note-slot~="${lineKey(selection.side, range.endLine)}"]`) ?? null));
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the end line and side, the parts of range and selection it reads
    }, [range?.endLine, selection?.side, mode, blocks, expandedGaps, content]);

    const clearSelection = (): void => {
        setSelection(null);
        setIsWriting(false);
    };

    const hasSelection = selection !== null;

    useEffect(() => {
        if (!hasSelection) {
            return;
        }

        const clearOnEscape = (event: KeyboardEvent): void => {
            if (event.key === 'Escape') {
                clearSelection();
            }
        };

        document.addEventListener('keydown', clearOnEscape);

        return () => document.removeEventListener('keydown', clearOnEscape);
    }, [hasSelection]);

    const pickedRange = picking?.selection == null ? null : { side: picking.selection.side, ...selectionRange(picking.selection.anchorLine, picking.selection.focusLine) };

    const ui: DiffNoteUi | undefined =
        picking !== undefined
            ? {
                  hasPins: false,
                  canAdd: true,
                  isLayerOn: false,
                  selection: pickedRange,
                  covered: NO_NOTES,
                  pins: NO_NOTES,
                  justDone,
                  openId: null,
                  onSelect: (side, line, extend) => {
                      const next = extendSelection(picking.selection, side, line, extend, visible[side]);
                      const { startLine, endLine } = selectionRange(next.anchorLine, next.focusLine);
                      picking.onSelect(next, Array.from({ length: endLine - startLine + 1 }, (_, offset) => visible[side].get(startLine + offset) ?? ''));
                  },
                  onToggle: () => undefined,
                  onEdit: async () => undefined,
                  onRemove: async () => undefined,
              }
            : notes === undefined
            ? undefined
            : {
                  canAdd: canAddNotes,
                  isLayerOn,
                  selection: range === null || selection === null ? null : { side: selection.side, ...range },
                  covered: placed.covered,
                  pins: placed.pins,
                  justDone,
                  openId: openNoteId,
                  onSelect: (side, line, extend) => {
                      setIsWriting(false);
                      setSelection((current) => extendSelection(current, side, line, extend, visible[side]));
                  },
                  onToggle: (id) => setOpenNoteId((current) => (current === id ? null : id)),
                  onEdit: async (id, body) => void (await notes.update(id, body)),
                  onRemove: async (id) => {
                      await notes.remove(id);
                      setOpenNoteId(null);
                  },
              };

    const saveNote = async (body: string, isSentNow: boolean, files: File[]): Promise<void> => {
        if (selection === null || range === null || notes === undefined) {
            return;
        }

        const lines = Array.from({ length: range.endLine - range.startLine + 1 }, (_, offset) => visible[selection.side].get(range.startLine + offset) ?? '');

        await notes.add({ body, surface: 'code', anchor: { repo: file.repo, path: file.path, side: selection.side, startLine: range.startLine, endLine: range.endLine, lines } }, isSentNow, files);
        clearSelection();
    };

    let body;
    if (file.isBinary) {
        body = <p className="p-3 font-sans text-[12.5px] text-muted">{file.sizeBytes === null ? 'Binary file' : `Binary file, ${formatImageBytes(file.sizeBytes)}`}</p>;
    } else if (file.isTooLarge) {
        body = <p className="p-3 font-sans text-[12.5px] text-muted">Too large to show</p>;
    } else if (data === null) {
        body = isLoading ? <DiffSkeleton additions={file.additions} deletions={file.deletions} /> : <p className="p-3 font-sans text-[12.5px] text-muted">{error ?? 'The diff could not be loaded.'}</p>;
    } else if (blocks === null) {
        body = <p className="p-3 font-sans text-[12.5px] text-muted">The diff could not be read.</p>;
    } else if (patch === null || blocks.length === 0) {
        body = <p className="p-3 font-sans text-[12.5px] text-muted">No content changes</p>;
    } else {
        const rows = (lines: Line[]) => (mode === 'split' ? <Split lines={lines} language={language} ui={ui} /> : <Unified lines={lines} language={language} ui={ui} isWrapped={isWrapped} />);
        const render = (lines: Line[]) =>
            splitAtMarkers(lines, inline).map((part, index) => (
                <Fragment key={index}>
                    {part.lines.length > 0 && rows(part.lines)}
                    {part.markers.map((marker) => (
                        <div key={marker.id} className="border-y border-hair bg-panel font-sans text-[13px] leading-normal whitespace-normal first:border-t-0" data-testid="diff-inline-marker">
                            {marker.node}
                        </div>
                    ))}
                </Fragment>
            ));
        const canExpandFile = canExpand && file.status !== 'deleted' && file.status !== 'added';

        body = blocks.map((block, index) => {
            if (block.kind === 'lines') {
                return <Fragment key={index}>{render(block.lines)}</Fragment>;
            }
            if (!canExpandFile) {
                return block.newTo === null ? null : (
                    <div key={index} className="border-y border-hair bg-panel-2 px-3 py-1 text-center font-sans text-[11.5px] text-muted first:border-t-0" data-testid="changes-diff-gap-static">
                        {block.newTo - block.newFrom + 1} unchanged {block.newTo - block.newFrom === 0 ? 'line' : 'lines'}
                    </div>
                );
            }
            if (expandedGaps.has(block.id) && content !== null) {
                const lines = contextLines(content, block);
                return lines.length === 0 ? null : <Fragment key={index}>{render(lines)}</Fragment>;
            }
            const count = block.newTo === null ? (content === null ? null : Math.max(0, content.length - block.newFrom + 1)) : block.newTo - block.newFrom + 1;
            if (count === 0) {
                return null;
            }

            return <GapRow key={index} gap={block} count={count} isLoading={expandedGaps.has(block.id) && isLoadingContent} error={contentError} onExpand={() => { setContentError(null); setExpandedGaps((current) => new Set(current).add(block.id)); }} />;
        });
    }

    const unplaced = blocks === null ? [] : unplacedMarkers(inline, visible);

    return (
        <div ref={root} className="font-mono text-[12px] leading-5 text-body" data-testid="changes-diff-viewer">
            {unplaced.map((marker) => (
                <div key={marker.id} className="border-b border-hair bg-panel font-sans text-[13px] leading-normal whitespace-normal" data-testid="diff-inline-marker" data-placed="false">
                    {marker.node}
                </div>
            ))}
            {body}
            {[...teammateDrafts].flatMap(([slotKey, entries]) => entries.map((entry) => <RowDraft key={`${slotKey}:${entry.person.id}`} root={root} slotKey={slotKey} person={entry.person} text={entry.text} watch={`${mode}:${expandedGaps.size}:${blocks?.length ?? 0}:${content?.length ?? 0}`} />))}
            {range !== null && selection !== null && !isWriting && (
                <FloatingBox anchor={selectionSlot} placement="above" inset={12} className="rounded-control border border-hair bg-panel shadow-overlay">
                    <button type="button" className="inline-flex h-[26px] cursor-pointer items-center gap-1.5 whitespace-nowrap px-2.5 font-sans text-[12px] text-body" onClick={() => setIsWriting(true)} data-testid="note-add-button">
                        <MapPin size={12} aria-hidden />
                        Add note
                    </button>
                </FloatingBox>
            )}
            {range !== null && selection !== null && isWriting && (
                <FloatingBox anchor={selectionSlot} placement="below" inset={12}>
                    <NoteEditor label={`New note · ${lineLabel(range.startLine, range.endLine)}`} canSendNow canAttach onSave={saveNote} onCancel={clearSelection} onBodyChange={draftAnchor === null ? undefined : (body) => liveLayer.sendDraft(draftAnchor, body)} />
                </FloatingBox>
            )}
        </div>
    );
}
