import { useEffect, useMemo } from 'react';
import { THREAD_GROUP } from '@/commandPalette/threadPageActions';
import type { PaletteAction } from '@/commandPalette/types';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';

/**
 * Calls `onKey` for N and Escape pressed in the dashboard; the frame reports its own keys itself. N is the `addNote`
 * shortcut, so it stays quiet while a person types or a menu, dialog or the palette is open. Escape only ever turns
 * note mode off, so it is heard everywhere.
 */
export function useNoteModeKeys(onKey: (key: 'n' | 'Escape') => void): void {
    const actions = useMemo<PaletteAction[]>(() => [{ id: 'preview-add-note', label: 'Add note', keywords: ['note', 'pin', 'comment', 'preview'], shortcut: 'addNote', run: () => onKey('n') }], [onKey]);
    useCommandPaletteActions(THREAD_GROUP, actions);

    useEffect(() => {
        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Escape') {
                onKey('Escape');
            }
        };

        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [onKey]);
}
