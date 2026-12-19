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

        const observer = new IntersectionObserver((entries) => put(url, (entries.at(-1)?.intersectionRatio ?? 0) >= 0.5), { threshold: 0.5 });
        observer.observe(card.current);

        return () => observer.disconnect();
    }, [card, url]);
}

export function useIsCardInView(url: string | null): boolean {
    return useSyncExternalStore(subscribe, () => url !== null && inView.has(url), () => false);
}
