import { useEffect, useSyncExternalStore } from 'react';

/** The place key (see `notePlaces`) of what the open view shows, so the notes tray can say "this page". */
let hereKey: string | null = null;
const listeners = new Set<() => void>();

const subscribe = (listener: () => void): (() => void) => {
    listeners.add(listener);

    return () => listeners.delete(listener);
};

const setHere = (key: string | null): void => {
    if (key !== hereKey) {
        hereKey = key;
        listeners.forEach((listener) => listener());
    }
};

/**
 * Says which place the view shows while it is mounted. Null reports nothing, and a view clears only its own place, so a
 * hidden view that runs after the shown one cannot wipe what the shown one said.
 */
export function useReportNotesHere(key: string | null): void {
    useEffect(() => {
        if (key === null) {
            return;
        }

        setHere(key);

        return () => {
            if (hereKey === key) {
                setHere(null);
            }
        };
    }, [key]);
}

export function useNotesHere(): string | null {
    return useSyncExternalStore(subscribe, () => hereKey, () => hereKey);
}
