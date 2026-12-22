import { resolve } from 'node:path';
import type { Page, Route } from 'playwright-core';
import type { Action } from './types.ts';
import type { WalkthroughData } from './walkthroughData.ts';
import { runOrReplay } from './terminalRuns.ts';
import { terminalViewHtml, type TerminalEntry } from './views/terminal.ts';
import { codeViewHtml } from './views/code.ts';
import { showPathError, visualFile, visualViewHtml } from './views/visual.ts';
import { requestViewHtml } from './views/request.ts';
import { ensureCursor, moveCursorTo, smoothScrollTo } from './cursor.ts';

/** What request, terminal and code actions need; page actions ignore it. `transcript` is the terminal's history across shots; `runIndex` counts the runs of the current shot (the shoot loop resets it per shot). */
export type ActionContext = {
  artifactsDir: string;
  shotId: string;
  projectRoot: string;
  data: WalkthroughData;
  transcript: TerminalEntry[];
  runIndex: number;
  rerun: boolean;
  /** Idle stretches (typing, loading, settling) as [from, to] wall-clock ms; the cut plays them sped up. */
  gaps?: [number, number][];
  /** Clicks and key presses with their wall-clock ms; the cut draws a ripple or keycaps for each. */
  events?: TimedEvent[];
};

export type TimedEvent = { at: number; kind: 'click'; x: number; y: number } | { at: number; kind: 'key'; label: string };

const TYPE_DELAY_MS = 45;
const SETTLE_MS = 500;
const FADE_MS = 600;
const SELECTOR_TIMEOUT_MS = 10_000;

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

/** Run `work` and mark the time it took as a gap the cut may speed up. */
export async function idle<T>(ctx: ActionContext | undefined, work: Promise<T>): Promise<T> {
  const from = Date.now();
  const result = await work;
  ctx?.gaps?.push([from, Date.now()]);
  return result;
}

const settle = (ctx: ActionContext | undefined, ms = SETTLE_MS): Promise<void> => idle(ctx, sleep(ms));

/** Time for the cut's click ripple to play at full speed before the settle is sped up. */
const RIPPLE_MS = 450;

function resolveUrl(target: string, base: string): string {
  return /^https?:\/\//i.test(target) ? target : new URL(target, base).toString();
}

export async function requireVisible(page: Page, selector: string): Promise<void> {
  try {
    await page.locator(selector).first().waitFor({ state: 'visible', timeout: SELECTOR_TIMEOUT_MS });
  } catch {
    throw new Error(`selector did not resolve: ${selector}`);
  }
}

/**
 * Execute one `do` entry with the pacing the cut needs: eased scrolling, a
 * cursor glide before every click, and a settle after navigation. Waiting,
 * typing and settling are marked as gaps for the cut to speed up, and clicks
 * and key presses are logged for it to draw. Throws an Error naming the selector when a target is missing.
 */
export async function runAction(page: Page, action: Action, base: string, ctx?: ActionContext): Promise<void> {
  if (action.request !== undefined) {
    if (!ctx) throw new Error('request needs a shoot context');
    const request = ctx.data.requests.find((r) => r.name === action.request);
    if (!request) throw new Error(`request "${action.request}" is not in requests.json`);
    await idle(ctx, page.setContent(requestViewHtml(request, { compare: action.compare === true, theme: ctx.data.theme })));
    await settle(ctx);
    return;
  }
  if (action.run !== undefined) {
    if (!ctx) throw new Error('run needs a shoot context');
    const run = await runOrReplay(ctx, ctx.runIndex++, action.run);
    const entry = { ...run, highlight: action.highlight ?? [] };
    const earlier = ctx.transcript.map((e) => ({ ...e, typed: false }));
    await page.setContent(terminalViewHtml([...earlier, { ...entry, typed: true }], ctx.data.theme));
    await page.locator('[data-term-input]').focus();
    await idle(ctx, page.keyboard.type(action.run, { delay: TYPE_DELAY_MS }));
    await settle(ctx);
    await page.locator('[data-term-pending]').evaluate((el) => { (el as HTMLElement).hidden = false; });
    ctx.transcript.push(entry);
    await sleep(SETTLE_MS);
    return;
  }
  if (action.code !== undefined) {
    if (!ctx) throw new Error('code needs a shoot context');
    const [from, to] = (action.lines ?? '').split('-').map(Number);
    await idle(ctx, (async () => page.setContent(await codeViewHtml({ path: action.code!, lines: [from, to ?? from], diff: action.diff ?? true, projectRoot: ctx.projectRoot, theme: ctx.data.theme })))());
    await settle(ctx);
    return;
  }
  if (action.show !== undefined) {
    if (!ctx) throw new Error('show needs a shoot context');
    const file = visualFile(ctx.artifactsDir, action.show);
    if (!file) throw new Error(showPathError(action.show));
    const blockNetwork = (r: Route) => (/^(data|about|blob):/.test(r.request().url()) ? r.continue() : r.abort());
    await page.route('**/*', blockNetwork);
    try {
      await idle(ctx, page.setContent(visualViewHtml(file, ctx.data.theme)));
    } finally {
      await page.unroute('**/*', blockNetwork);
    }
    await settle(ctx);
    return;
  }
  if (action.step !== undefined) {
    if (!ctx) throw new Error('step needs a shoot context');
    if ((await page.locator('[data-testid=visual]').count()) === 0) throw new Error('step needs a visual on the page: use show first');
    await page.locator('[data-testid=visual]').evaluate((el, n) => el.setAttribute('data-revealed', String(n)), action.step);
    await sleep(FADE_MS);
    return;
  }
  if (action.navigate !== undefined) {
    await idle(ctx, page.goto(resolveUrl(action.navigate, base), { waitUntil: 'networkidle', timeout: 30_000 }));
    await ensureCursor(page);
    await settle(ctx);
    return;
  }
  if (action.scroll_to !== undefined) {
    await requireVisible(page, action.scroll_to);
    await smoothScrollTo(page, action.scroll_to);
    await settle(ctx);
    return;
  }
  if (action.click !== undefined) {
    await requireVisible(page, action.click);
    await smoothScrollTo(page, action.click);
    const point = await moveCursorTo(page, action.click);
    if (point) ctx?.events?.push({ at: Date.now(), kind: 'click', x: point.x, y: point.y });
    await page.locator(action.click).first().click({ timeout: SELECTOR_TIMEOUT_MS });
    await sleep(RIPPLE_MS);
    await settle(ctx, SETTLE_MS - 100);
    return;
  }
  if (action.hover !== undefined) {
    await requireVisible(page, action.hover);
    await smoothScrollTo(page, action.hover);
    await moveCursorTo(page, action.hover);
    await page.locator(action.hover).first().hover({ timeout: SELECTOR_TIMEOUT_MS });
    await settle(ctx);
    return;
  }
  if (action.fill !== undefined) {
    await requireVisible(page, action.fill);
    await smoothScrollTo(page, action.fill);
    const point = await moveCursorTo(page, action.fill);
    if (point) ctx?.events?.push({ at: Date.now(), kind: 'click', x: point.x, y: point.y });
    await page.locator(action.fill).first().fill(action.value ?? '', { timeout: SELECTOR_TIMEOUT_MS });
    await settle(ctx);
    return;
  }
  if (action.type !== undefined) {
    await idle(ctx, page.keyboard.type(action.type, { delay: TYPE_DELAY_MS }));
    await settle(ctx);
    return;
  }
  if (action.press !== undefined) {
    ctx?.events?.push({ at: Date.now(), kind: 'key', label: action.press });
    await page.keyboard.press(action.press);
    // The keycaps stay up about a second in the cut; let it play at full speed before the settle.
    await sleep(RIPPLE_MS);
    await settle(ctx, SETTLE_MS - 100);
    return;
  }
  if (action.wait !== undefined) {
    if (typeof action.wait === 'number') {
      await settle(ctx, Math.min(5000, action.wait));
    } else {
      await idle(ctx, requireVisible(page, action.wait));
    }
    return;
  }
  throw new Error(`unknown action: ${JSON.stringify(action)}`);
}
