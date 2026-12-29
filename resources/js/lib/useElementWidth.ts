import { useCallback, useState } from 'react';

const isSliding = (dock: Element | null) => dock?.getAnimations().some((animation) => animation instanceof CSSTransition && animation.transitionProperty.startsWith('flex')) ?? false;

/** The width of an element in pixels, kept current while it resizes; null until it is on the page. */
export function useElementWidth<T extends HTMLElement>(): [(element: T | null) => (() => void) | undefined, number | null] {
    const [width, setWidth] = useState<number | null>(null);
    const ref = useCallback((element: T | null) => {
        if (element === null) {
            return undefined;
        }

        // A hidden panel has no width; it keeps the last one, so nothing folds behind the person's back.
        // While the thread dock slides, its width passes through sizes it does not keep, and a layout picked for one of them drops what the person types in.
        const dock = element.closest('section[data-open]');
        const measure = () => element.clientWidth > 0 && !isSliding(dock) && setWidth(element.clientWidth);
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        dock?.addEventListener('transitionend', measure);
        measure();

        return () => {
            observer.disconnect();
            dock?.removeEventListener('transitionend', measure);
        };
    }, []);

    return [ref, width];
}
