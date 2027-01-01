import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { isTypingTarget, modifierShortcut } from '@/commandPalette/shortcuts';
import type { SharedProps } from '@/types/shared';
import { isPanelFrameUrl, leavePage, type FrameMessage } from './panelFrame';

/** Tells the page that holds the frame something; same origin only. */
export function tellPanelHost(message: FrameMessage): void {
    if (window.parent !== window) {
        window.parent.postMessage(message, window.location.origin);
    }
}

const OPEN_SURFACES = '[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]';

/**
 * Runs inside the frame of the side panel. Links that leave the thread open in the top window, Escape goes back from an
 * open output and then closes the panel when nothing inside the frame used it, and the page's own keys work while the
 * focus is in the frame.
 */
export function PanelFrameBridge({ threadId, onBack }: { threadId: string; /** Goes back to the conversation; null while it shows. */ onBack: (() => void) | null }) {
    const hasAsk = usePage<SharedProps>().props.hasAsk === true;
    const goBack = useRef(onBack);
    goBack.current = onBack;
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
            // A link to a place on this page stays in the frame.
            if (anchor.target === '_blank' || (url.hash !== '' && url.pathname + url.search === window.location.pathname + window.location.search)) {
                return;
            }
            event.preventDefault();
            event.stopPropagation();
            leavePage(url.href);
        };
        const onKeyDown = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                if (!event.defaultPrevented && document.querySelector(OPEN_SURFACES) === null && !isTypingTarget(event.target as HTMLElement | null)) {
                    if (goBack.current !== null) {
                        goBack.current();
                    } else {
                        tellPanelHost({ source: 'yak-panel-frame', type: 'close' });
                    }
                }

                return;
            }
            const shortcut = modifierShortcut(event);
            // On a page without Ask Yak its key stays with the browser, as on the page around the frame.
            const isModifierShortcut = shortcut !== null && (shortcut !== 'askYak' || hasAsk);
            const isPlainKey = !event.metaKey && !event.ctrlKey && !event.altKey && event.key.length === 1 && !isTypingTarget(event.target as HTMLElement | null);
            if (window.parent === window || (!isModifierShortcut && !isPlainKey)) {
                return;
            }
            if (isModifierShortcut) {
                event.preventDefault();
            }
            if (event.repeat) {
                return;
            }
            window.parent.dispatchEvent(new KeyboardEvent('keydown', { key: event.key, code: event.code, metaKey: event.metaKey, ctrlKey: event.ctrlKey, shiftKey: event.shiftKey, bubbles: true, cancelable: true }));
        };
        // Capture, so a link handled by a component further down still opens in the top window.
        document.addEventListener('click', onClick, true);
        document.addEventListener('keydown', onKeyDown);
        // A visit to another page, such as the new thread form, needs the full window. Reloads and sibling tabs stay.
        const stopVisits = router.on('before', ({ detail: { visit } }) => {
            if (visit.method !== 'get' || visit.prefetch || visit.url.pathname === window.location.pathname || isPanelFrameUrl(visit.url.href, '')) {
                return;
            }
            leavePage(visit.url.href);

            return false;
        });

        return () => {
            stopVisits();
            document.removeEventListener('click', onClick, true);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [hasAsk]);

    return null;
}
