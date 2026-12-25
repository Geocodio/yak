import { useEffect, useSyncExternalStore } from 'react';

let writers = 0;
const listeners = new Set<() => void>();

const add = (count: number): void => {
    writers += count;
    listeners.forEach((listener) => listener());
};

/** Says that the person writes a note, or types in the framed page, while `isWriting` is true and the caller is mounted. */
export function useReportWriting(isWriting: boolean): void {
    useEffect(() => {
        if (!isWriting) {
            return;
        }
        add(1);

        return () => add(-1);
    }, [isWriting]);
}

/** Whether the person writes on an output now, so that nothing may replace it. */
export function useIsWriting(): boolean {
    return useSyncExternalStore(
        (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },
        () => writers > 0,
    );
}
