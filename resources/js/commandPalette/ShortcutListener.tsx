import { useEffect } from 'react';
import { openNewThread } from '@/components/Sidebar';
import { createSequenceMatcher, isTypingTarget, modifierShortcut, reviewModifierShortcut } from './shortcuts';
import { findActionByShortcut } from './store';

const SEQUENCE_TIMEOUT_MILLISECONDS = 1000;

/** The palette marks its own popup with this attribute. While it is open it blocks every hotkey except the toggle. */
export const PALETTE_ATTRIBUTE = 'data-command-palette';

const BLOCKING_SURFACES = '[role="dialog"], [role="alertdialog"], [role="menu"], [role="listbox"]';

/**
 * True while the palette, a dialog or a menu is open. Toasts also use `role="dialog"` and sit in a live region, so
 * they are skipped.
 */
export function isPageBlocked(): boolean {
    return document.querySelector(`[${PALETTE_ATTRIBUTE}]`) !== null || [...document.querySelectorAll(BLOCKING_SURFACES)].some((surface) => surface.closest('[aria-live]') === null);
}

/** True while the conversation with Yak covers the page. Keys of the page then do nothing, because the person cannot see what they change. */
export const isConversationOpen = (): boolean => document.querySelector('[data-ask="open"]') !== null;

/** The one global keydown listener for app shortcuts. Mounted once, by `AppCommandPalette`. */
export function ShortcutListener({ hasAsk }: { hasAsk: boolean }) {
    useEffect(() => {
        const match = createSequenceMatcher(SEQUENCE_TIMEOUT_MILLISECONDS, (id) => findActionByShortcut(id) !== null);

        const onKeyDown = (event: KeyboardEvent) => {
            // A shell uses Ctrl+K, Ctrl+P and most other keys itself.
            if ((event.target as HTMLElement | null)?.closest?.('[data-keeps-keys]') != null) {
                return;
            }
            const modified = modifierShortcut(event);
            // On a page without Ask Yak the key stays with the browser.
            if (modified !== null && (modified !== 'askYak' || hasAsk)) {
                event.preventDefault();
                if (event.repeat) {
                    return;
                }
                if (modified === 'openPalette') {
                    window.dispatchEvent(new CustomEvent('yak:toggle-palette'));
                } else if (modified === 'askYak') {
                    if (document.querySelector(`[${PALETTE_ATTRIBUTE}]`) !== null) {
                        // The palette would lie over the conversation, so it goes first.
                        window.dispatchEvent(new CustomEvent('yak:toggle-palette'));
                        window.dispatchEvent(new CustomEvent('yak:open-conversation'));
                    } else if (!isPageBlocked()) {
                        window.dispatchEvent(new CustomEvent('yak:toggle-conversation'));
                    }
                } else if (!isPageBlocked()) {
                    openNewThread();
                }

                return;
            }
            const ofReview = reviewModifierShortcut(event);
            const reviewAction = ofReview === null ? null : findActionByShortcut(ofReview);
            if (reviewAction !== null) {
                const isTyping = isTypingTarget(event.target as HTMLElement | null);
                // Mod+B is bold in a text field, and Alt+E can write a letter. Sending works from the open panel too.
                const isQuiet = ofReview === 'sendReview' ? document.querySelector(`[${PALETTE_ATTRIBUTE}]`) !== null : isPageBlocked() || (isTyping && ofReview !== 'findChangedFile');
                if (!isQuiet && !isConversationOpen()) {
                    event.preventDefault();
                    if (!event.repeat && reviewAction.unavailable === undefined) {
                        window.dispatchEvent(new CustomEvent('yak:run-palette-action', { detail: reviewAction }));
                    }

                    return;
                }
            }
            if (event.metaKey || event.ctrlKey || event.altKey || event.repeat || event.key.length !== 1 || isTypingTarget(event.target as HTMLElement | null) || isPageBlocked() || isConversationOpen()) {
                return;
            }

            const id = match(event.key, event.timeStamp);
            const action = id === null ? null : findActionByShortcut(id);
            if (action === null || action.unavailable !== undefined) {
                return;
            }
            event.preventDefault();
            window.dispatchEvent(new CustomEvent('yak:run-palette-action', { detail: action }));
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [hasAsk]);

    return null;
}
