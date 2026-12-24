import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { dockHashFor, parseDockHash } from './dockState';

/** The active dock panel id, kept in the URL hash so a reload or a shared link keeps the panel open. `openingId` is the panel to start with when the address names none. */
export function useDockState(openingId: string | null = null): { activeId: string | null; setActiveId: (id: string | null) => void } {
    const [activeId, setActiveIdState] = useState<string | null>(() => (typeof window === 'undefined' ? null : parseDockHash(window.location.hash) ?? openingId));

    const path = useRef(typeof window === 'undefined' ? '' : window.location.pathname);
    // The panel shown, for the handlers below; every change of it goes through a hash change or `setActiveId`.
    const active = useRef(activeId);

    useEffect(() => {
        const onHashChange = () => {
            active.current = parseDockHash(window.location.hash);
            setActiveIdState(active.current);
        };
        window.addEventListener('hashchange', onHashChange);

        return () => window.removeEventListener('hashchange', onHashChange);
    }, []);

    // A refresh ends with the address it started with: Inertia puts back the hash of that address. One that started
    // before the panel opened has no panel in it, and one that started before the panel closed still has it, so the
    // address no longer says what shows and a link to that panel would not change it. The panel shown wins.
    useEffect(
        () =>
            router.on('success', () => {
                if (window.location.pathname === path.current && parseDockHash(window.location.hash) !== active.current) {
                    writeDockHash(active.current);
                }
            }),
        [],
    );

    const setActiveId = useCallback((id: string | null) => {
        active.current = id;
        setActiveIdState(id);
        path.current = window.location.pathname;
        writeDockHash(id);
    }, []);

    return { activeId, setActiveId };
}

function writeDockHash(id: string | null): void {
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}${dockHashFor(id)}`);
}
