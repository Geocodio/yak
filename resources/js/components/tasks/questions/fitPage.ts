/** The width a page is laid out at when its box is narrower, so a page made for a desktop keeps its layout. */
const PAGE_WIDTH = 800;

/**
 * How a framed page is drawn so that all of it fits in a box: the size it is laid out at, and the scale it is drawn at.
 * `contentHeight` is the height of the page's content at that width, or null while it is unknown or already fits. A page
 * more than twice as tall as the box is cut off at half scale: smaller than that nobody can read it.
 */
export function fitPage(box: { width: number; height: number }, contentHeight: number | null): { width: number; height: number; scale: number } {
    const width = Math.max(PAGE_WIDTH, box.width);
    const widthScale = box.width / width;
    const scale = contentHeight === null ? widthScale : Math.max(widthScale / 2, Math.min(widthScale, box.height / contentHeight));

    return { width, height: Math.ceil(box.height / scale), scale };
}
