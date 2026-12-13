import { useCallback, useState } from 'react';

/** The width of an element in pixels, kept current while it resizes; null until it is on the page. */
export function useElementWidth<T extends HTMLElement>(): [(element: T | null) => (() => void) | undefined, number | null] {
    const [width, setWidth] = useState<number | null>(null);
    const ref = useCallback((element: T | null) => {
        if (element === null) {
            return undefined;
        }

        // A hidden panel has no width; it keeps the last one, so nothing folds behind the person's back.
        const measure = () => element.clientWidth > 0 && setWidth(element.clientWidth);
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        measure();

        return () => observer.disconnect();
    }, []);

    return [ref, width];
}
