import { useEffect } from 'react';
import { isTypingTarget } from '@/commandPalette/shortcuts';
import type { FrameMessage } from './panelFrame';

/** Tells the page that holds the frame something; same origin only. */
export function tellPanelHost(message: FrameMessage): void {
    if (window.parent !== window) {
        window.parent.postMessage(message, window.location.origin);
    }
}

const OPEN_SURFACES = '[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]';

/**
 * Runs inside the frame of the side panel. Links that leave the thread open in the top window, Escape closes the panel
 * when nothing inside the frame used it, and the page's own keys work while the focus is in the frame.
 */
export function PanelFrameBridge({ threadId }: { threadId: string }) {
    useEffect(() => {
        tellPanelHost({ source: 'yak-panel-frame', type: 'thread', threadId });
    }, [threadId]);

    useEffect(() => {
        const onClick = (event: MouseEvent) => {
            const anchor = (event.target as HTMLElement | null)?.closest('a[href]');
            if (!(anchor instanceof HTMLAnchorElement) || anchor.hasAttribute('data-stays-in-frame') || event.defaultPrevented || event.button !== 0) {
                return;
            }
            const url = new URL(anchor.href, window.location.href);
            if (url.origin !== window.location.origin || (url.protocol !== 'http:' && url.protocol !== 'https:')) {
                return;
            }
            if (anchor.target === '_blank') {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            window.top?.location.assign(url.href);
        };
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                if (!event.defaultPrevented && document.querySelector(OPEN_SURFACES) === null && !isTypingTarget(event.target as HTMLElement | null)) {
                    tellPanelHost({ source: 'yak-panel-frame', type: 'close' });
                }

                return;
            }
            const isPaletteKey = (event.metaKey || event.ctrlKey) && !event.altKey && event.key.toLowerCase() === 'k';
            const isPlainKey = !event.metaKey && !event.ctrlKey && !event.altKey && event.key.length === 1 && !isTypingTarget(event.target as HTMLElement | null);
            if (window.parent === window || event.repeat || (!isPaletteKey && !isPlainKey)) {
                return;
            }
            if (isPaletteKey) {
                event.preventDefault();
            }
            window.parent.dispatchEvent(new KeyboardEvent('keydown', { key: event.key, code: event.code, metaKey: event.metaKey, ctrlKey: event.ctrlKey, bubbles: true, cancelable: true }));
        };
        // Capture, so a link handled by a component further down still opens in the top window.
        document.addEventListener('click', onClick, true);
        document.addEventListener('keydown', onKeyDown);

        return () => {
            document.removeEventListener('click', onClick, true);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, []);

    return null;
}
