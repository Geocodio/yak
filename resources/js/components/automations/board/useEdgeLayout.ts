import { useLayoutEffect, useState, type RefObject } from 'react';
import { layoutEdges, STACKED_BELOW_PX, type EdgeSpec, type LaidEdge, type Rect } from './edges.ts';

export type EdgeLayout = { edges: LaidEdge[]; isStacked: boolean };

/**
 * Measures the boxes of the board (`[data-box]` inside `grid`) and lays the lines between them. It measures again whenever the grid
 * or a box changes size, so the lines follow a window that is dragged, a phone that turns and a box whose text wraps.
 * Under {@link STACKED_BELOW_PX} the columns stack and no line is drawn.
 */
export function useEdgeLayout(grid: RefObject<HTMLElement | null>, specs: EdgeSpec[]): EdgeLayout {
    const [layout, setLayout] = useState<EdgeLayout>({ edges: [], isStacked: false });
    const specsKey = JSON.stringify(specs);

    useLayoutEffect(() => {
        const element = grid.current;

        if (element === null) {
            return undefined;
        }

        const measure = () => {
            const frame = element.getBoundingClientRect();
            const isStacked = frame.width < STACKED_BELOW_PX;
            const rects: Record<string, Rect> = {};

            if (!isStacked) {
                element.querySelectorAll<HTMLElement>('[data-box]').forEach((box) => {
                    // A box that is lifted by its hover still counts at its place: only its size and position in the grid matter.
                    const rect = box.getBoundingClientRect();
                    rects[box.dataset.box as string] = { x: rect.left - frame.left, y: rect.top - frame.top, width: rect.width, height: rect.height };
                });
            }

            setLayout({ isStacked, edges: isStacked ? [] : layoutEdges(rects, JSON.parse(specsKey) as EdgeSpec[]) });
        };
        const observer = new ResizeObserver(measure);
        observer.observe(element);
        element.querySelectorAll('[data-box]').forEach((box) => observer.observe(box));
        measure();

        return () => observer.disconnect();
    }, [grid, specsKey]);

    return layout;
}
