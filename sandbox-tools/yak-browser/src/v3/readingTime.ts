import type { Action, Script } from './types.ts';

const WORDS_PER_MINUTE = 145;
const READING_PAD_SECONDS = 0.5;
const READING_FLOOR_SECONDS = 1.2;

/** Mirrors video/src/lib/v3/blocks.ts: words / 145 wpm x 60 s + 0.5 s, with a 1.2 s floor. */
export function readingTimeSeconds(text: string): number {
  const words = text.trim().split(/\s+/).filter((w) => w.length > 0).length;
  return Math.max(READING_FLOOR_SECONDS, (words / WORDS_PER_MINUTE) * 60 + READING_PAD_SECONDS);
}

function clamp(value: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, value));
}

/** Typing and settling play about three times faster in the cut. */
const typed = (text: string): number => (text.length * 0.045) / 3;

/** Rough on-screen seconds of one action once the cut has sped up its idle stretches. */
function actionSeconds(action: Action, first: boolean): number {
  if (action.navigate !== undefined) return first ? 0 : 0.5;
  if (action.click !== undefined || action.hover !== undefined || action.fill !== undefined) return 1.4;
  if (action.scroll_to !== undefined) return 0.9;
  if (action.type !== undefined) return typed(action.type) + 0.2;
  if (action.press !== undefined) return 0.6;
  if (action.run !== undefined) return typed(action.run) + 0.8;
  if (action.request !== undefined || action.code !== undefined || action.show !== undefined) return first ? 0 : 0.3;
  if (action.step !== undefined) return 0.7;
  return 0.3;
}

/** The cut is never shorter than this; the renderer stretches the holds to reach it. */
export const MINIMUM_CUT_SECONDS = 10;

/**
 * Estimate of the cut (video/src/lib/v3/blocks.ts) before anything is
 * recorded: each shot's action with its gaps sped up, a 1.15-2.9 s hold, a
 * 0.35 s crossfade between shots, a longer last hold, and the recap card.
 */
export function estimatedCutSeconds(script: Script): number {
  const shots = script.shots.reduce((total, shot) => {
    const play = (Array.isArray(shot.do) ? shot.do : []).reduce((sum, action, i) => sum + actionSeconds(action, i === 0), 0);
    const hold = clamp(readingTimeSeconds(shot.say) - play, shot.focus === undefined ? 1.15 : 1.85, 2.9);
    return total + play + hold;
  }, 0);
  const finalHold = script.shots.length > 0 ? 0.8 : 0;
  const crossfades = script.shots.length * 0.35;
  const recap = Math.min(5.8, 2.6 + 0.4 * script.summary.length) + 0.35;
  return Math.max(MINIMUM_CUT_SECONDS, shots + finalHold + crossfades + recap);
}
