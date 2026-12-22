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

/**
 * What the reports of a framed page say about its height. `cutOff` and `frame` belong to the last height that was taken
 * over; `rest` is the part that a taller frame does not show either. `fallback` is the height to go back to while a
 * taller frame is tried for a page that may follow its window.
 */
export type PageMeasure = { height: number | null; cutOff: number; frame: number; rest: number; fallback: number | null };

export const UNMEASURED: PageMeasure = { height: null, cutOff: 0, frame: 0, rest: 0, fallback: null };

/**
 * The next measure after a report of `pageHeight`, of which `cutOff` does not fit the frame. A page as tall as its window
 * (`min-height: 100vh` plus a margin) grows along with the frame, and would shrink further with every report. A taller
 * frame that cuts off as much as before can also mean that content arrived meanwhile, so the frame grows once more; when
 * that does not help either, the page follows its window and that part is left alone.
 */
export function measurePage(measure: PageMeasure, { pageHeight, cutOff }: { pageHeight: number; cutOff: number }): PageMeasure {
    const frame = pageHeight - cutOff;

    if (cutOff <= measure.rest) {
        return measure.cutOff === 0 ? measure : { ...measure, cutOff: 0, fallback: null };
    }

    const isNoBetter = measure.cutOff > 0 && frame > measure.frame && cutOff >= measure.cutOff;

    if (isNoBetter && measure.fallback !== null) {
        return { ...measure, height: measure.fallback, cutOff: 0, rest: cutOff, fallback: null };
    }

    // Another report about the same frame says nothing about whether a taller one helps.
    const fallback = frame === measure.frame ? measure.fallback : isNoBetter ? measure.height : null;

    // The page outgrew what was left alone, so that part is judged again.
    return { height: pageHeight, cutOff, frame, rest: 0, fallback };
}

/** What still holds once the box has another size: the height of a page that fitted. One that follows its window, or is not settled yet, is measured again. */
export function measureInNewBox(measure: PageMeasure): PageMeasure {
    return measure.cutOff === 0 && measure.rest === 0 ? measure : UNMEASURED;
}
