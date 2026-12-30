import { useRef } from 'react';

/** Longer than the fade takes (`--motion-in`). */
const ENTRANCE_MS = 1000;

/**
 * The class that fades in what takes the place of a skeleton. Undefined for content that was there from the start, which
 * shows at once, and once the fade is over, so a part that mounts again later, such as a filtered list, does not fade again.
 */
export function useContentEntrance(isLoading: boolean): string | undefined {
    const hasLoaded = useRef(false);
    const enteredAt = useRef<number | null>(null);

    if (isLoading) {
        hasLoaded.current = true;
        enteredAt.current = null;

        return undefined;
    }

    if (!hasLoaded.current) {
        return undefined;
    }

    enteredAt.current ??= Date.now();

    return Date.now() - enteredAt.current < ENTRANCE_MS ? 'content-enter' : undefined;
}
