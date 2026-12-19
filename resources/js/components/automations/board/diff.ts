/** A line diff for memory and for the prompt of a card. Memory is at most 8,000 characters, so a plain table of the longest common run is cheap. */

export type DiffLine = { kind: 'add' | 'del' | 'ctx'; text: string; oldNumber: number | null; newNumber: number | null };
export type DiffRow = DiffLine | { kind: 'fold'; hidden: number };

const linesOf = (text: string): string[] => (text === '' ? [] : text.replace(/\r\n?/g, '\n').replace(/\n$/, '').split('\n'));

/** Every line of both texts, in order, marked as added, removed or unchanged. */
export function lineDiff(before: string, after: string): DiffLine[] {
    const a = linesOf(before);
    const b = linesOf(after);
    const table: number[][] = Array.from({ length: a.length + 1 }, () => Array.from({ length: b.length + 1 }, () => 0));

    for (let i = a.length - 1; i >= 0; i--) {
        for (let j = b.length - 1; j >= 0; j--) {
            table[i][j] = a[i] === b[j] ? table[i + 1][j + 1] + 1 : Math.max(table[i + 1][j], table[i][j + 1]);
        }
    }

    const out: DiffLine[] = [];
    let i = 0;
    let j = 0;

    while (i < a.length || j < b.length) {
        if (i < a.length && j < b.length && a[i] === b[j]) {
            out.push({ kind: 'ctx', text: a[i], oldNumber: i + 1, newNumber: j + 1 });
            i++;
            j++;
        } else if (i < a.length && (j === b.length || table[i + 1][j] >= table[i][j + 1])) {
            out.push({ kind: 'del', text: a[i], oldNumber: i + 1, newNumber: null });
            i++;
        } else {
            out.push({ kind: 'add', text: b[j], oldNumber: null, newNumber: j + 1 });
            j++;
        }
    }

    return out;
}

export function diffStats(lines: DiffLine[]): { added: number; removed: number } {
    return { added: lines.filter((line) => line.kind === 'add').length, removed: lines.filter((line) => line.kind === 'del').length };
}

/** Keeps `context` unchanged lines around each change and folds the rest into one row that says how many it hides. */
export function foldDiff(lines: DiffLine[], context = 1): DiffRow[] {
    const keep = lines.map((line, index) => line.kind !== 'ctx' || lines.slice(Math.max(0, index - context), index + context + 1).some((near) => near.kind !== 'ctx'));
    const rows: DiffRow[] = [];
    let hidden = 0;

    lines.forEach((line, index) => {
        if (keep[index]) {
            if (hidden > 0) {
                rows.push({ kind: 'fold', hidden });
                hidden = 0;
            }
            rows.push(line);
        } else {
            hidden++;
        }
    });

    if (hidden > 0) {
        rows.push({ kind: 'fold', hidden });
    }

    return rows;
}

/** "+3 −1", or null when nothing changed. */
export function diffChipText({ added, removed }: { added: number; removed: number }): string | null {
    const parts = [added > 0 ? `+${added}` : null, removed > 0 ? `−${removed}` : null].filter((part) => part !== null);

    return parts.length === 0 ? null : parts.join(' ');
}
