/** One physical or synthetic step inside a shot's `do` list (spec §4). */
export type Action = {
  navigate?: string;
  scroll_to?: string;
  click?: string;
  fill?: string;
  value?: string;
  type?: string;
  press?: string;
  wait?: string | number;
  hover?: string;
  request?: string;
  compare?: boolean;
  run?: string;
  highlight?: string[];
  code?: string;
  lines?: string;
  diff?: boolean;
  show?: string;
  step?: number;
};

/** Action keys that count as "physical" for the at-least-one-action rule. */
export const PHYSICAL_ACTION_KEYS = ['navigate', 'scroll_to', 'click', 'fill', 'type', 'press', 'hover', 'request', 'run', 'code', 'show', 'step'] as const;

/** Every recognised action key, including `wait` and `fill`'s `value`. */
export const ACTION_KEYS = [...PHYSICAL_ACTION_KEYS, 'wait', 'value', 'compare', 'highlight', 'lines', 'diff'] as const;

/** Action keys whose value is a Playwright selector. */
export const SELECTOR_ACTION_KEYS = ['scroll_to', 'click', 'fill', 'hover'] as const;

export type Shot = {
  id: string;
  chapter: string;
  say: string;
  do: Action[];
  focus?: string;
};

export type ShotKind = 'page' | 'request' | 'terminal' | 'code' | 'visual';

/** What a shot films, from its first action (a leading `wait` defers to the next). */
export function shotKind(shot: Shot): ShotKind {
  for (const action of Array.isArray(shot.do) ? shot.do : []) {
    if (action.request !== undefined) return 'request';
    if (action.run !== undefined) return 'terminal';
    if (action.code !== undefined) return 'code';
    if (action.show !== undefined || action.step !== undefined) return 'visual';
    if (action.wait === undefined) return 'page';
  }
  return 'page';
}

export type ScreenshotSpec = {
  id: string;
  caption: string;
  after_shot?: string;
  do?: Action[];
};

export type Script = {
  version: number;
  title: string;
  /** Older scripts carry an intro; the cut no longer shows or voices it. */
  intro?: string;
  summary: string[];
  /** Optional `Not shown: …` line on the recap card. */
  outro?: string;
  shots: Shot[];
  screenshots: ScreenshotSpec[];
};

export type Rect = { x: number; y: number; w: number; h: number };

export type ManifestShot = {
  id: string;
  clip: string;
  start: number;
  end: number;
  rect: Rect | null;
  url: string;
  still: string;
  kind: ShotKind;
  title: string | null;
  /** Idle stretches of the clip, in clip seconds, that the cut plays sped up. */
  gaps: [number, number][];
  /** Clicks (page coordinates) and key presses, in clip seconds, that the cut draws. */
  events: ShotEvent[];
  /** Filmed in the same take as the shot before it, so the cut runs on with no transition. */
  joined?: boolean;
};

export type ShotEvent = { at: number; kind: 'click'; x: number; y: number } | { at: number; kind: 'key'; label: string };

export type ManifestScreenshot = {
  id: string;
  file: string;
  caption: string;
};

export type Manifest = {
  version: 3;
  width: number;
  height: number;
  base: string;
  shots: ManifestShot[];
  screenshots: ManifestScreenshot[];
};
