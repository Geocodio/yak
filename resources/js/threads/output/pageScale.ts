/** The width a design is laid out at, as on a desktop screen, however little room it gets here. */
export const DESIGN_WIDTH = 1280;

/** Room beside and between two designs in the window that compares them. */
const COMPARE_GAPS = 36;

/** Two designs stand next to each other only when each gets at least half of its own width; smaller ones cannot be judged. */
export const SIDE_BY_SIDE_QUERY = `(min-width: ${DESIGN_WIDTH + COMPARE_GAPS}px)`;

/**
 * How a page of `pageWidth` is drawn on a stage: the width it is laid out at, and how much smaller it shows. Without a
 * page width, or before the stage is measured, the page takes the stage as it is. A stage wider than the page widens the page.
 */
export function pageLayout(stageWidth: number | null, pageWidth: number | null, isFit: boolean): { width: number | null; scale: number } {
    if (pageWidth === null || stageWidth === null) {
        return { width: null, scale: 1 };
    }

    return { width: Math.max(stageWidth, pageWidth), scale: isFit ? Math.min(1, stageWidth / pageWidth) : 1 };
}

/** A box or position of the framed page as it shows on the stage. */
export function scaled<Box extends object>(box: Box, scale: number): Box {
    return scale === 1 ? box : (Object.fromEntries(Object.entries(box).map(([key, value]) => [key, typeof value === 'number' ? value * scale : value])) as Box);
}
