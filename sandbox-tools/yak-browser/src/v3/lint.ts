import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { ACTION_KEYS, PHYSICAL_ACTION_KEYS, shotKind, type Action, type Script } from './types.ts';
import { showPathError, visualFile, visualProblem } from './views/visual.ts';
import { estimatedCutSeconds } from './readingTime.ts';

export const SLUG = /^[a-z0-9]+(?:-[a-z0-9]+)*$/;

function words(text: string): number {
  return text.trim().split(/\s+/).filter((w) => w.length > 0).length;
}

export function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

/** Facts about the run that the static rules cannot know; without them those checks are skipped. */
export type LintContext = {
  requestNames?: Set<string>;
  comparable?: Set<string>;
  diffFiles?: Map<string, [number, number][]>;
  artifactsDir?: string;
};

const MAX_CODE_LINES = 18;

function lintNewActionKinds(ref: string, action: Action, errors: string[], ctx?: LintContext): void {
  if (typeof action.run === 'string' && HOSTNAME_PATTERN.test(action.run)) {
    errors.push(`${ref}: run contains a hostname`);
  }
  let range: [number, number] | null = null;
  if (typeof action.code === 'string' && action.lines === undefined) {
    errors.push(`${ref}: code needs lines, at most ${MAX_CODE_LINES}`);
  }
  if (action.lines !== undefined) {
    const match = typeof action.lines === 'string' ? /^(\d+)-(\d+)$/.exec(action.lines) : null;
    const [from, to] = match ? [Number(match[1]), Number(match[2])] : [0, 0];
    if (!match || from < 1 || from > to) {
      errors.push(`${ref}: lines must look like "10-20" with 1 <= first <= last`);
    } else if (to - from + 1 > MAX_CODE_LINES) {
      errors.push(`${ref}: code shows at most ${MAX_CODE_LINES} lines`);
    } else {
      range = [from, to];
    }
  }
  if (!ctx) return;
  if (typeof action.request === 'string' && ctx.requestNames && !ctx.requestNames.has(action.request)) {
    errors.push(`${ref}: request "${action.request}" is not in requests.json`);
  }
  if (action.compare === true && typeof action.request === 'string' && ctx.comparable && !ctx.comparable.has(action.request)) {
    errors.push(`${ref}: request "${action.request}" has no response from other code to compare`);
  }
  if (typeof action.code === 'string' && ctx.diffFiles) {
    const hunks = ctx.diffFiles.get(action.code);
    if (!hunks) {
      errors.push(`${ref}: code: ${action.code} is not in the diff`);
    } else if (range && !hunks.some(([a, b]) => range[0] <= b && range[1] >= a)) {
      errors.push(`${ref}: code: ${action.code} ${action.lines} is not in the diff`);
    }
  }
  if (typeof action.show === 'string' && ctx.artifactsDir) {
    const file = visualFile(ctx.artifactsDir, action.show);
    if (!file) {
      errors.push(`${ref}: ${showPathError(action.show)}`);
    } else if (!existsSync(file)) {
      errors.push(`${ref}: show: ${action.show} does not exist`);
    } else if ((visualProblem(readFileSync(file, 'utf8')))) {
      errors.push(`${ref}: show: ${action.show} must be self-contained (${visualProblem(readFileSync(file, 'utf8'))})`);
    }
  }
}

export function lintActions(shotRef: string, actions: unknown, errors: string[], ctx?: LintContext): void {
  if (!Array.isArray(actions) || actions.length < 1 || actions.length > 6) {
    errors.push(`${shotRef}: do must have 1-6 actions`);
    return;
  }
  let physical = 0;
  actions.forEach((raw, i) => {
    const ref = `${shotRef}.do[${i}]`;
    if (!isRecord(raw)) {
      errors.push(`${ref}: action must be an object`);
      return;
    }
    for (const key of Object.keys(raw)) {
      if (!(ACTION_KEYS as readonly string[]).includes(key)) {
        errors.push(`${ref}: unknown action "${key}"`);
      }
    }
    const action = raw as Action;
    lintNewActionKinds(ref, action, errors, ctx);
    for (const key of PHYSICAL_ACTION_KEYS) {
      if (action[key] !== undefined) physical += 1;
    }
    if (action.fill !== undefined && typeof action.value !== 'string') {
      errors.push(`${ref}: fill requires a string value`);
    }
    if (typeof action.wait === 'number' && action.wait > 5000) {
      errors.push(`${ref}: wait is capped at 5000 ms`);
    }
  });
  if (physical === 0) {
    errors.push(`${shotRef}: needs at least one physical action (a shot of only waits is rejected)`);
  }
}

const RESERVED_CHAPTERS = ['intro', 'result', 'before'];
const HOSTNAME_PATTERN = /(localhost|127\.0\.0\.1|0\.0\.0\.0|\.local\b|\.test\b|:\d{4,5}\b|preview[-.][\w-]*\.[\w-]+)/i;
const YAK_PATTERN = /\byak\b/i;

function lintChapters(shots: Script['shots'], errors: string[]): void {
  const order: string[] = [];
  for (const shot of shots) {
    const chapter = typeof shot.chapter === 'string' ? shot.chapter.trim() : '';
    if (order[order.length - 1] !== chapter) order.push(chapter);
  }
  const distinct = new Set(order);
  if (distinct.size < 1 || distinct.size > 5) {
    errors.push(`chapters: expected 1-5 distinct chapters, got ${distinct.size}`);
  }
  if (order.length !== distinct.size) {
    errors.push('chapters: must be contiguous — a chapter may not resume after another chapter');
  }
  for (const chapter of distinct) {
    if (RESERVED_CHAPTERS.includes(chapter.toLowerCase())) {
      errors.push(`chapters: "${chapter}" is a reserved chapter name`);
    }
  }
}

const SPOKEN_IDENTIFIER = /\bX-[A-Za-z]+(?:-[A-Za-z]+)+\b|[A-Za-z]+(?:_[A-Za-z]+)+/;

function lintSpoken(label: string, text: unknown, errors: string[]): void {
  const found = typeof text === 'string' ? SPOKEN_IDENTIFIER.exec(text) : null;
  if (found) errors.push(`${label}: say it in plain words; the narration reads this aloud: ${found[0]}`);
}

/** A visual must sit beside something running or real; `step` needs a `show` to step through. */
function lintVisuals(shots: Script['shots'], errors: string[]): void {
  const proof = ['page', 'request', 'terminal', 'code'];
  shots.forEach((shot, i) => {
    if (!isRecord(shot) || !Array.isArray(shot.do)) return;
    const kind = shotKind(shot);
    // A step-only shot continues the show before it, so only a shot that shows needs its own proof.
    if (kind === 'visual' && shot.do.some((a) => isRecord(a) && a.show !== undefined)) {
      const sameChapterProof = [shots[i - 1], shots[i + 1]].some(
        (n) => isRecord(n) && Array.isArray(n.do) && n.chapter === shot.chapter && proof.includes(shotKind(n)),
      );
      if (!sameChapterProof) {
        errors.push(`shots[${i}]: a visual must sit next to a page, request, terminal or code shot of the same chapter`);
      }
    }
    const hasShow = (list: unknown, before = Infinity) =>
      Array.isArray(list) && list.slice(0, before).some((a) => isRecord(a) && a.show !== undefined);
    // The shoot carries a view across the shots after it that open with no action of their own kind, so a step reaches back through step-only shots to the show.
    const carriesShow = () => {
      for (let k = i - 1; k >= 0; k -= 1) {
        const earlier = shots[k];
        if (!isRecord(earlier) || !Array.isArray(earlier.do)) return false;
        if (hasShow(earlier.do)) return true;
        if (shotKind(earlier) !== 'visual') return false;
      }
      return false;
    };
    shot.do.forEach((action, j) => {
      if (isRecord(action) && action.step !== undefined && !hasShow(shot.do, j) && !carriesShow()) {
        errors.push(`shots[${i}].do[${j}]: step needs a show in this shot or in an earlier shot that only steps through it`);
      }
    });
  });
}

function lintRepetition(shots: Script['shots'], errors: string[]): void {
  for (let i = 1; i < shots.length; i += 1) {
    const previous = shots[i - 1];
    const current = shots[i];
    const sameFocus = (previous.focus ?? null) === (current.focus ?? null);
    const sameDo = JSON.stringify(previous.do) === JSON.stringify(current.do);
    if (sameFocus && sameDo) {
      errors.push(`shots[${i}]: repeats the previous shot (same focus and identical do)`);
    }
  }
}

function lintText(label: string, text: unknown, errors: string[]): void {
  if (typeof text !== 'string') return;
  if (HOSTNAME_PATTERN.test(text)) {
    errors.push(`${label}: must not mention hostnames or ports (localhost, preview URLs)`);
  }
  if (YAK_PATTERN.test(text)) {
    errors.push(`${label}: must not mention "Yak"`);
  }
}

function lintScreenshots(script: Script, errors: string[]): void {
  const entries = script.screenshots;
  if (!Array.isArray(entries) || entries.length < 1 || entries.length > 5) {
    errors.push('screenshots must have 1-5 entries');
    return;
  }
  const shotIds = new Set(script.shots.map((s) => s.id));
  const seen = new Set<string>();
  entries.forEach((raw, index) => {
    const ref = `screenshots[${index}]`;
    if (!isRecord(raw)) {
      errors.push(`${ref}: entry must be an object`);
      return;
    }
    const entry = raw as Partial<Script['screenshots'][number]>;
    if (typeof entry.id !== 'string' || !SLUG.test(entry.id)) {
      errors.push(`${ref}: id must be a slug (lowercase letters, digits and single hyphens)`);
    } else if (seen.has(entry.id)) {
      errors.push(`${ref}: duplicate screenshot id "${entry.id}"`);
    } else {
      seen.add(entry.id);
    }
    if (typeof entry.caption !== 'string' || entry.caption.length === 0 || entry.caption.length > 100) {
      errors.push(`${ref}: caption must be a non-empty string of at most 100 characters`);
    } else {
      lintText(`${ref}.caption`, entry.caption, errors);
    }
    if (entry.after_shot === undefined) {
      if (!Array.isArray(entry.do) || entry.do.length === 0) {
        errors.push(`${ref}: needs an after_shot or its own do list`);
      } else {
        lintActions(ref, entry.do, errors);
      }
    } else if (typeof entry.after_shot !== 'string' || !shotIds.has(entry.after_shot)) {
      errors.push(`${ref}: after_shot "${String(entry.after_shot)}" names no shot`);
    }
  });
}

/**
 * Every lint rule from spec §4 and §8b that can be checked without a browser.
 * Returns one line per violation; an empty array means the script is clean.
 */
export function lintScriptStatic(input: unknown, ctx?: LintContext): string[] {
  const errors: string[] = [];
  if (!isRecord(input)) return ['script must be a JSON object'];
  const script = input as Partial<Script>;

  if (script.version !== 3) errors.push('version must be 3');
  if (typeof script.title !== 'string' || script.title.length === 0 || script.title.length > 90) {
    errors.push('title must be a non-empty string of at most 90 characters');
  }
  if (script.intro !== undefined && typeof script.intro !== 'string') {
    errors.push('intro is no longer used; leave it out');
  }
  if (script.outro !== undefined) {
    if (typeof script.outro !== 'string' || !/^Not shown:\s*\S/.test(script.outro) || script.outro.length > 120) {
      errors.push('outro is only for a "Not shown: …" line of at most 120 characters; leave it out when every goal is shown');
    }
  }
  if (!Array.isArray(script.summary) || script.summary.length < 1 || script.summary.length > 5) {
    errors.push('summary must have 1-5 bullets');
  } else {
    script.summary.forEach((bullet, i) => {
      if (typeof bullet !== 'string' || bullet.length === 0 || bullet.length > 60) {
        errors.push(`summary[${i}] must be a non-empty string of at most 60 characters`);
      }
    });
  }

  if (!Array.isArray(script.shots) || script.shots.length < 1 || script.shots.length > 12) {
    errors.push('shots must have 1-12 entries');
    return errors;
  }

  const seenIds = new Set<string>();
  script.shots.forEach((raw, index) => {
    const ref = `shots[${index}]`;
    if (!isRecord(raw)) {
      errors.push(`${ref}: shot must be an object`);
      return;
    }
    const shot = raw as Partial<Script['shots'][number]>;
    if (typeof shot.id !== 'string' || !SLUG.test(shot.id)) {
      errors.push(`${ref}: id must be a slug (lowercase letters, digits and single hyphens)`);
    } else if (seenIds.has(shot.id)) {
      errors.push(`${ref}: duplicate shot id "${shot.id}"`);
    } else {
      seenIds.add(shot.id);
    }
    if (typeof shot.chapter !== 'string' || shot.chapter.trim().length === 0) {
      errors.push(`${ref}: chapter is required`);
    }
    if (typeof shot.say !== 'string' || shot.say.length === 0) {
      errors.push(`${ref}: say is required`);
    } else {
      if (shot.say.length > 90) errors.push(`${ref}: say must be at most 90 characters`);
      if (words(shot.say) > 14) errors.push(`${ref}: say must be at most 14 words`);
    }
    if (shot.focus !== undefined && (typeof shot.focus !== 'string' || shot.focus.length === 0)) {
      errors.push(`${ref}: focus must be a non-empty selector when present`);
    }
    lintActions(ref, shot.do, errors, ctx);
  });

  const complete = script as Script;
  lintChapters(complete.shots, errors);
  lintRepetition(complete.shots, errors);
  lintVisuals(complete.shots, errors);
  lintText('title', complete.title, errors);
  lintText('outro', complete.outro, errors);
  lintSpoken('outro', complete.outro, errors);
  (Array.isArray(complete.summary) ? complete.summary : []).forEach((bullet, i) => lintText(`summary[${i}]`, bullet, errors));
  complete.shots.forEach((shot, i) => {
    lintText(`shots[${i}].say`, shot.say, errors);
    lintSpoken(`shots[${i}].say`, shot.say, errors);
  });
  lintScreenshots(complete, errors);

  const shotsWellFormed = complete.shots.every(
    (shot) => isRecord(shot) && typeof shot.say === 'string' && typeof shot.chapter === 'string',
  );
  if (shotsWellFormed && Array.isArray(complete.summary)) {
    const seconds = estimatedCutSeconds(complete);
    if (seconds > MAXIMUM_CUT_SECONDS) {
      errors.push(`estimated cut length is ${seconds.toFixed(1)} s; it must be at most ${MAXIMUM_CUT_SECONDS} s`);
    }
  }

  return errors;
}

/** The cut must stay under this; it should aim for 15-45 s. */
export const MAXIMUM_CUT_SECONDS = 90;
const TARGET_CUT_SECONDS = 45;

/** Advice that never fails the lint; `script --review` prints it. */
export function lintScriptWarnings(input: unknown): string[] {
  if (!isRecord(input) || !Array.isArray(input.shots)) return [];
  const shots = input.shots.filter((s): s is Script['shots'][number] => isRecord(s) && Array.isArray(s.do));
  const warnings: string[] = [];
  const codeShots = shots.filter((s) => shotKind(s) === 'code').length;
  if (codeShots * 3 > shots.length) {
    warnings.push('most shots are code; prove the change with requests, pages or the terminal and keep code for points nothing running can show');
  }
  const wellFormed = shots.length === input.shots.length && shots.every((s) => typeof s.say === 'string');
  if (wellFormed && Array.isArray(input.summary)) {
    const seconds = estimatedCutSeconds({ ...(input as Script), shots });
    if (seconds > TARGET_CUT_SECONDS) {
      warnings.push(`estimated cut length is ${seconds.toFixed(1)} s; aim for 15-${TARGET_CUT_SECONDS} s: drop shots that repeat a point or merge steps into one shot`);
    }
  }
  return warnings;
}
