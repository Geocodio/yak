import { useEffect, useState } from 'react';

function watchViewport(onChange: (viewport: VisualViewport) => void): () => void {
    const viewport = window.visualViewport;
    if (!viewport) {
        return () => {};
    }
    const update = () => onChange(viewport);
    viewport.addEventListener('resize', update);
    viewport.addEventListener('scroll', update);
    update();

    return () => {
        viewport.removeEventListener('resize', update);
        viewport.removeEventListener('scroll', update);
    };
}

/** What the keyboard takes of the page's height. The scale undoes a pinch zoom, which also makes the visible part smaller. */
function coveredHeight(viewport: VisualViewport): number {
    return window.innerHeight - viewport.height * viewport.scale;
}

/** How far the on-screen keyboard covers the layout viewport, so a bar or sheet can ride above it. */
export function useKeyboardOffset(): number {
    const [offset, setOffset] = useState(0);
    useEffect(() => watchViewport((viewport) => setOffset(Math.max(0, coveredHeight(viewport) - viewport.offsetTop))), []);

    return offset;
}

/** Tells the stylesheet which part of the page shows above the keyboard, also after iOS moved the page to a focused field, so every dialog sits in the middle of it. */
export function installKeyboardOffset(): void {
    const root = document.documentElement;
    watchViewport((viewport) => {
        // A fraction of a pixel is rounding, not a keyboard.
        root.toggleAttribute('data-keyboard-up', coveredHeight(viewport) > 1);
        root.style.setProperty('--visible-top', `${viewport.offsetTop}px`);
        root.style.setProperty('--visible-bottom', `${viewport.offsetTop + viewport.height}px`);
    });
}
