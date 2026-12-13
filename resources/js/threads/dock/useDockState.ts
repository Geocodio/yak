import { router } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { dockHashFor, parseDockHash } from './dockState';

/** The active dock panel id, kept in the URL hash so a reload or a shared link keeps the panel open. */
export function useDockState(): { activeId: string | null; setActiveId: (id: string | null) => void } {
    const [activeId, setActiveIdState] = useState<string | null>(() => (typeof window === 'undefined' ? null : parseDockHash(window.location.hash)));

    const path = useRef(typeof window === 'undefined' ? '' : window.location.pathname);

    useEffect(() => {
        const onHashChange = () => setActiveIdState(parseDockHash(window.location.hash));
        window.addEventListener('hashchange', onHashChange);

        return () => window.removeEventListener('hashchange', onHashChange);
    }, []);

    // A refresh that started before the panel opened ends with the address it started with, which has no panel in it.
    useEffect(
        () =>
            router.on('success', () => {
                if (activeId !== null && window.location.hash === '' && window.location.pathname === path.current) {
                    writeDockHash(activeId);
                }
            }),
        [activeId],
    );

    const setActiveId = useCallback((id: string | null) => {
        setActiveIdState(id);
        path.current = window.location.pathname;
        writeDockHash(id);
    }, []);

    return { activeId, setActiveId };
}

function writeDockHash(id: string | null): void {
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}${dockHashFor(id)}`);
}
