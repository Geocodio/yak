export type OutputPage = { lines: { text: string; isCommand: boolean }[]; cursor: string; isCut: boolean };

export type Output = { lines: { id: number; text: string; isCommand: boolean }[]; next: number; isCut: boolean };

export const NO_OUTPUT: Output = { lines: [], next: 0, isCut: false };

/** The page keeps at most the last part of a very long log. */
const KEPT_LINES = 2_000;

export function addOutput(shown: Output, page: OutputPage): Output {
    const lines = [...shown.lines, ...page.lines.map((line, index) => ({ ...line, id: shown.next + index }))];

    return { lines: lines.slice(-KEPT_LINES), next: shown.next + page.lines.length, isCut: shown.isCut || page.isCut || lines.length > KEPT_LINES };
}
