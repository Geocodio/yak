import { useEffect, useState } from 'react';

function watchKeyboardOffset(onChange: (offset: number) => void): () => void {
    const viewport = window.visualViewport;
    if (!viewport) {
        return () => {};
    }
    // The scale undoes a pinch zoom, which also makes the visible part smaller.
    const update = () => onChange(Math.max(0, window.innerHeight - viewport.height * viewport.scale - viewport.offsetTop));
    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    update();

    return () => {
        viewport.removeEventListener('resize', update);
        viewport.removeEventListener('scroll', update);
    };
}

/** How far the on-screen keyboard covers the layout viewport, so a bar or sheet can ride above it. */
export function useKeyboardOffset(): number {
    const [offset, setOffset] = useState(0);
    useEffect(() => watchKeyboardOffset(setOffset), []);

    return offset;
}

/** Gives the stylesheet the keyboard's height, so every dialog sits in the middle of what the keyboard leaves free. */
export function installKeyboardOffset(): void {
    const root = document.documentElement;
    watchKeyboardOffset((offset) => {
        root.toggleAttribute('data-keyboard-up', offset > 0);
        root.style.setProperty('--keyboard-offset', `${offset}px`);
    });
}
