type TransitionDocument = {
    visibilityState: DocumentVisibilityState;
    startViewTransition?: (update: () => void) => { ready: Promise<unknown>; finished: Promise<unknown> };
};

/**
 * Draws `update` inside a view transition when the page can show one, else at once. A hidden tab gets no
 * transition: the browser would skip it and reject its promises with an `InvalidStateError`. A tab hidden while
 * the transition runs skips it the same way, so those rejections are caught; the update still lands.
 */
export function drawWithTransition(doc: TransitionDocument, prefersReducedMotion: boolean, update: () => void): void {
    if (typeof doc.startViewTransition !== 'function' || prefersReducedMotion || doc.visibilityState !== 'visible') {
        update();

        return;
    }

    const transition = doc.startViewTransition(update);
    transition.ready.catch(() => {});
    transition.finished.catch(() => {});
}
