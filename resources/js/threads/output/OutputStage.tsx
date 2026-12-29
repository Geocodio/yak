import { cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { isSafePreviewPath } from './frameMessages';
import { FloatingBox } from '@/threads/notes/FloatingBox';
import { NoteEditor } from '@/threads/notes/NoteEditor';
import { TeammateDraft } from '@/threads/notes/DraftBubble';
import { NoteMark } from '@/threads/notes/NoteMark';
import { NotePin, elementLabel } from '@/threads/notes/NotePin';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { isSharedFileNote, type AppNote, type SharedFileNote } from '@/types/thread-notes';
import { pagePosition, type FrameAnchor, type FrameRect } from './frameMessages';
import { useElementWidth } from '@/lib/useElementWidth';
import { liveLayer, useLiveSpot } from '@/threads/presence/useLiveLayer';
import type { Spot } from '@/threads/presence/liveLayer';
import type { ThreadData } from '@/types/threads';
import type { PreviewPageState } from '@/threads/panels/preview/previewTroubleRules';
import { LiveCursors } from './LiveCursors';
import { pageLayout, scaled } from './pageScale';
import { useReportWriting } from './pageWriting';
import { useOutputFrame } from './useOutputFrame';

/** How long the tint over an element lasts after Claude finishes its note. */
const JUST_DONE_MILLISECONDS = 2600;

/** Space above a note's element when the frame scrolls to it. */
const SCROLL_MARGIN = 80;

const PIN_SIZE = 22;

/** How long the stage's size must hold still before Show pin trusts the frame's layout, so a dock that is still opening never sends the scroll to the wrong place. */
const SETTLED_SIZE_MILLISECONDS = 120;

/** The element's size once it stops changing; zero until then. */
function useSettledSize(element: HTMLElement | null): { width: number; height: number } {
    const [size, setSize] = useState({ width: 0, height: 0 });

    useEffect(() => {
        if (element === null) {
            return;
        }

        let timer = 0;
        const observer = new ResizeObserver(() => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => setSize({ width: element.clientWidth, height: element.clientHeight }), SETTLED_SIZE_MILLISECONDS);
        });
        observer.observe(element);

        return () => {
            observer.disconnect();
            window.clearTimeout(timer);
        };
    }, [element]);

    return size;
}

/** What the stage shows: a version of a shared file, saved against that version, or the running app at a page. */
export type OutputStageTarget = { kind: 'shared_file'; artifactId: string; version: number } | { kind: 'app'; path: string; app: string | null };

type TrackedElement = { id: string | null; selector: string; tag: string; text: string };

function elementOf(note: SharedFileNote | AppNote): TrackedElement {
    return { id: isSharedFileNote(note) ? note.anchor.yakId : null, selector: note.anchor.selector, tag: note.anchor.tag, text: note.anchor.text };
}

/** The page a note on the app is saved against: the page the frame reported, else the address bar's, else the root. */
function appPath(reported: string | null, fallback: string): string {
    const candidate = reported ?? fallback.split('#')[0];

    return isSafePreviewPath(candidate) ? candidate : '/';
}

type Draft = { anchor: FrameAnchor; rect: FrameRect; version: number };

type Props = {
    src: string;
    title: string;
    /** What `src` shows, which a new note is saved against. */
    target: OutputStageTarget;
    /** The frame's sandbox; a shared file runs in an opaque origin, the running app keeps its own. */
    sandbox?: string;
    referrerPolicy?: React.HTMLAttributeReferrerPolicy;
    /** The origin the framed page must have; null for a shared file, which has none to check. */
    origin?: string | null;
    onFrameLoad?: () => void;
    /** Lays the page out at least this wide, whatever room the stage has; null takes the width of the stage. */
    pageWidth?: number | null;
    /** With a page width: shrinks the page until its whole width shows. Off, it keeps its real size and scrolls sideways. */
    isFit?: boolean;
    /** Changes when the frame must load `src` again, as for a page the person clicked away from. Waits for an open draft. */
    loadCount?: number;
    /** Told when the frame's notes script becomes ready, and when a new page loads in the frame. */
    onReadyChange?: (isReady: boolean) => void;
    /** Told how many pages have started in the frame, so that each new one counts. */
    onStartCountChange?: (count: number) => void;
    /** Told the page the frame is on, as its notes script reports it; null before the first report. */
    onLocationChange?: (path: string | null) => void;
    /** Told when the framed page says that it is empty or that its app does not answer. */
    onPageStateChange?: (state: PreviewPageState) => void;
    isNoteMode: boolean;
    notes: ThreadNotesHandle;
    /** The notes to pin on this version's elements; empty where no pins belong. */
    shownNotes: Array<SharedFileNote | AppNote>;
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
export function OutputStage({ src, title, target, sandbox = 'allow-scripts', referrerPolicy = 'same-origin', origin = null, onFrameLoad, pageWidth = null, isFit = true, loadCount = 0, onReadyChange, onStartCountChange, onLocationChange, onPageStateChange, isNoteMode, notes, shownNotes, focusNoteNumber = null, focusToken = 0, isLayerOn, onKey, onNoteSaved, keepScrollOnReload = true, thread, spot, followScrollY = null }: Props) {
    const version = target.kind === 'shared_file' ? target.version : 0;
    const [frame, setFrame] = useState<HTMLIFrameElement | null>(null);
    const [overlay, setOverlay] = useState<HTMLDivElement | null>(null);
    const [draft, setDraft] = useState<Draft | null>(null);
    const [shown, setShown] = useState({ src, version, loadCount });
    const [openNumber, setOpenNumber] = useState<number | null>(null);
    const [justDone, setJustDone] = useState<Set<number>>(new Set());
    const [draftSlot, setDraftSlot] = useState<HTMLElement | null>(null);
    const [measureStage, stageWidth] = useElementWidth<HTMLDivElement>();
    const stage = useRef<HTMLDivElement | null>(null);
    const setStage = useCallback((element: HTMLDivElement | null) => {
        stage.current = element;

        return measureStage(element);
    }, [measureStage]);
    const layout = pageLayout(stageWidth, pageWidth, isFit);
    const framed = useOutputFrame(frame, shown.src, origin);
    const { scale } = layout;
    const { scrollTo: scrollFrame } = framed;
    const scrollTo = useCallback((x: number, y: number) => scrollFrame(x / scale, y / scale), [scrollFrame, scale]);
    // The overlay lies on the stage and not in the page, so what the frame reports is drawn at the size the page shows at.
    const output = scale === 1 ? framed : {
        ...framed,
        scroll: scaled(framed.scroll, scale),
        hover: framed.hover === null ? null : scaled(framed.hover, scale),
        rects: Object.fromEntries(Object.entries(framed.rects).map(([key, rect]) => [key, rect === null ? null : scaled(rect, scale)])),
    };
    useReportWriting(output.isTyping);
    const isIdea = usePage<{ idea?: object }>().props.idea !== undefined;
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
        if (draft === null && (shown.src !== src || shown.version !== version || shown.loadCount !== loadCount)) {
            if (keepScrollOnReload && shown.loadCount === loadCount) {
                restoreScroll.current = scrollRef.current;
            }
            setShown({ src, version, loadCount });
        }
    }, [src, version, loadCount, draft, shown.src, shown.version, shown.loadCount, keepScrollOnReload]);

    const { setMode, track, setPointerReports, onPointer } = output;

    useEffect(() => onReadyChange?.(output.isReady), [output.isReady, onReadyChange]);
    useEffect(() => onStartCountChange?.(output.startCount), [output.startCount, onStartCountChange]);
    useEffect(() => onLocationChange?.(output.location), [output.location, onLocationChange]);
    useEffect(() => onPageStateChange?.(output.pageState), [output.pageState, onPageStateChange]);

    // The frame reports my pointer only while somebody else is on this file and I let them see it.
    useEffect(() => setPointerReports(isSharingPointer), [isSharingPointer, setPointerReports]);

    // A followed teammate's scroll moves this frame; my own scrolling is left alone until their next scroll.
    useEffect(() => {
        if (followScrollY !== null && output.isReady && output.scroll.maxY !== null) {
            scrollTo(0, followScrollY * output.scroll.maxY);
        }
    }, [followScrollY, output.isReady, output.scroll.maxY, scrollTo]);

    // Where I am scrolled is told to teammates on this file, so they can follow; it is told again when somebody arrives.
    // The running app is followed by its page address only, because each person has their own session in it.
    const isFollowing = followScrollY !== null;
    const hasCompany = live.others.length > 0;
    const scrollFraction = output.scroll.maxY !== null && output.scroll.maxY > 0 ? Math.min(1, Math.max(0, output.scroll.y / output.scroll.maxY)) : null;

    const hasSpot = spot !== null;

    useEffect(() => {
        if (target.kind === 'shared_file' && hasSpot && hasCompany && !isFollowing && scrollFraction !== null) {
            liveLayer.reportScroll(scrollFraction);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- reports when the scroll or company changes, not when the target does
    }, [hasSpot, hasCompany, isFollowing, scrollFraction]);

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
            .map((note) => [note.id, elementOf(note).id, note.anchor.selector, note.anchor.tag, note.anchor.text])
            .concat(draft === null ? [] : [['draft', draft.anchor.id, draft.anchor.selector, draft.anchor.tag, draft.anchor.text]])
            .concat(live.cursors.map((cursor) => [`cursor:${cursor.person.id}`, cursor.anchor.id, cursor.anchor.selector, cursor.anchor.tag, cursor.anchor.text]))
            .concat(teammateDrafts.map((entry) => [`draft:${entry.person.id}`, entry.anchor.id, entry.anchor.selector, entry.anchor.tag, entry.anchor.text])),
    );

    useEffect(() => {
        track([
            ...shownNotes.map((note) => ({ key: String(note.id), anchor: elementOf(note) })),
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

    const { width, height } = useSettledSize(overlay);

    // Show pin: scroll to the note's element and open its bubble once its rectangle is known and the stage has stopped resizing.
    const focusedNote = focusNoteNumber === null ? undefined : shownNotes.find((note) => note.number === focusNoteNumber);
    const focusedRect = focusedNote === undefined ? null : (output.rects[String(focusedNote.id)] ?? null);

    useEffect(() => {
        if (focusNoteNumber === null) {
            handledFocus.current = null;

            return;
        }

        const key = `${focusNoteNumber}:${focusToken}`;

        if (focusedNote === undefined || focusedRect === null || width === 0 || handledFocus.current === key) {
            return;
        }

        handledFocus.current = key;
        scrollTo(focusedRect.x, Math.max(0, focusedRect.y - SCROLL_MARGIN));
        // At its real size a page can be wider than the stage, which then scrolls sideways itself. A pin sits on the right edge of its element.
        const pinX = focusedRect.x + focusedRect.width;
        const view = stage.current;
        if (view !== null && (pinX < view.scrollLeft + SCROLL_MARGIN || pinX > view.scrollLeft + view.clientWidth - SCROLL_MARGIN)) {
            view.scrollTo({ left: pinX - view.clientWidth / 2 });
        }
        setOpenNumber(focusedNote.number);
    }, [focusNoteNumber, focusToken, focusedNote, focusedRect, width, scrollTo]);

    const draftRect = draft === null ? null : (output.rects.draft ?? scaled(draft.rect, scale));
    const openNote = openNumber === null ? undefined : shownNotes.find((note) => note.number === openNumber);
    const openRect = openNote === undefined ? null : (output.rects[String(openNote.id)] ?? null);
    const isInside = (rect: FrameRect): boolean => {
        const { left, top } = pagePosition(rect, output.scroll);

        return left + rect.width >= 0 && top + rect.height >= 0 && left <= width && top <= height;
    };
    const pinned = useMemo(() => shownNotes.filter((note) => output.rects[String(note.id)] != null), [shownNotes, output.rects]);

    const save = async (body: string, isSentNow: boolean, files: File[]): Promise<void> => {
        if (draft === null) {
            return;
        }

        const { anchor } = draft;

        if (target.kind === 'shared_file') {
            await notes.add({ body, surface: 'shared_file', anchor: { artifactId: target.artifactId, version: draft.version, yakId: anchor.id, selector: anchor.selector, tag: anchor.tag, text: anchor.text, elementPath: anchor.path ?? null } }, isSentNow, files);
        } else {
            await notes.add({ body, surface: 'app', anchor: { app: target.app, path: appPath(output.location, target.path), selector: anchor.selector, tag: anchor.tag, text: anchor.text, elementPath: anchor.path ?? null, frameWidth: Math.round(frame?.clientWidth ?? 0), rect: draft.rect } }, isSentNow, files);
        }

        setDraft(null);
        onNoteSaved();
    };

    return (
        <div ref={setStage} className={cn('relative min-h-0 flex-1 bg-white', !isFit && 'overflow-x-auto overflow-y-hidden')} data-testid="output-stage">
            <div className="relative size-full" style={isFit || layout.width === null ? undefined : { width: layout.width }}>
            {/* The notes script reads the name before the page runs, and the Mac app finds the running app's frame by it. */}
            <iframe key={shown.loadCount} ref={setFrame} name={isIdea ? 'yak-idea-page' : target.kind === 'app' ? 'yak-preview' : undefined} src={shown.src} title={title} sandbox={sandbox} referrerPolicy={referrerPolicy} onLoad={onFrameLoad} className="absolute top-0 left-0 size-full origin-top-left border-0 bg-white" style={layout.width === null ? undefined : { width: layout.width, height: `${100 / scale}%`, transform: `scale(${scale})` }} data-testid="output-frame" />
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
                        <div key={note.id} style={{ position: 'absolute', left: Math.min(left + rect.width - PIN_SIZE / 2, width - PIN_SIZE - 6), top: Math.max(2, top - PIN_SIZE / 2) }} className="output-pin-layer pointer-events-auto flex items-center gap-1.5">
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
                            <NoteEditor label={`New note · ${elementLabel(draft.anchor)}`} canSendNow canAttach onSave={save} onCancel={() => setDraft(null)} onBodyChange={(body) => liveLayer.sendDraft({ kind: 'element', element: draft.anchor }, body)} />
                        </FloatingBox>
                    </>
                )}
            </div>
            </div>
        </div>
    );
}
