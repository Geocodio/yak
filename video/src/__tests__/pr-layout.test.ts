import { describe, expect, it } from 'vitest';
import { barShares, legendLineCount, baseName, filesMapHeight, formatCount, linePillWidth, verdictCardHeight } from '../lib/pr/layout';

describe('pr layout', () => {
  it('computes the files map height from kinds', () => {
    expect(filesMapHeight(5)).toBe(324);
    expect(filesMapHeight(3)).toBe(247);
    expect(filesMapHeight(7)).toBe(400);
  });

  it('computes the verdict card height from counts and detail lines', () => {
    expect(verdictCardHeight(0, 0)).toBe(112);
    expect(verdictCardHeight(2, 0)).toBe(162);
    expect(verdictCardHeight(4, 3)).toBe(162 + 45 + 120 - 8);
  });

  it('computes the line pill width from the label length', () => {
    expect(linePillWidth('L8')).toBe(58);
    expect(linePillWidth('L88')).toBe(73);
    expect(linePillWidth('L12345')).toBe(118);
  });

  it('gives every non-zero value at least the minimum share and sums to one', () => {
    const shares = barShares([96, 1050, 560, 115], 0.05);
    expect(shares[0]).toBeGreaterThanOrEqual(0.05);
    expect(shares.reduce((a, b) => a + b, 0)).toBeCloseTo(1, 9);
    expect(barShares([0, 10, 90], 0.05)[0]).toBe(0);
  });

  it('keeps shares summing to one when the minimum cannot be met', () => {
    const shares = barShares(Array(10).fill(5), 0.2);
    expect(shares.reduce((a, b) => a + b, 0)).toBeCloseTo(1, 9);
    expect(barShares([0, 0, 0], 0.05)).toEqual([0, 0, 0]);
  });

  it('wraps the legend only when the entries do not fit', () => {
    expect(legendLineCount(['3 high', '18 medium', '11 low', '3 in no area'])).toBe(1);
    expect(legendLineCount(['12 critical', '13 high', '14 unknown', '18 medium', '11 low', '13 in no area'])).toBe(2);
  });

  it('formats counts and base names', () => {
    expect(formatCount(1793)).toBe('1,793');
    expect(baseName('app/Services/OrderService.php')).toBe('OrderService.php');
  });
});
