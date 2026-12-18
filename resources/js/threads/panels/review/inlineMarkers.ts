/** Where something sits in a diff: after the line of one side that has this number. */
export type MarkerPlace = { side: 'old' | 'new'; line: number };

type NumberedLine = { kind?: 'context' | 'added' | 'removed'; oldNumber: number | null; newNumber: number | null };

const isAt = (line: NumberedLine, place: MarkerPlace): boolean => (place.side === 'old' ? line.oldNumber : line.newNumber) === place.line;

/**
 * Cuts the lines of a diff after each line a marker points at, so the marker can be drawn between two runs of rows. A
 * marker on a removed line waits for the end of its run of changes, so it never splits a removed line from the line
 * that replaces it. The last run holds the lines after the final marker and no markers.
 */
export function splitAtMarkers<Line extends NumberedLine, Marker extends MarkerPlace>(lines: Line[], markers: Marker[]): { lines: Line[]; markers: Marker[] }[] {
    const parts: { lines: Line[]; markers: Marker[] }[] = [];
    let run: Line[] = [];
    let waiting: Marker[] = [];

    lines.forEach((line, index) => {
        run.push(line);
        waiting.push(...markers.filter((marker) => isAt(line, marker)));
        const next = lines[index + 1];
        const isInsideChange = line.kind === 'removed' && next !== undefined && next.kind !== undefined && next.kind !== 'context';

        if (waiting.length > 0 && !isInsideChange) {
            parts.push({ lines: run, markers: waiting });
            run = [];
            waiting = [];
        }
    });

    if (run.length > 0 || parts.length === 0) {
        parts.push({ lines: run, markers: [] });
    }

    return parts;
}

/** The markers whose line is not on screen at all: in a stretch of unchanged lines, or outside the diff. */
export function unplacedMarkers<Marker extends MarkerPlace>(markers: Marker[], visible: { old: Map<number, string>; new: Map<number, string> }): Marker[] {
    return markers.filter((marker) => !visible[marker.side].has(marker.line));
}
