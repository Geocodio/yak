/** Height of the files map: 171 for borders, padding, header, bar and two 26px gaps, plus 76.4px per legend row. */
export function filesMapHeight(kinds: number): number {
  return Math.round(171 + 76.4 * Math.ceil(kinds / 3));
}

/**
 * Turn values into bar shares that sum to 1. Every non-zero value gets at least
 * `minimumShare`; the space that takes is removed from the larger values in proportion.
 */
export function barShares(values: number[], minimumShare: number): number[] {
  const total = values.reduce((sum, value) => sum + value, 0);
  if (total === 0) {
    return values.map(() => 0);
  }
  const nonZeroCount = values.filter((value) => value > 0).length;
  minimumShare = Math.min(minimumShare, 1 / nonZeroCount);
  const pinned = new Set<number>();
  const shares = values.map((value) => value / total);
  for (let round = 0; round < values.length; round++) {
    shares.forEach((share, index) => {
      if (values[index] > 0 && share < minimumShare) {
        pinned.add(index);
      }
    });
    const pinnedTotal = pinned.size * minimumShare;
    const freeValue = values.reduce((sum, value, index) => (pinned.has(index) ? sum : sum + value), 0);
    const next = values.map((value, index) =>
      pinned.has(index) ? minimumShare : freeValue === 0 ? 0 : (value / freeValue) * (1 - pinnedTotal),
    );
    const stable = next.every((share, index) => values[index] === 0 || pinned.has(index) || share >= minimumShare);
    shares.splice(0, shares.length, ...next);
    if (stable) {
      break;
    }
  }
  return shares;
}

/** 1793 becomes "1,793". */
export function formatCount(value: number): string {
  return value.toLocaleString('en-US');
}

/** The last path segment. */
export function baseName(path: string): string {
  return path.split('/').filter(Boolean).pop() ?? path;
}

/**
 * Height of the verdict card: 4 for borders and 60 for padding, a 48px header, an 18px gap plus
 * a 32px counts line when there are counts, then a 22px gap, 2px divider and 21px gap (45) plus
 * 32px per detail line with 8px between lines (40 each, less the last gap) when there are details.
 */
export function verdictCardHeight(counts: number, details: number): number {
  return 4 + 60 + 48 + (counts > 0 ? 18 + 32 : 0) + (details > 0 ? 45 + 40 * details - 8 : 0);
}

/** Width of a line pill: 28 for padding plus 15 per character of its monospace label. */
export function linePillWidth(label: string): number {
  return 28 + label.length * 15;
}
