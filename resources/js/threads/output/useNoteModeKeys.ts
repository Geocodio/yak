import { useEffect } from 'react';

function isTypingTarget(target: EventTarget | null): boolean {
    return target instanceof HTMLElement && (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable);
}

/** Calls `onKey` for N and Escape pressed in the dashboard, unless a person is typing; the frame reports its own keys itself. */
export function useNoteModeKeys(onKey: (key: 'n' | 'Escape') => void): void {
    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.metaKey || event.ctrlKey || event.altKey || isTypingTarget(event.target)) {
                return;
            }
            if (event.key === 'n' || event.key === 'N') {
                onKey('n');
            } else if (event.key === 'Escape') {
                onKey('Escape');
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [onKey]);
}
