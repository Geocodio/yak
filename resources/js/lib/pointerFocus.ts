/** The keys that take a person through the page. Any other key leaves the focus where the click put it. */
const MOVING_KEYS = ['Tab', 'ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Home', 'End'];

/**
 * Marks the page while a click put the focus where it is. A browser draws the focus outline as soon as any key goes
 * down, such as the Shift of a shortcut, so a clicked row would get one out of nowhere; app.css holds it back while the
 * mark is set.
 */
export function installPointerFocus(): void {
    const page = document.documentElement;

    document.addEventListener('pointerdown', () => { page.dataset.pointerFocus = ''; }, true);
    document.addEventListener('keydown', ({ key }) => {
        if (MOVING_KEYS.includes(key)) {
            delete page.dataset.pointerFocus;
        }
    }, true);
}
