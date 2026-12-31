import { useCallback, useEffect, useRef, useState } from 'react';

/** How long a loaded page may take to answer before Yak says that something is wrong with it. */
export const LOAD_DOUBT_MS = 2500;

export type PageLoad = {
    state: 'loading' | 'ready' | 'failed';
    /** Changes when the frame must load again. */
    loadCount: number;
    markReady: (isReady: boolean) => void;
    checkLoad: () => void;
    retry: () => void;
};

/** Whether a framed page arrived. The notes script of every page answers at once; a frame that loaded without it shows an error in place of the page. */
export function usePageLoad(): PageLoad {
    const [state, setState] = useState<PageLoad['state']>('loading');
    const [loadCount, setLoadCount] = useState(0);
    const isReadyRef = useRef(false);
    const timer = useRef(0);

    const markReady = useCallback((isReady: boolean): void => {
        isReadyRef.current = isReady;
        if (isReady) {
            window.clearTimeout(timer.current);
            setState('ready');
        }
    }, []);
    const checkLoad = useCallback((): void => {
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            if (!isReadyRef.current) {
                setState('failed');
            }
        }, LOAD_DOUBT_MS);
    }, []);
    const retry = useCallback((): void => {
        window.clearTimeout(timer.current);
        setState('loading');
        setLoadCount((count) => count + 1);
    }, []);
    useEffect(() => () => window.clearTimeout(timer.current), []);

    return { state, loadCount, markReady, checkLoad, retry };
}
