const TIMING: KeyframeAnimationOptions = { duration: 280, easing: 'cubic-bezier(0.165, 0.84, 0.44, 1)' };

/** Where the question cards were before a pin or an unpin, and whether the reader was at the end of the thread. */
export type QuestionsPlace = { top: number; isAtEnd: boolean };

export function placeOfQuestions(cards: HTMLElement): QuestionsPlace {
    const scroller = cards.parentElement?.parentElement;

    return { top: cards.getBoundingClientRect().top, isAtEnd: scroller != null && scroller.scrollHeight - scroller.scrollTop - scroller.clientHeight < 80 };
}

/** Moves the question cards from where they were to where they are now, before the next paint. Returns the stop function. */
export function moveQuestions(cards: HTMLElement, from: QuestionsPlace, isPinned: boolean): (() => void) | undefined {
    const footer = cards.parentElement;
    const scroller = footer?.parentElement;

    if (footer == null || scroller == null) {
        return undefined;
    }

    // A reader at the end stays with the question: at its first line when it is taller than the view, or else at the end.
    if (!isPinned && from.isAtEnd) {
        scroller.scrollTop = footer.offsetTop + cards.offsetTop;
    }

    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return undefined;
    }

    const view = scroller.getBoundingClientRect();
    const to = cards.getBoundingClientRect();

    if (isPinned) {
        // The bottom edge stays at the composer and only the top edge moves; a card that just peeked in slides up instead.
        const height = to.bottom - Math.max(from.top, view.top);
        const animation = cards.animate(
            height > to.height
                ? [{ height: `${height}px`, maxHeight: `${height}px` }, { height: `${to.height}px`, maxHeight: `${to.height}px` }]
                : [{ translate: `0 ${to.height - height}px` }, { translate: '0 0' }],
            TIMING,
        );

        return () => animation.cancel();
    }

    // The place in the thread can be far below the view: the card leaves at the bottom edge and does not race on.
    const start = from.top - to.top;
    const animation = cards.animate([{ translate: `0 ${start}px` }, { translate: `0 ${Math.min(0, view.bottom - to.top)}px` }], TIMING);

    // A card that starts below its place would make the thread longer for a moment.
    if (start > 0) {
        footer.style.overflow = 'clip';
        animation.onfinish = animation.oncancel = () => (footer.style.overflow = '');
    }

    return () => animation.cancel();
}
