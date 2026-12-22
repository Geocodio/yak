import { launchChromium } from './playwright.ts';
import { runAction } from './actions.ts';
import { bringOnScreen, holdFocus } from './focus.ts';
import { runAssetPreflight, formatPreflightFailures } from './assets.ts';
import { shotKind, type Action, type Script } from './types.ts';
import { readWalkthroughData } from './walkthroughData.ts';
import { defaultBranch, diffHunks } from './gitDiff.ts';
import type { LintContext } from './lint.ts';

/** The first `navigate` target in the script, or undefined when no shot opens a page. */
export function firstNavigate(script: Script): string | undefined {
  return script.shots.flatMap((s) => (Array.isArray(s.do) ? s.do : [])).find((a) => a.navigate !== undefined)?.navigate;
}

/** True when any shot or screenshot navigates (so --base is needed). */
export function needsBase(script: Script): boolean {
  const all: Action[] = [...script.shots.flatMap((s) => s.do ?? []), ...script.screenshots.flatMap((s) => s.do ?? [])];
  return script.shots.some((s) => shotKind(s) === 'page') || all.some((a) => a.navigate !== undefined);
}

/**
 * Facts the static rules need from this run: the exported requests, the diff (only
 * read when a shot shows code) and the artifacts directory. A diff that cannot be
 * read skips the diff checks and adds a warning.
 */
export function buildLintContext(script: unknown, opts: { projectRoot?: string; artifactsDir?: string }): { ctx: LintContext; warnings: string[] } {
  const data = readWalkthroughData();
  const ctx: LintContext = {
    requestNames: new Set(data.requests.map((r) => r.name)),
    comparable: new Set(data.requests.filter((r) => r.previous !== null).map((r) => r.name)),
    artifactsDir: opts.artifactsDir,
  };
  const warnings: string[] = [];
  const shots = (script as Script | undefined)?.shots;
  const usesCode = Array.isArray(shots) && shots.some((s) => Array.isArray(s?.do) && s.do.some((a) => a?.code !== undefined));
  if (usesCode) {
    const root = opts.projectRoot ?? process.cwd();
    try {
      ctx.diffFiles = diffHunks(root, defaultBranch(root));
    } catch (error) {
      warnings.push(`could not read the diff, code lines were not checked: ${(error as Error).message}`);
    }
  }
  return { ctx, warnings };
}

const isViewAction = (a: Action): boolean => a.request !== undefined || a.run !== undefined || a.code !== undefined || a.show !== undefined || a.step !== undefined;

export type DryRunResult = {
  /** Asset preflight problems (spec §5) — an asset problem exits 4. */
  preflightFailures: string[];
  /** Selector/action problems (spec §4) — these exit 2. */
  selectorErrors: string[];
};

/**
 * Spec §4: execute every shot's actions in a headless page (no recording) and
 * report each selector that does not resolve on the page the shot ends on.
 * Runs the asset preflight first — an unstyled page makes selector results
 * meaningless. Preflight and selector problems are returned separately so
 * callers can apply the right exit code to each (asset preflight = 4,
 * selector/lint problems = 2).
 */
export async function dryRunSelectors(script: Script, base: string | undefined, projectRoot?: string): Promise<DryRunResult> {
  const errors: string[] = [];
  const browser = await launchChromium();
  let preflightFailures: string[] = [];
  try {
    const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
    const page = await context.newPage();

    const target = firstNavigate(script);
    const preflight = target !== undefined && base ? await runAssetPreflight({ base: new URL(target, base).toString(), projectRoot, page }) : [];
    if (preflight.length > 0) {
      preflightFailures = formatPreflightFailures(preflight).trimEnd().split('\n');
    } else {
      for (const shot of script.shots) {
        // Non-page shots are never executed here: `run` must not run, and the lint already checked the views.
        if (shotKind(shot) !== 'page') continue;
        for (const [index, action] of shot.do.entries()) {
          try {
            await runAction(page, action, base ?? '');
          } catch (error) {
            errors.push(`shots[${shot.id}].do[${index}]: ${(error as Error).message}`);
          }
        }
        if (shot.focus !== undefined) {
          try {
            await bringOnScreen(page, shot.focus);
            await holdFocus(page, shot.focus);
          } catch (error) {
            errors.push(`shots[${shot.id}].focus: ${(error as Error).message}`);
          }
        }
      }

      for (const spec of script.screenshots) {
        if ((spec.do ?? []).some(isViewAction)) continue;
        for (const [index, action] of (spec.do ?? []).entries()) {
          try {
            await runAction(page, action, base ?? '');
          } catch (error) {
            errors.push(`screenshots[${spec.id}].do[${index}]: ${(error as Error).message}`);
          }
        }
      }
    }

    await context.close();
  } finally {
    await browser.close();
  }
  return { preflightFailures, selectorErrors: errors };
}
