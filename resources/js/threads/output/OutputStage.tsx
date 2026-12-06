import { useEffect, useMemo, useRef, useState } from 'react';
import { FloatingBox } from '@/threads/notes/FloatingBox';
import { NoteEditor } from '@/threads/notes/NoteEditor';
import { TeammateDraft } from '@/threads/notes/DraftBubble';
import { NoteMark } from '@/threads/notes/NoteMark';
import { NotePin, elementLabel } from '@/threads/notes/NotePin';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import type { SharedFileNote } from '@/types/thread-notes';
import { pagePosition, type FrameAnchor, type FrameRect } from './frameMessages';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import type { Spot } from '@/threads/presence/liveLayer';
import type { ThreadData } from '@/types/threads';
import { LiveCursors } from './LiveCursors';
import { useOutputFrame } from './useOutputFrame';

/** How long the tint over an element lasts after Claude finishes its note. */
const JUST_DONE_MILLISECONDS = 2600;

/** Space above a note's element when the frame scrolls to it. */
const SCROLL_MARGIN = 80;

const PIN_SIZE = 22;

type Draft = { anchor: FrameAnchor; rect: FrameRect; version: number };

type Props = {
    src: string;
    title: string;
    artifactId: string;
    /** The version `src` shows, which a new note is saved against. */
    version: number;
    isNoteMode: boolean;
    notes: ThreadNotesHandle;
    /** The notes to pin on this version's elements; empty where no pins belong. */
    shownNotes: SharedFileNote[];
    focusNoteNumber?: number | null;
    /** Changes each time a note is asked for, so asking for the same note again works. */
    focusToken?: number;
    isLayerOn: boolean;
    onKey: (key: 'n' | 'Escape') => void;
    /** Called after a note is saved, so the caller can leave note mode. */
    onNoteSaved: () => void;
    keepScrollOnReload?: boolean;
    thread: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>;
    /** Where this person is while the frame shows; null where teammates' pointers and drafts do not belong. */
    spot: Spot | null;
    /** The followed teammate's scroll as a fraction of the scrollable height; null while nobody is followed or they have not scrolled. */
    followScrollY?: number | null;
};

function boxStyle(rect: FrameRect, scroll: { x: number; y: number }): React.CSSProperties {
    const { left, top } = pagePosition(rect, scroll);

    return { position: 'absolute', left, top, width: rect.width, height: rect.height };
}

/**
 * A shared file in a sandboxed frame with an overlay on top in the page's own coordinates: the outline under the
 * pointer, a pin at each noted element, and the editor for a new note. The frame keeps showing the version it had
 * while an editor is open, and comes back to the same scroll position when it switches to a newer one.
 */
export function OutputStage({ src, title, artifactId, version, isNoteMode, notes, shownNotes, focusNoteNumber = null, focusToken = 0, isLayerOn, onKey, onNoteSaved, keepScrollOnReload = true, thread, spot, followScrollY = null }: Props) {
    const [frame, setFrame] = useState<HTMLIFrameElement | null>(null);
    const [overlay, setOverlay] = useState<HTMLDivElement | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [shown, setShown] = useState({ src, version });
    const [openNumber, setOpenNumber] = useState<number | null>(null);
    const [justDone, setJustDone] = useState<Set<number>>(new Set());
    const [draftSlot, setDraftSlot] = useState<HTMLElement | null>(null);
    const output = useOutputFrame(frame, shown.src);
    const live = useLiveSpot(thread, spot);
    const teammateDrafts = useMemo(() => live.drafts.flatMap((entry) => (entry.anchor.kind === 'element' ? [{ person: entry.person, anchor: entry.anchor.element, text: entry.text }] : [])), [live.drafts]);
    const isSharingPointer = live.others.length > 0 && live.isPointerVisible;
    const isNoteModeRef = useRef(isNoteMode);
    const draftRef = useRef<Draft | null>(null);
    const versionRef = useRef(shown.version);
    const scrollRef = useRef(output.scroll);
    const restoreScroll = useRef<{ x: number; y: number } | null>(null);
    const previousStates = useRef<Map<number, string> | null>(null);
    const handledFocus = useRef<string | null>(null);
    isNoteModeRef.current = isNoteMode;
    draftRef.current = draft;
    versionRef.current = shown.version;
    scrollRef.current = output.scroll;

    // The frame stays on the version it had while a draft is open.
    useEffect(() => {
        if (draft === null && (shown.src !== src || shown.version !== version)) {
            if (keepScrollOnReload) {
                restoreScroll.current = scrollRef.current;
            }
            setShown({ src, version });
        }
    }, [src, version, draft, shown.src, shown.version, keepScrollOnReload]);

    const { scrollTo, setMode, track, setPointerReports, onPointer } = output;

    // The frame reports my pointer only while somebody else is on this file and I let them see it.
    useEffect(() => setPointerReports(isSharingPointer), [isSharingPointer, setPointerReports]);

    // A followed teammate's scroll moves this frame; my own scrolling is left alone until their next scroll.
    useEffect(() => {
        if (followScrollY !== null && output.isReady && output.scroll.maxY !== null) {
            scrollTo(0, followScrollY * output.scroll.maxY);
        }
    }, [followScrollY, output.isReady, output.scroll.maxY, scrollTo]);

    // Where I am scrolled is told to teammates on this file, so they can follow; it is told again when somebody arrives.
    const isFollowing = followScrollY !== null;
    const hasCompany = live.others.length > 0;
    const scrollFraction = output.scroll.maxY !== null && output.scroll.maxY > 0 ? Math.min(1, Math.max(0, output.scroll.y / output.scroll.maxY)) : null;

    useEffect(() => {
        if (spot !== null && hasCompany && !isFollowing && scrollFraction !== null) {
            liveLayer.reportScroll(scrollFraction);
        }
    }, [spot === null, hasCompany, isFollowing, scrollFraction]);

    useEffect(() => onPointer((pointer) => (pointer.anchor === null ? liveLayer.hideCursor() : liveLayer.sendCursor(pointer.anchor, pointer.x, pointer.y, pointer.mode))), [onPointer]);

    useEffect(() => {
        if (output.isReady && restoreScroll.current !== null) {
            scrollTo(restoreScroll.current.x, restoreScroll.current.y);
            restoreScroll.current = null;
        }
    }, [output.isReady, scrollTo]);

    useEffect(() => setMode(isNoteMode), [isNoteMode, setMode, output.isReady]);

    const anchorsKey = JSON.stringify(
        shownNotes
            .map((note) => [note.id, note.anchor.yakId, note.anchor.selector, note.anchor.tag, note.anchor.text])
            .concat(draft === null ? [] : [['draft', draft.anchor.id, draft.anchor.selector, draft.anchor.tag, draft.anchor.text]])
            .concat(live.cursors.map((cursor) => [`cursor:${cursor.person.id}`, cursor.anchor.id, cursor.anchor.selector, cursor.anchor.tag, cursor.anchor.text]))
            .concat(teammateDrafts.map((entry) => [`draft:${entry.person.id}`, entry.anchor.id, entry.anchor.selector, entry.anchor.tag, entry.anchor.text])),
    );

    useEffect(() => {
        track([
            ...shownNotes.map((note) => ({ key: String(note.id), anchor: { id: note.anchor.yakId, selector: note.anchor.selector, tag: note.anchor.tag, text: note.anchor.text } })),
            ...(draft === null ? [] : [{ key: 'draft', anchor: draft.anchor }]),
            ...live.cursors.map((cursor) => ({ key: `cursor:${cursor.person.id}`, anchor: cursor.anchor })),
            ...teammateDrafts.map((entry) => ({ key: `draft:${entry.person.id}`, anchor: entry.anchor })),
        ]);
        // anchorsKey stands for the anchors; the arrays themselves change on every render.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [anchorsKey, track, output.isReady]);

    // A draft I open is told to teammates on this file while it is open, and taken back when it closes or the stage goes.
    useEffect(() => {
        if (draft === null) {
            return;
        }

        liveLayer.sendDraft({ kind: 'element', element: draft.anchor }, '');

        return () => liveLayer.endDraft();
    }, [draft]);

    // Only a pick that arrives while note mode is on opens an editor, and one editor at a time.
    const { onPick, onKey: onFrameKey } = output;

    useEffect(
        () =>
            onPick((pick) => {
                if (!isNoteModeRef.current || draftRef.current !== null) {
                    return;
                }
                setDraft({ anchor: pick.anchor, rect: pick.rect, version: versionRef.current });
            }),
        [onPick],
    );

    useEffect(() => onFrameKey(onKey), [onFrameKey, onKey]);

    // A note that turns done while the stage is open tints its element once; the first load never does.
    useEffect(() => {
        const current = new Map(shownNotes.map((note) => [note.id, note.state as string]));
        const previous = previousStates.current;
        previousStates.current = current;
        const fresh = previous === null ? [] : shownNotes.filter((note) => note.state === 'done' && previous.has(note.id) && previous.get(note.id) !== 'done').map((note) => note.id);

        if (fresh.length === 0) {
            return;
        }

        setJustDone(new Set(fresh));
        const timer = window.setTimeout(() => setJustDone(new Set()), JUST_DONE_MILLISECONDS);

        return () => window.clearTimeout(timer);
    }, [shownNotes]);

    // Show pin: scroll to the note's element and open its bubble once its rectangle is known.
    const focusedNote = focusNoteNumber === null ? undefined : shownNotes.find((note) => note.number === focusNoteNumber);
    const focusedRect = focusedNote === undefined ? null : (output.rects[String(focusedNote.id)] ?? null);

    useEffect(() => {
        if (focusNoteNumber === null) {
            handledFocus.current = null;

            return;
        }

        const key = `${focusNoteNumber}:${focusToken}`;

        if (focusedNote === undefined || focusedRect === null || handledFocus.current === key) {
            return;
        }

        handledFocus.current = key;
        scrollTo(focusedRect.x, Math.max(0, focusedRect.y - SCROLL_MARGIN));
        setOpenNumber(focusedNote.number);
    }, [focusNoteNumber, focusToken, focusedNote, focusedRect, scrollTo]);

    const width = overlay?.clientWidth ?? 0;
    const height = overlay?.clientHeight ?? 0;
    const draftRect = draft === null ? null : (output.rects.draft ?? draft.rect);
    const openNote = openNumber === null ? undefined : shownNotes.find((note) => note.number === openNumber);
    const openRect = openNote === undefined ? null : (output.rects[String(openNote.id)] ?? null);
    const isInside = (rect: FrameRect): boolean => {
        const { left, top } = pagePosition(rect, output.scroll);

        return left + rect.width >= 0 && top + rect.height >= 0 && left <= width && top <= height;
    };
    const pinned = useMemo(() => shownNotes.filter((note) => output.rects[String(note.id)] != null), [shownNotes, output.rects]);

    const save = async (body: string): Promise<void> => {
        if (draft === null) {
            return;
        }

        await notes.add({ body, surface: 'shared_file', anchor: { artifactId, version: draft.version, yakId: draft.anchor.id, selector: draft.anchor.selector, tag: draft.anchor.tag, text: draft.anchor.text, elementPath: draft.anchor.path ?? null } });
        setDraft(null);
        onNoteSaved();
    };

    return (
        <div className="relative min-h-0 flex-1 bg-white" data-testid="output-stage">
            <iframe ref={setFrame} src={shown.src} title={title} sandbox="allow-scripts" referrerPolicy="same-origin" className="absolute inset-0 size-full border-0 bg-white" data-testid="output-frame" />
            <div ref={setOverlay} className="pointer-events-none absolute inset-0 overflow-hidden" data-testid="output-overlay">
                {isNoteMode && output.hover !== null && <div className="output-hover" style={boxStyle(output.hover, output.scroll)} data-testid="output-hover" />}

                {openRect !== null && <div className="output-pinned" style={boxStyle(openRect, output.scroll)} data-testid="output-pinned" />}

                {pinned.map((note) => {
                    const rect = output.rects[String(note.id)] as FrameRect;

                    if (!isInside(rect)) {
                        return null;
                    }

                    const { left, top } = pagePosition(rect, output.scroll);

                    return (
                        <div key={note.id} style={{ position: 'absolute', left: Math.min(left + rect.width - PIN_SIZE / 2, width - PIN_SIZE - 6), top: Math.max(2, top - PIN_SIZE / 2) }} className="pointer-events-auto flex items-center gap-1.5">
                            <NotePin
                                note={note}
                                isOpen={openNumber === note.number}
                                onToggle={() => setOpenNumber((current) => (current === note.number ? null : note.number))}
                                isLayerOn={isLayerOn}
                                onEdit={async (body) => void (await notes.update(note.id, body))}
                                onRemove={() => notes.remove(note.id)}
                            />
                            {note.state === 'done' && <NoteMark note={note} isLayerOn={isLayerOn} />}
                        </div>
                    );
                })}

                {shownNotes
                    .filter((note) => justDone.has(note.id) && output.rects[String(note.id)] != null)
                    .map((note) => (
                        <div key={`tint-${note.id}`} className="note-just-done" style={boxStyle(output.rects[String(note.id)] as FrameRect, output.scroll)} data-testid="note-just-done" />
                    ))}

                <LiveCursors cursors={live.cursors} rects={output.rects} scroll={output.scroll} width={width} height={height} />

                {teammateDrafts.map((entry) => {
                    const rect = output.rects[`draft:${entry.person.id}`];

                    return rect == null || !isInside(rect) ? null : <TeammateDraft key={entry.person.id} person={entry.person} text={entry.text} rect={rect} scroll={output.scroll} />;
                })}

                {draft !== null && draftRect !== null && (
                    <>
                        <div className="output-pinned" style={boxStyle(draftRect, output.scroll)} />
                        <span ref={setDraftSlot} style={boxStyle(draftRect, output.scroll)} aria-hidden />
                        <FloatingBox anchor={draftSlot}>
                            <NoteEditor label={`New note · ${elementLabel(draft.anchor)}`} onSave={save} onCancel={() => setDraft(null)} onBodyChange={(body) => liveLayer.sendDraft({ kind: 'element', element: draft.anchor }, body)} />
                        </FloatingBox>
                    </>
                )}
            </div>
        </div>
    );
}
