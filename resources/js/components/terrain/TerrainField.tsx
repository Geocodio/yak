import { createContext, useContext, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Land } from '@/land/Land';
import { waitPlace, type Raise } from '@/land/landShape';

/**
 * The layer a waiting band may spread its terrain over: a box behind the content that covers the whole pane, as the
 * conversation and the terminal give one. Without it a band has only its words.
 */
const TerrainFieldHostContext = createContext<HTMLElement | null>(null);

export const TerrainFieldHost = TerrainFieldHostContext.Provider;

export function useTerrainFieldHost(): HTMLElement | null {
    return useContext(TerrainFieldHostContext);
}

type PaneBox = { top: number; left: number; width: number; height: number };

/**
 * The host layer of a scrolling pane, placed as the pane's first child: it stays pinned over the visible part of the
 * pane as the reader scrolls, covers it edge to edge across the pane's padding, and sits behind the content.
 */
export function TerrainFieldLayer({ onHost }: { onHost: (element: HTMLDivElement | null) => void }) {
    const pinRef = useRef<HTMLDivElement>(null);
    const [box, setBox] = useState<PaneBox | null>(null);

    useLayoutEffect(() => {
        const pane = pinRef.current?.parentElement;
        if (!pane) {
            return;
        }

        const measure = () => {
            const style = getComputedStyle(pane);
            const next = { top: parseFloat(style.paddingTop) || 0, left: parseFloat(style.paddingLeft) || 0, width: pane.clientWidth, height: pane.clientHeight };

            setBox((current) => (current && current.top === next.top && current.left === next.left && current.width === next.width && current.height === next.height ? current : next));
        };

        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(pane);

        return () => observer.disconnect();
    }, []);

    return (
        <div ref={pinRef} className="pointer-events-none sticky top-0 z-0 h-0" aria-hidden="true">
            {box !== null && <div ref={onHost} className="absolute overflow-hidden" style={{ top: -box.top, left: -box.left, width: box.width, height: box.height }} data-testid="terrain-field-host" />}
        </div>
    );
}

/** The mountains of a wait, over the whole `host`. `onGone` follows once they have faded. */
export function TerrainField({ host, raise, isLeaving, onGone }: { host: HTMLElement; raise: Raise; isLeaving: boolean; onGone: () => void }) {
    return createPortal(<Land place={waitPlace} raise={raise} isLeaving={isLeaving} onGone={onGone} className="[mask-image:linear-gradient(to_top,transparent,#000_72px)]" testId="terrain-field" />, host);
}
