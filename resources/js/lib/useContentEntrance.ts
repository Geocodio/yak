import { useRef } from 'react';

/** The class that fades in what takes the place of a skeleton. Undefined for content that was there from the start, which shows at once. */
export function useContentEntrance(isLoading: boolean): string | undefined {
    const hasLoaded = useRef(false);

    if (isLoading) {
        hasLoaded.current = true;
    }

    return hasLoaded.current && !isLoading ? 'content-enter' : undefined;
}
