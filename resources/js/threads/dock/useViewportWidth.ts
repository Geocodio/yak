import { useEffect, useState } from 'react';

/** The window width in pixels, kept current while the window resizes. */
export function useViewportWidth(): number {
    const [width, setWidth] = useState(() => (typeof window === 'undefined' ? 1440 : window.innerWidth));

    useEffect(() => {
        const update = () => setWidth(window.innerWidth);
        window.addEventListener('resize', update);
        update();

        return () => window.removeEventListener('resize', update);
    }, []);

    return width;
}
