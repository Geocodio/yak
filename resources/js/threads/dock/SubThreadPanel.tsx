import { Skeleton, cn } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { createContext, useContext, useEffect, useRef, useState } from 'react';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { shareLookWith } from '@/look/lookStore';
import { show } from '@/routes/threads';
import type { PanelProps } from '@/threads/panels';
import { isFrameMessage, panelFrameUrl, PANEL_FRAME_MIN_WIDTH, PANEL_FRAME_NAME, subThreadIdOfPanel } from './panelFrame';

type OpenSubThread = (threadId: string) => void;

/** Opens a sub-thread beside its parent; the default opens its page. */
export const OpenSubThreadContext = createContext<OpenSubThread>((threadId) => router.visit(show.url(threadId)));

/** What a row that names a sub-thread calls when it is clicked: beside the parent from 900 px, the full page below. */
export function useOpenSubThread(): OpenSubThread {
    return useContext(OpenSubThreadContext);
}

/** Whether a click keeps its plain meaning; a modified click opens the page in a new tab as a link does. */
export function isPlainClick(event: { button: number; metaKey: boolean; ctrlKey: boolean; shiftKey: boolean; altKey: boolean }): boolean {
    return event.button === 0 && !event.metaKey && !event.ctrlKey && !event.shiftKey && !event.altKey;
}

/** The click handler of a link to a sub-thread: a plain click opens it beside its parent, a modified click keeps the link's own meaning. */
export function useSubThreadLinkClick(threadId: string) {
    const openSubThread = useOpenSubThread();

    return (event: Parameters<typeof isPlainClick>[0] & { preventDefault: () => void }) => {
        if (isPlainClick(event)) {
            event.preventDefault();
            openSubThread(threadId);
        }
    };
}

export function canOpenBesideParent(): boolean {
    return window.innerWidth >= PANEL_FRAME_MIN_WIDTH;
}

/**
 * The dock panel `thread:<id>`: the sub-thread's own page in a frame of this origin. The frame follows the panel id, and
 * tells the panel when a sibling tab moved it, so the address in the bar stays true.
 */
export function SubThreadPanel({ activeDockId, onSelectView, onShowConversation }: PanelProps) {
    const threadId = subThreadIdOfPanel(activeDockId ?? null);
    const frame = useRef<HTMLIFrameElement>(null);
    const framed = useRef<string | null>(null);
    const [src, setSrc] = useState(() => (threadId === null ? null : panelFrameUrl(show.url(threadId))));
    const [isLoaded, setIsLoaded] = useState(false);

    useEffect(() => {
        if (threadId !== null && threadId !== framed.current) {
            framed.current = threadId;
            setIsLoaded(false);
            setSrc(panelFrameUrl(show.url(threadId)));
        }
    }, [threadId]);

    useEffect(() => {
        const onMessage = (event: MessageEvent) => {
            if (event.origin !== window.location.origin || event.source !== frame.current?.contentWindow || !isFrameMessage(event.data)) {
                return;
            }
            if (event.data.type === 'close') {
                onShowConversation?.();

                return;
            }
            // A sibling tab inside the frame: the panel follows without loading the page again.
            framed.current = event.data.threadId;
            onSelectView?.(`thread:${event.data.threadId}`);
        };
        window.addEventListener('message', onMessage);

        return () => window.removeEventListener('message', onMessage);
    }, [onSelectView, onShowConversation]);

    useEffect(() => shareLookWith(() => frame.current?.contentWindow), []);
    const entrance = useContentEntrance(!isLoaded);

    if (src === null) {
        return null;
    }

    return (
        <div className="relative flex min-h-0 flex-1 flex-col" data-testid="sub-thread-panel">
            {!isLoaded && (
                <div className="absolute inset-0 z-10 flex flex-col gap-3 bg-panel p-4" aria-hidden data-testid="sub-thread-panel-loading">
                    <Skeleton className="h-6 w-1/2" />
                    <Skeleton className="h-16 w-full" />
                    <Skeleton className="h-16 w-4/5" />
                </div>
            )}
            <iframe
                ref={frame}
                src={src}
                name={PANEL_FRAME_NAME}
                title="Sub-thread"
                className={cn('min-h-0 w-full flex-1 border-0 bg-app', entrance)}
                onLoad={() => {
                    setIsLoaded(true);
                    frame.current?.contentWindow?.focus();
                }}
                data-testid="sub-thread-frame"
            />
        </div>
    );
}
