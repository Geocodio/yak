import { test } from 'node:test';
import assert from 'node:assert';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { visualViewHtml } from '../../src/v3/views/visual.ts';
import { DEFAULT_THEME } from '../../src/v3/views/frame.ts';
import { skipWithoutChromium } from '../support/browser.ts';
import { launchChromium } from '../../src/v3/playwright.ts';
import { startStaticServer } from '../support/server.ts';
import { fileURLToPath } from 'node:url';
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

const ctx = { artifactsDir: '', shotId: 's', projectRoot: '', data: { theme: DEFAULT_THEME }, transcript: [], runIndex: 0, rerun: false } as any;

test('step reveals data-step elements up to n', { skip: skipWithoutChromium }, async () => {
  const browser = await launchChromium();
  const page = await (await browser.newContext()).newPage();
  try {
    await page.setContent(visualViewHtml(write(), DEFAULT_THEME));
    const opacity = (n: number) => page.locator(`[data-step="${n}"]`).evaluate((el: Element) => getComputedStyle(el).opacity);
    assert.strictEqual(await opacity(2), '0');
    await runAction(page, { step: 2 }, 'http://localhost', ctx);
    assert.strictEqual(await opacity(1), '1');
    assert.strictEqual(await opacity(2), '1');
  } finally {
    await browser.close();
  }
});

test('step without a context or without a visual fails fast', { skip: skipWithoutChromium }, async () => {
  const browser = await launchChromium();
  const page = await (await browser.newContext()).newPage();
  try {
    await assert.rejects(runAction(page, { step: 1 }, 'http://localhost'), /step needs a shoot context/);
    await assert.rejects(runAction(page, { step: 1 }, 'http://localhost', ctx), /step needs a visual/);
  } finally {
    await browser.close();
  }
});

test('visualViewHtml refuses anything that loads or runs', () => {
  const bad = ['<script>1</script>', '<svg onload="x()"></svg>', '<iframe></iframe>', '<svg><foreignObject/></svg>',
    '<style>@import "a.css";</style>', '<div style="background:url(http://x/y.png)"></div>', '<img src="a.png">', '<a href="/x">x</a>'];
  for (const html of bad) {
    const file = join(mkdtempSync(join(tmpdir(), 'yak-visual-')), 'bad.html');
    writeFileSync(file, html);
    assert.throws(() => visualViewHtml(file, DEFAULT_THEME), /self-contained/, html);
  }
  const ok = join(mkdtempSync(join(tmpdir(), 'yak-visual-')), 'ok.html');
  writeFileSync(ok, '<svg><defs><linearGradient id="g"/></defs><rect fill="url(#g)"/><use href="#g"/></svg>');
  assert.doesNotThrow(() => visualViewHtml(ok, DEFAULT_THEME));
});

test('a navigate after show is not blocked', { skip: skipWithoutChromium }, async () => {
  const server = await startStaticServer(fileURLToPath(new URL('../fixtures/site', import.meta.url)));
  const browser = await launchChromium();
  const page = await (await browser.newContext()).newPage();
  try {
    const file = write();
    await runAction(page, { show: file }, server.url, { ...ctx, artifactsDir: '/' });
    await runAction(page, { navigate: '/second.html' }, server.url);
    assert.match(page.url(), /second\.html$/);
  } finally {
    await browser.close();
    await server.close();
  }
});
