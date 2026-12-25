import { useEffect, useLayoutEffect, useSyncExternalStore, type RefObject } from 'react';

const inView = new Set<string>();
const listeners = new Set<() => void>();

function put(url: string, isInView: boolean): void {
    if (inView.has(url) !== isInView) {
        inView[isInView ? 'add' : 'delete'](url);
        listeners.forEach((listener) => listener());
    }
}

function subscribe(listener: () => void): () => void {
    listeners.add(listener);

    return () => listeners.delete(listener);
}

/** Tells the review bar whether the card of a pull request is on the screen. */
export function useTellInView(card: RefObject<HTMLElement | null>, url: string): void {
    // Before the first paint, so the bar does not flash its own Merge.
    useLayoutEffect(() => {
        put(url, true);

        return () => put(url, false);
    }, [url]);

    useEffect(() => {
        if (card.current === null) {
            return;
        }

        const element = card.current;
        const scroller = element.closest('.thread-scroller');
        const footer = scroller?.querySelector('[data-thread-footer]') ?? null;
        let observer: IntersectionObserver | undefined;
        // A pinned question lies over the end of the view, so the card behind it is not on the screen.
        const observe = () => {
            const covered = footer?.classList.contains('thread-footer-pinned') ? footer.getBoundingClientRect().height : 0;
            observer?.disconnect();
            observer = new IntersectionObserver((entries) => put(url, (entries.at(-1)?.intersectionRatio ?? 0) >= 0.5), { root: scroller, rootMargin: `0px 0px -${covered}px 0px`, threshold: 0.5 });
            observer.observe(element);
        };
        observe();
        // A pin or an unpin changes the padding of the footer too, so it always changes this box.
        const resizes = new ResizeObserver(observe);

        if (footer !== null) {
            resizes.observe(footer, { box: 'border-box' });
        }

        return () => {
            resizes.disconnect();
            observer?.disconnect();
        };
    }, [card, url]);
}

export function useIsCardInView(url: string | null): boolean {
    return useSyncExternalStore(subscribe, () => url !== null && inView.has(url), () => false);
}
