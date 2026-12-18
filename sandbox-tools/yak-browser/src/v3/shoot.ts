import { execFileSync } from 'node:child_process';
import { copyFileSync, existsSync, mkdirSync, readFileSync, renameSync, rmSync, writeFileSync } from 'node:fs';
import { mkdtempSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import type { Browser, BrowserContext, Page } from 'playwright-core';
import { launchChromium } from './playwright.ts';
import { runAction, type ActionContext } from './actions.ts';
import { readWalkthroughData } from './walkthroughData.ts';
import { terminalViewHtml } from './views/terminal.ts';
import { firstNavigate, needsBase } from './dryRun.ts';
import { savedRun, scrubSecrets } from './terminalRuns.ts';
import { ensureCursor, moveCursorTo, hideCursor, showCursor } from './cursor.ts';
import { runAssetPreflight, formatPreflightFailures } from './assets.ts';
import { shotKind, type Manifest, type ManifestScreenshot, type ManifestShot, type Rect, type Script, type Shot, type ShotKind, type ScreenshotSpec } from './types.ts';

/** Footage past the edit's end, so the cut's hold always has a frame to rest on. */
const TAIL_MS = 400;
/** Filmed at twice the viewport so the cut's zoom stays sharp. */
const FILM_SCALE = 2;
const SETTLE_AFTER_LOAD_MS = 400;
const STORAGE_STATE_FILE = '.storage-state.json';

export class ShotFailedError extends Error {
  constructor(
    public readonly shotId: string,
    message: string,
  ) {
    super(message);
    this.name = 'ShotFailedError';
  }
}

export class PreflightError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'PreflightError';
  }
}

export type ShootOptions = {
  script: Script;
  base?: string;
  artifactsDir: string;
  width: number;
  height: number;
  only?: string;
  from?: string;
  projectRoot?: string;
  skipPreflight?: boolean;
  rerun?: boolean;
  /** Test hook: called with each shot's page just before its still is taken. */
  inspect?: (shot: Shot, page: Page) => Promise<void>;
};

const sleep = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

function readManifest(artifactsDir: string): Manifest | null {
  const path = join(artifactsDir, 'manifest.json');
  if (!existsSync(path)) return null;
  try {
    return JSON.parse(readFileSync(path, 'utf8')) as Manifest;
  } catch {
    return null;
  }
}

/**
 * Move a file, falling back to copy+unlink when rename cannot cross a
 * filesystem boundary. The recorded clip lives in the OS temp dir and the
 * artifacts dir is frequently a separate mount inside the sandbox container,
 * where a bare renameSync raises EXDEV. `rename` is injectable for the test.
 */
export function moveFile(
  source: string,
  destination: string,
  rename: (from: string, to: string) => void = renameSync,
): void {
  try {
    rename(source, destination);
    return;
  } catch (error) {
    const code = (error as NodeJS.ErrnoException).code;
    if (code !== 'EXDEV' && code !== 'EPERM' && code !== 'EACCES') throw error;
  }
  copyFileSync(source, destination);
  rmSync(source, { force: true });
}

function writeManifest(artifactsDir: string, manifest: Manifest): void {
  writeFileSync(join(artifactsDir, 'manifest.json'), `${JSON.stringify(manifest, null, 2)}\n`);
}

/** Wait for the network to be quiet and two animation frames to pass. */
async function settle(page: Page): Promise<void> {
  await page.waitForLoadState('networkidle').catch(() => undefined);
  await page.evaluate(
    () => new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))),
  );
  await sleep(SETTLE_AFTER_LOAD_MS);
}

type CarryOver = { url: string; scrollY: number; view?: { kind: ShotKind; html: string; title: string | null } };

const OPENING_VIEW_KEYS = ['request', 'run', 'code', 'show'] as const;

/** What the shot's clip is titled in the cut (null for page shots). */
function titleFor(shot: Shot, ctx: ActionContext, carriedTitle: string | null): string | null {
  const kind = shotKind(shot);
  if (kind === 'request') return `API request \u00b7 ${shot.do.find((a) => a.request !== undefined)?.request}`;
  if (kind === 'code') {
    const path = shot.do.find((a) => a.code !== undefined)?.code;
    if (path === undefined) return null;
    const sha = execFileSync('git', ['rev-parse', 'HEAD'], { cwd: ctx.projectRoot, encoding: 'utf8' }).trim().slice(0, 9);
    return `${path} \u00b7 read from git at ${sha}`;
  }
  if (kind === 'terminal') return 'Terminal';
  if (kind !== 'visual') return null;
  const file = shot.do.find((a) => a.show !== undefined)?.show;
  if (file === undefined) return carriedTitle;
  return /<title[^>]*>([^<]*)<\/title>/i.exec(readFileSync(resolve(ctx.artifactsDir, file), 'utf8'))?.[1]?.trim() || null;
}

type ShotResult = { entry: ManifestShot; carry: CarryOver; screenshots: ManifestScreenshot[] };

async function shootOnce(
  browser: Browser,
  shot: Shot,
  opts: ShootOptions,
  carry: CarryOver | null,
  screenshotsAfter: ScreenshotSpec[],
  ctx: ActionContext,
): Promise<ShotResult> {
  const base = opts.base ?? '';
  ctx.shotId = shot.id;
  ctx.runIndex = 0;
  ctx.gaps = [];
  ctx.events = [];
  const videoDir = mkdtempSync(join(tmpdir(), `yak-clip-${shot.id}-`));
  const statePath = join(opts.artifactsDir, STORAGE_STATE_FILE);
  const context: BrowserContext = await browser.newContext({
    viewport: { width: opts.width, height: opts.height },
    deviceScaleFactor: FILM_SCALE,
    recordVideo: { dir: videoDir, size: { width: opts.width * FILM_SCALE, height: opts.height * FILM_SCALE } },
    ...(existsSync(statePath) ? { storageState: statePath } : {}),
  });
  const contextStartedAt = Date.now();
  const page = await context.newPage();
  let isPageShot = true;
  page.on('framenavigated', () => {
    if (isPageShot) void ensureCursor(page).catch(() => undefined);
  });

  try {
    // Spec §5: the opening navigation happens BEFORE the clock starts, so the
    // page load never lands inside [start, end]. A shot that opens with a
    // `navigate` performs it here; any other shot continues from the previous
    // shot's URL and scroll offset.
    const first = shot.do[0];
    const opensWithNavigate = first.navigate !== undefined;
    const opensWithView = OPENING_VIEW_KEYS.some((key) => first[key] !== undefined);
    let skipped = 0;
    let effectiveKind: ShotKind = 'page';
    if (opensWithNavigate) {
      await runAction(page, first, base, ctx);
      skipped = 1;
    } else if (opensWithView) {
      effectiveKind = shotKind(shot);
      isPageShot = false;
      if (first.run !== undefined) {
        // The terminal with its earlier lines loads before the clock; the typing is filmed.
        await page.setContent(terminalViewHtml(ctx.transcript.map((e) => ({ ...e, typed: false })), ctx.data.theme));
      } else {
        await runAction(page, first, base, ctx);
        skipped = 1;
      }
    } else if (carry?.view) {
      effectiveKind = carry.view.kind;
      isPageShot = false;
      await page.setContent(carry.view.html);
    } else {
      await page.goto(carry?.url && carry.url !== 'about:blank' ? carry.url : base, { waitUntil: 'networkidle', timeout: 30_000 });
      if (carry !== null) {
        await page.evaluate((y) => window.scrollTo(0, y), carry.scrollY);
      }
    }

    if (isPageShot) await ensureCursor(page);
    await settle(page);

    // The recorder started with the context; `start` marks where the edit begins.
    const clipSeconds = (ms: number): number => (ms - contextStartedAt) / 1000;
    const start = clipSeconds(Date.now());

    for (const action of shot.do.slice(skipped)) {
      await runAction(page, action, base, ctx);
    }

    let rect: Rect | null = null;
    if (shot.focus !== undefined) {
      if (isPageShot) await moveCursorTo(page, shot.focus);
      const box = await page.locator(shot.focus).first().boundingBox();
      if (box === null) throw new Error(`focus selector did not resolve: ${shot.focus}`);
      rect = { x: box.x, y: box.y, w: box.width, h: box.height };
    }

    // The edit ends on the result; the cut holds it, so the clip only needs a short tail.
    const end = clipSeconds(Date.now());
    const inEdit = (at: number): boolean => at >= start && at <= end;
    const gaps = ctx.gaps
      .map(([from, to]): [number, number] => [Math.max(start, clipSeconds(from)), Math.min(end, clipSeconds(to))])
      .filter(([from, to]) => to - from > 0.05);
    const events = ctx.events.map((event) => ({ ...event, at: clipSeconds(event.at) })).filter((event) => inEdit(event.at));
    await sleep(TAIL_MS);
    await opts.inspect?.(shot, page);

    mkdirSync(join(opts.artifactsDir, 'stills'), { recursive: true });
    await page.screenshot({ path: join(opts.artifactsDir, 'stills', `${shot.id}.png`) });

    const screenshots: ManifestScreenshot[] = [];
    if (screenshotsAfter.length > 0) {
      mkdirSync(join(opts.artifactsDir, 'screenshots'), { recursive: true });
      if (isPageShot) await hideCursor(page);
      for (const spec of screenshotsAfter) {
        const file = `screenshots/${spec.id}.png`;
        await page.screenshot({ path: join(opts.artifactsDir, file) });
        screenshots.push({ id: spec.id, file, caption: spec.caption });
      }
      if (isPageShot) await showCursor(page);
    }

    const url = page.url();
    const scrollY = await page.evaluate(() => window.scrollY);
    const title = titleFor(shot, ctx, carry?.view?.title ?? null);
    let view: CarryOver['view'];
    if (url === 'about:blank' && effectiveKind !== 'page') {
      const html = effectiveKind === 'terminal' ? terminalViewHtml(ctx.transcript.map((e) => ({ ...e, typed: false })), ctx.data.theme) : await page.content();
      view = { kind: effectiveKind, html, title };
    }

    await context.storageState({ path: statePath });

    const video = page.video();
    await context.close();
    if (video === null) throw new Error('Playwright recorded no video for this shot');
    const recorded = await video.path();
    mkdirSync(join(opts.artifactsDir, 'shots'), { recursive: true });
    const clipRelative = `shots/${shot.id}.webm`;
    moveFile(recorded, join(opts.artifactsDir, clipRelative));

    return {
      entry: { id: shot.id, clip: clipRelative, start, end, rect, url, still: `stills/${shot.id}.png`, kind: shotKind(shot), title, gaps, events },
      carry: { url, scrollY, view },
      screenshots,
    };
  } catch (error) {
    await context.close().catch(() => undefined);
    throw error;
  } finally {
    rmSync(videoDir, { recursive: true, force: true });
  }
}

/** Screenshots with their own `do` list: one throwaway context, no recording. */
async function captureStandaloneScreenshots(
  browser: Browser,
  specs: ScreenshotSpec[],
  opts: ShootOptions,
  ctx: ActionContext,
): Promise<ManifestScreenshot[]> {
  if (specs.length === 0) return [];
  const statePath = join(opts.artifactsDir, STORAGE_STATE_FILE);
  const context = await browser.newContext({
    viewport: { width: opts.width, height: opts.height },
    deviceScaleFactor: 2,
    ...(existsSync(statePath) ? { storageState: statePath } : {}),
  });
  const page = await context.newPage();
  const captured: ManifestScreenshot[] = [];
  try {
    mkdirSync(join(opts.artifactsDir, 'screenshots'), { recursive: true });
    for (const spec of specs) {
      ctx.shotId = spec.id;
      ctx.runIndex = 0;
      if (opts.base) await page.goto(opts.base, { waitUntil: 'networkidle', timeout: 30_000 });
      for (const action of spec.do ?? []) {
        await runAction(page, action, opts.base ?? '', ctx);
      }
      await settle(page);
      const file = `screenshots/${spec.id}.png`;
      await hideCursor(page);
      await page.screenshot({ path: join(opts.artifactsDir, file) });
      captured.push({ id: spec.id, file, caption: spec.caption });
    }
  } finally {
    await context.close();
  }
  return captured;
}

/**
 * The shots `shoot` records: every shot, the one named by `only`, or the
 * one named by `from` and every shot after it.
 */
function selectTargets(opts: ShootOptions): Script['shots'] {
  if (opts.only !== undefined) {
    const targets = opts.script.shots.filter((s) => s.id === opts.only);
    if (targets.length === 0) throw new ShotFailedError(opts.only, `no shot named "${opts.only}" in the script`);
    return targets;
  }
  if (opts.from !== undefined) {
    const index = opts.script.shots.findIndex((s) => s.id === opts.from);
    if (index === -1) throw new ShotFailedError(opts.from, `no shot named "${opts.from}" in the script`);
    return opts.script.shots.slice(index);
  }
  return opts.script.shots;
}

/**
 * A partial run starts mid-script: rebuild the terminal history from the saved runs of
 * the shots before it, and refuse a first shot that continues a view it cannot restore.
 */
export function primeFromEarlierShots(opts: ShootOptions, first: Shot, ctx: ActionContext): void {
  const opensItself = OPENING_VIEW_KEYS.some((key) => first.do[0][key] !== undefined) || first.do[0].navigate !== undefined;
  if (!opensItself && shotKind(first) !== 'page') {
    throw new ShotFailedError(first.id, `shot "${first.id}" continues a view from an earlier shot; start from the shot that opens the view`);
  }
  for (const shot of opts.script.shots.slice(0, opts.script.shots.findIndex((s) => s.id === first.id))) {
    shot.do.filter((a) => a.run !== undefined).forEach((action, index) => {
      const run = savedRun(opts.artifactsDir, shot.id, index, action.run);
      if (run) ctx.transcript.push({ ...run, output: scrubSecrets(run.output), highlight: action.highlight ?? [] });
    });
  }
}

/**
 * Spec §5. Shoots every shot (or a subset, with `only` or `from`) into
 * <artifactsDir>/shots/<id>.webm + stills/<id>.png and writes manifest.json.
 * Each shot is retried once before ShotFailedError is thrown. The manifest
 * is written even when a shot fails, holding every shot recorded so far, so
 * a follow-up `only` or `from` run completes it instead of replacing it.
 * A partial run merges its shots into the existing manifest in script order.
 */
export async function shoot(opts: ShootOptions): Promise<Manifest> {
  mkdirSync(opts.artifactsDir, { recursive: true });
  writeFileSync(join(opts.artifactsDir, 'script.json'), `${JSON.stringify(opts.script, null, 2)}\n`);

  const ctx: ActionContext = {
    artifactsDir: opts.artifactsDir,
    shotId: '',
    projectRoot: opts.projectRoot ?? process.cwd(),
    data: readWalkthroughData(),
    transcript: [],
    runIndex: 0,
    rerun: opts.rerun ?? false,
  };

  if (needsBase(opts.script) && !opts.base) throw new Error('a shot navigates, so shoot needs --base');
  const opening = firstNavigate(opts.script);
  if (opening !== undefined && opts.skipPreflight !== true) {
    const failures = await runAssetPreflight({ base: new URL(opening, opts.base).toString(), projectRoot: opts.projectRoot });
    if (failures.length > 0) throw new PreflightError(formatPreflightFailures(failures));
  }

  const isPartialRun = opts.only !== undefined || opts.from !== undefined;
  const existing = isPartialRun ? readManifest(opts.artifactsDir) : null;
  const targets = selectTargets(opts);
  if (isPartialRun) primeFromEarlierShots(opts, targets[0], ctx);

  const browser = await launchChromium(FILM_SCALE);
  const entries: ManifestShot[] = [];
  const capturedScreenshots: ManifestScreenshot[] = [];
  let carry: CarryOver | null = null;
  let failure: ShotFailedError | null = null;

  try {
    for (const shotSpec of targets) {
      const after = opts.script.screenshots.filter((s) => s.after_shot === shotSpec.id);
      let result: ShotResult | null = null;
      let lastError: Error | null = null;
      const transcriptLength = ctx.transcript.length;
      for (let attempt = 1; attempt <= 2 && result === null; attempt += 1) {
        try {
          result = await shootOnce(browser, shotSpec, opts, carry, after, ctx);
        } catch (error) {
          ctx.transcript.length = transcriptLength;
          lastError = error as Error;
          process.stderr.write(`shot "${shotSpec.id}" attempt ${attempt} failed: ${lastError.message}\n`);
        }
      }
      if (result === null) {
        failure = new ShotFailedError(shotSpec.id, `shot "${shotSpec.id}" failed twice: ${lastError?.message ?? 'unknown error'}`);
        break;
      }
      entries.push(result.entry);
      capturedScreenshots.push(...result.screenshots);
      carry = result.carry;
    }

    if (failure === null && !isPartialRun) {
      const standalone = opts.script.screenshots.filter((s) => s.after_shot === undefined);
      capturedScreenshots.push(...(await captureStandaloneScreenshots(browser, standalone, opts, ctx)));
    }
  } finally {
    await browser.close();
  }

  const shots = opts.script.shots
    .map((spec) => entries.find((entry) => entry.id === spec.id) ?? existing?.shots.find((entry) => entry.id === spec.id))
    .filter((entry): entry is ManifestShot => entry !== undefined);

  const screenshots = [
    ...(existing?.screenshots ?? []).filter((s) => !capturedScreenshots.some((c) => c.id === s.id)),
    ...capturedScreenshots,
  ].sort(
    (a, b) =>
      opts.script.screenshots.findIndex((s) => s.id === a.id) -
      opts.script.screenshots.findIndex((s) => s.id === b.id),
  );

  const manifest: Manifest = {
    version: 3,
    width: opts.width,
    height: opts.height,
    base: opts.base ?? '',
    shots,
    screenshots,
  };
  writeManifest(opts.artifactsDir, manifest);
  if (failure !== null) throw failure;
  return manifest;
}
