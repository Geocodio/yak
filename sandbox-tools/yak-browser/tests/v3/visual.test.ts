import { test } from 'node:test';
import assert from 'node:assert';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { visualViewHtml } from '../../src/v3/views/visual.ts';
import { DEFAULT_THEME } from '../../src/v3/views/frame.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { launchChromium } from '../../src/v3/playwright.ts';
import { runAction } from '../../src/v3/actions.ts';

const SVG = '<svg width="200" height="80"><g data-step="1"><rect width="50" height="50"/></g><g data-step="2"><rect x="60" width="50" height="50"/></g></svg>';
const write = () => {
  const file = join(mkdtempSync(join(tmpdir(), 'yak-visual-')), 'flow.html');
  writeFileSync(file, SVG);
  return file;
};

test('visual wraps the file in a frame with the testid and hides stepped elements', () => {
  const html = visualViewHtml(write(), DEFAULT_THEME);
  assert.ok(html.includes('data-testid="visual"') && html.includes(SVG));
  assert.ok(html.includes('[data-step]{opacity:0') && html.includes('[data-revealed="12"] [data-step="12"]'));
});

test('step reveals data-step elements up to n', { skip: skipWithoutChromium }, async () => {
  const browser = await launchChromium();
  const page = await (await browser.newContext()).newPage();
  try {
    await page.setContent(visualViewHtml(write(), DEFAULT_THEME));
    const opacity = (n: number) => page.locator(`[data-step="${n}"]`).evaluate((el: Element) => getComputedStyle(el).opacity);
    assert.strictEqual(await opacity(2), '0');
    await runAction(page, { step: 2 }, 'http://localhost');
    assert.strictEqual(await opacity(1), '1');
    assert.strictEqual(await opacity(2), '1');
  } finally {
    await browser.close();
  }
});
