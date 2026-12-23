export type GroupLevel<Row> = { titleOf: (row: Row) => string; isMono?: boolean };

export type GroupedEntry<Row> = { kind: 'heading'; key: string; level: 0 | 1; title: string; isMono: boolean; count: number | null } | { kind: 'row'; row: Row };

/**
 * The rows with a heading wherever a group starts. The rows arrive sorted by their groups. `isWhole` says that no later
 * page can add to a group, so its count is true.
 */
export function withHeadings<Row>(rows: Row[], levels: GroupLevel<Row>[], { isWhole = false } = {}): GroupedEntry<Row>[] {
    const shown: string[] = [];

    return rows.flatMap((row, index): GroupedEntry<Row>[] => {
        const titles = levels.map((level) => level.titleOf(row));
        const firstChange = titles.findIndex((title, level) => title !== shown[level]);
        const headings =
            firstChange === -1
                ? []
                : titles.slice(firstChange).map((title, offset): GroupedEntry<Row> => {
                      const level = (firstChange + offset) as 0 | 1;
                      const isSameGroup = (other: Row) => titles.slice(0, level + 1).every((own, depth) => levels[depth].titleOf(other) === own);

                      return { kind: 'heading', key: `heading-${index}-${level}`, level, title, isMono: levels[level].isMono ?? false, count: isWhole ? rows.filter(isSameGroup).length : null };
                  });
        shown.splice(0, shown.length, ...titles);

        return [...headings, { kind: 'row', row }];
    });
}
