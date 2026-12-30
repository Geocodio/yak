import { useEffect, useRef, type ReactNode } from 'react';
import { isCalm } from '@/ask/motion';

/** Eases to its new height when what it holds changes size, such as a popover whose details arrive. */
export function SmoothHeight({ children }: { children: ReactNode }) {
    const box = useRef<HTMLDivElement>(null);
    const content = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const [outer, inner] = [box.current, content.current];

        if (outer === null || inner === null) {
            return undefined;
        }

        let height = inner.offsetHeight;
        let motion: Animation | null = null;
        // It runs before the paint, so the new height never shows for a frame.
        const observer = new ResizeObserver(() => {
            const next = inner.offsetHeight;

            if (next === height) {
                return;
            }

            const from = motion?.playState === 'running' ? outer.offsetHeight : height;
            height = next;
            motion?.cancel();

            if (from > 0 && !isCalm()) {
                motion = outer.animate([{ height: `${from}px`, overflow: 'clip' }, { height: `${next}px`, overflow: 'clip' }], { duration: 220, easing: 'cubic-bezier(0.25, 0.6, 0.3, 1)' });
            }
        });
        observer.observe(inner);

        return () => observer.disconnect();
    }, []);

    return (
        <div ref={box}>
            <div ref={content} className="flow-root">{children}</div>
        </div>
    );
}
