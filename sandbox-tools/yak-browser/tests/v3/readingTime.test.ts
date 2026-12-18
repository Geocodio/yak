import { test } from 'node:test';
import assert from 'node:assert';
import { readingTimeSeconds, estimatedCutSeconds } from '../../src/v3/readingTime.ts';
import { lintScriptStatic } from '../../src/v3/lint.ts';
import type { Script } from '../../src/v3/types.ts';

test('reading time has a 1.2 s floor', () => {
  assert.strictEqual(readingTimeSeconds('hi'), 1.2);
  assert.strictEqual(readingTimeSeconds('   '), 1.2);
});

test('reading time is words / 165 wpm plus 0.5 s', () => {
  const words = new Array(33).fill('word').join(' ');
  // 33 / 165 * 60 = 12 s, + 0.5
  assert.ok(Math.abs(readingTimeSeconds(words) - 12.5) < 0.001);
});

const script = (shots: number): Script => ({
  version: 3,
  title: 'T',
  summary: ['One', 'Two'],
  shots: Array.from({ length: shots }, (_, i) => ({
    id: `s${i}`,
    chapter: i < shots / 2 ? 'A' : 'B',
    say: 'The page now shows the new warning callout.',
    do: [{ navigate: '/' }, { click: 'button' }],
  })),
  screenshots: [{ id: 'one', caption: 'The new section', after_shot: 's0' }],
});

test('estimated cut length grows with the number of shots', () => {
  const four = estimatedCutSeconds(script(4));
  const eight = estimatedCutSeconds(script(8));
  assert.ok(eight > four, `${eight} should exceed ${four}`);
});

test('a four-shot script lands inside the 15-45 s target', () => {
  const seconds = estimatedCutSeconds(script(4));
  assert.ok(seconds >= 15 && seconds <= 45, `expected 15-45 s, got ${seconds}`);
});

test('a one-shot script is stretched to 10 s and passes', () => {
  assert.strictEqual(estimatedCutSeconds(script(1)), 10);
  assert.deepStrictEqual(lintScriptStatic({ ...script(1), summary: ['One'] }), []);
});
