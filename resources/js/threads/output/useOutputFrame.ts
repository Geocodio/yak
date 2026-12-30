import { useCallback, useEffect, useRef, useState } from 'react';
import { acceptsFrameMessage, readFrameMessage, type FrameAnchor, type FrameMessage, type FrameRect } from './frameMessages';
import type { PreviewPageState } from '@/threads/panels/preview/previewTroubleRules';

type Pick = { anchor: FrameAnchor; rect: FrameRect };
type TrackedAnchor = { key: string; anchor: FrameAnchor };
type PointerReport = { anchor: FrameAnchor | null; x: number; y: number; mode: 'point' | 'note' };
export type TurnKey = Extract<FrameMessage, { type: 'yak.notes.turn' }>['key'];
export type CaseAsk = { id: number; step: Record<string, unknown> } | { id: number; expect: string[] };

export type OutputFrame = {
    isReady: boolean;
    /** How many pages have started in the frame. A page after another one leaves `isReady` on. */
    startCount: number;
    /** A person changes a field of the framed page now. */
    isTyping: boolean;
    /** The framed page's path and query as its script last reported it; null before the first report. */
    location: string | null;
    /** What is wrong with the framed page, as the page itself reports it. */
    pageState: PreviewPageState;
    /** `pageHeight` is the full height of the framed page, which is never less than the frame. */
    scroll: { x: number; y: number; maxY: number | null; pageHeight: number | null };
    rects: Record<string, FrameRect | null>;
    hover: FrameRect | null;
    setMode: (on: boolean) => void;
    track: (anchors: TrackedAnchor[]) => void;
    scrollTo: (x: number, y: number) => void;
    setPointerReports: (on: boolean) => void;
    /** Asks the page to take one step of a review case, or to look for its texts. The answer comes with the same id. */
    askCase: (ask: CaseAsk) => void;
    onCase: (handler: (answer: { id: number; error: string | null }) => void) => () => void;
    onPick: (handler: (pick: Pick) => void) => () => void;
    onKey: (handler: (key: 'n' | 'Escape') => void) => () => void;
    /** An arrow or Escape that was pressed inside the framed page and that the page has no use for. */
    onTurnKey: (handler: (key: TurnKey) => void) => () => void;
    onPointer: (handler: (pointer: PointerReport) => void) => () => void;
};

/**
 * Talks to the notes script inside a frame. The page in the frame can post anything, so only messages whose source is
 * this frame's own window and whose shape and size pass `readFrameMessage` count. With an `origin` (the running app),
 * the message must also come from that origin and every post goes to it; without one (a shared file in an opaque
 * origin) the posts go to any origin.
 * Nothing goes to the frame before its `ready`; then the latest mode, anchors and scroll are sent at once.
 */
export function useOutputFrame(frame: HTMLIFrameElement | null, src: string, origin: string | null = null): OutputFrame {
    const [isReady, setIsReady] = useState(false);
    const [startCount, setStartCount] = useState(0);
    const [isTyping, setIsTyping] = useState(false);
    const [scroll, setScroll] = useState<OutputFrame['scroll']>({ x: 0, y: 0, maxY: null, pageHeight: null });
    const [rects, setRects] = useState<Record<string, FrameRect | null>>({});
    const [hover, setHover] = useState<FrameRect | null>(null);
    const [location, setLocation] = useState<string | null>(null);
    const [pageState, setPageState] = useState<PreviewPageState>(null);
    const readyRef = useRef(false);
    const modeRef = useRef(false);
    const pointerReportsRef = useRef(false);
    const anchorsRef = useRef<TrackedAnchor[]>([]);
    const scrollToRef = useRef<{ x: number; y: number } | null>(null);
    const caseHandlers = useRef(new Set<(answer: { id: number; error: string | null }) => void>());
    const pickHandlers = useRef(new Set<(pick: Pick) => void>());
    const keyHandlers = useRef(new Set<(key: 'n' | 'Escape') => void>());
    const turnKeyHandlers = useRef(new Set<(key: TurnKey) => void>());
    const pointerHandlers = useRef(new Set<(pointer: PointerReport) => void>());

    const post = useCallback(
        (message: unknown): void => {
            frame?.contentWindow?.postMessage(message, origin ?? '*');
        },
        [frame, origin],
    );

    useEffect(() => {
        readyRef.current = false;
        setIsReady(false);
        setIsTyping(false);
        setLocation(null);
        setPageState(null);
        setHover(null);
    }, [src, frame]);

    useEffect(() => {
        const receive = (event: MessageEvent): void => {
            if (!acceptsFrameMessage(event, frame?.contentWindow ?? null, origin)) {
                return;
            }

            const message: FrameMessage | null = readFrameMessage(event.data);

            if (message === null) {
                return;
            }

            switch (message.type) {
                case 'yak.notes.ready':
                    readyRef.current = true;
                    setIsReady(true);
                    setStartCount((count) => count + 1);
                    setPageState(null);
                    setIsTyping(false);
                    setScroll({ x: 0, y: 0, maxY: null, pageHeight: null });
                    post({ type: 'yak.notes.mode', on: modeRef.current });
                    post({ type: 'yak.notes.share', pointer: pointerReportsRef.current });
                    post({ type: 'yak.notes.track', anchors: anchorsRef.current });
                    if (scrollToRef.current !== null) {
                        post({ type: 'yak.notes.scrollTo', ...scrollToRef.current });
                        scrollToRef.current = null;
                    }
                    break;
                case 'yak.notes.pick':
                    pickHandlers.current.forEach((handler) => handler({ anchor: message.anchor, rect: message.rect }));
                    break;
                case 'yak.notes.case':
                    caseHandlers.current.forEach((handler) => handler({ id: message.id, error: message.error }));
                    break;
                case 'yak.notes.hover':
                    setHover(message.rect);
                    break;
                case 'yak.notes.rects':
                    setRects(Object.fromEntries(message.items.map((item) => [item.key, item.rect])));
                    break;
                case 'yak.notes.scroll':
                    setScroll({ x: message.x, y: message.y, maxY: message.maxY, pageHeight: message.pageHeight });
                    break;
                case 'yak.notes.pointer':
                    pointerHandlers.current.forEach((handler) => handler({ anchor: message.anchor, x: message.x, y: message.y, mode: message.mode }));
                    break;
                case 'yak.notes.typing':
                    setIsTyping(message.on);
                    break;
                case 'yak.notes.location':
                    setLocation(message.path);
                    break;
                case 'yak.notes.empty':
                    setPageState(message.on ? { kind: 'empty', error: message.error } : null);
                    break;
                case 'yak.preview.unreachable':
                    readyRef.current = false;
                    setIsReady(false);
                    setPageState(message.on ? { kind: 'unreachable' } : null);
                    break;
                case 'yak.notes.turn':
                    turnKeyHandlers.current.forEach((handler) => handler(message.key));
                    break;
                case 'yak.notes.key':
                    keyHandlers.current.forEach((handler) => handler(message.key));
                    break;
            }
        };

        window.addEventListener('message', receive);

        return () => window.removeEventListener('message', receive);
    }, [frame, origin, post]);

    const setMode = useCallback(
        (on: boolean): void => {
            modeRef.current = on;
            if (readyRef.current) {
                post({ type: 'yak.notes.mode', on });
            }
            if (!on) {
                setHover(null);
            }
        },
        [post],
    );

    const track = useCallback(
        (anchors: TrackedAnchor[]): void => {
            anchorsRef.current = anchors;
            if (readyRef.current) {
                post({ type: 'yak.notes.track', anchors });
            }
        },
        [post],
    );

    const scrollTo = useCallback(
        (x: number, y: number): void => {
            if (readyRef.current) {
                post({ type: 'yak.notes.scrollTo', x, y });
            } else {
                scrollToRef.current = { x, y };
            }
        },
        [post],
    );

    const setPointerReports = useCallback(
        (on: boolean): void => {
            pointerReportsRef.current = on;
            if (readyRef.current) {
                post({ type: 'yak.notes.share', pointer: on });
            }
        },
        [post],
    );

    const onPointer = useCallback((handler: (pointer: PointerReport) => void) => {
        pointerHandlers.current.add(handler);

        return () => void pointerHandlers.current.delete(handler);
    }, []);

    const askCase = useCallback((ask: CaseAsk): void => post({ type: 'yak.notes.case', ...ask }), [post]);

    const onCase = useCallback((handler: (answer: { id: number; error: string | null }) => void) => {
        caseHandlers.current.add(handler);

        return () => void caseHandlers.current.delete(handler);
    }, []);

    const onPick = useCallback((handler: (pick: Pick) => void) => {
        pickHandlers.current.add(handler);

        return () => void pickHandlers.current.delete(handler);
    }, []);

    const onKey = useCallback((handler: (key: 'n' | 'Escape') => void) => {
        keyHandlers.current.add(handler);

        return () => void keyHandlers.current.delete(handler);
    }, []);

    const onTurnKey = useCallback((handler: (key: TurnKey) => void) => {
        turnKeyHandlers.current.add(handler);

        return () => void turnKeyHandlers.current.delete(handler);
    }, []);

    return { isReady, startCount, isTyping, location, pageState, scroll, rects, hover, setMode, track, scrollTo, setPointerReports, askCase, onCase, onPick, onKey, onTurnKey, onPointer };
}
