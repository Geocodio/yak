import { useEffect, useState } from 'react';

/** How far the on-screen keyboard covers the layout viewport, so a bar or sheet can ride above it. */
export function useKeyboardOffset(): number {
    const [offset, setOffset] = useState(0);
    useEffect(() => {
        const viewport = window.visualViewport;
        if (!viewport) {
            return;
        }
        const update = () => setOffset(Math.max(0, window.innerHeight - viewport.height - viewport.offsetTop));
        viewport.addEventListener('resize', update);
        viewport.addEventListener('scroll', update);
        update();

        return () => {
            viewport.removeEventListener('resize', update);
            viewport.removeEventListener('scroll', update);
        };
    }, []);

    return offset;
}
