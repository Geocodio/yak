import { useEffect } from 'react';
import { sendToApp } from '@/embed/bridge';
import { decodeFragment, openingFragment } from '@/lib/initialFragment';
import { QUESTIONS_ID } from './cards/questionPin';
import { resolveFragment } from './resolveFragment';

/** How long the target keeps its mark. */
const HIGHLIGHT_MS = 1600;

/** Marks the element the fragment points at and moves the screen reader to it, without scrolling again. */
function markTarget(element: HTMLElement): void {
    element.setAttribute('data-fragment-target', '');
    window.setTimeout(() => element.removeAttribute('data-fragment-target'), HIGHLIGHT_MS);

    if (!element.hasAttribute('tabindex') && element.matches('div, section, article, li')) {
        element.setAttribute('tabindex', '-1');
    }

    if (!isTyping(document.activeElement)) {
        element.focus({ preventScroll: true });
    }
}

/** Whether a person is typing in the element, so the target must not take the cursor from it. */
function isTyping(active: Element | null): boolean {
    return active instanceof HTMLElement && (active.matches('input, textarea, select') || active.isContentEditable);
}

/** Whether the conversation still loads its history, which can take any time and can bring the target with it. */
function isHistoryLoading(): boolean {
    return document.querySelector('[data-testid="thread-conversation-scroller"][aria-busy="true"]') !== null;
}

/** Scrolls to the element once it renders, repeating briefly because the conversation pins itself to the newest entry while it settles, and marks it once. Calls `onMiss` when it does not render within 3 seconds, not counting the time the history loads. Returns the stop function. */
function scrollToElement(id: string, onMiss: () => void): () => void {
    let attempts = 0;
    let foundAt: number | null = null;
    const timer = window.setInterval(() => {
        const element = document.getElementById(id);
        // The conversation is in the page but hidden while its history loads, and a hidden element takes no focus.
        const isShown = element !== null && element.getClientRects().length > 0;

        if (!isShown && isHistoryLoading()) {
            return;
        }

        attempts += 1;

        if (isShown) {
            if (foundAt === null) {
                foundAt = attempts;
                markTarget(element);
            }
            // A question can be taller than the view: it opens at its first line.
            const questions = element.closest(`#${QUESTIONS_ID}`);
            (questions ?? element).scrollIntoView({ block: questions === null ? 'center' : 'start' });
        }

        if (attempts >= 30 || (foundAt !== null && attempts >= foundAt + 10)) {
            window.clearInterval(timer);

            if (foundAt === null) {
                onMiss();
            }
        }
    }, 100);

    return () => window.clearInterval(timer);
}

/** Scrolls to the element the address fragment names, on load and when the fragment changes; the page is built after load, so the browser cannot. */
export function useFragmentScroll(threadId: string, turnAnchors: Record<string, string>) {
    useEffect(() => {
        let stop = () => {};
        const follow = (fragment: string) => {
            stop();

            if (fragment !== '') {
                stop = scrollToElement(resolveFragment(decodeFragment(fragment), turnAnchors), () => sendToApp({ type: 'focusMissed', fragment }));
            }
        };
        const onHashChange = () => follow(window.location.hash.slice(1));

        follow(window.location.hash.slice(1) || openingFragment(threadId));
        window.addEventListener('hashchange', onHashChange);

        return () => {
            stop();
            window.removeEventListener('hashchange', onHashChange);
        };
        // The fragment is read once per thread; later answers must not scroll the page again.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [threadId]);
}
