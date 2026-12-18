import type { ManifestShot, Rect, Script, ScriptShot, Voiceover } from './types';
import { BROWSER_BAR_HEIGHT, DEFAULT_FPS, voiceoverSeconds } from './types';

export const WPM = 145;
export const READING_MINIMUM_SECONDS = 1.2;
export const READING_PAD_SECONDS = 0.5;

/**
 * Every duration of the cut, in seconds. The cut is shots only, crossfading
 * into one another, then a short recap card. A shot lasts as long as its
 * action (with idle stretches sped up) plus a hold on the result.
 */
export const TIMING = {
  shot: {
    /** The hold on the result after the action, before the next shot. */
    holdMin: 1.15,
    holdMax: 2.9,
    /** A focused shot holds long enough for the camera to settle on the result. */
    focusHoldMin: 1.85,
    /** The last shot lingers on the final result before the recap takes over. */
    finalHold: 0.8,
    voiceoverPad: 0.4,
    voiceoverLead: 0.15,
  },
  summary: { base: 2.6, perBullet: 0.4, ceiling: 5.8, voiceoverPad: 0.6, bulletStagger: 0.18 },
  /** Idle stretches (typing, loading, settling) play at least this much faster. */
  gap: { speed: 3, maxSpeed: 8, maxSeconds: 0.9 },
  /** A shorter cut is hard to follow; its holds share out the difference. */
  minimumCutSeconds: 10,
  crossfadeSeconds: 0.35,
  fadeOutSeconds: 0.35,
  zoomSeconds: 0.8,
  captionFadeSeconds: 0.25,
} as const;

/** Reading time = words / 145 wpm * 60 s + 0.5 s, never below 1.2 s. */
export function readingSeconds(text: string): number {
  const words = text.trim().split(/\s+/).filter(Boolean).length;
  return Math.max(READING_MINIMUM_SECONDS, (words / WPM) * 60 + READING_PAD_SECONDS);
}

function clamp(value: number, floor: number, ceiling: number): number {
  return Math.min(ceiling, Math.max(floor, value));
}

/** One stretch of the clip played at `speed`, placed at `outStart` seconds into the shot. */
export type ClipSegment = { outStart: number; srcStart: number; srcEnd: number; speed: number };

/**
 * Split `[start, end]` of the clip into normal and sped-up stretches. A gap
 * plays at least `TIMING.gap.speed` times faster, and faster still (up to
 * `maxSpeed`) so it never takes more than `maxSeconds` on screen.
 */
export function clipSegments(start: number, end: number, gaps: [number, number][] = []): ClipSegment[] {
  const segments: ClipSegment[] = [];
  let cursor = start;
  let out = 0;
  const push = (srcStart: number, srcEnd: number, speed: number): void => {
    if (srcEnd - srcStart <= 0.001) return;
    segments.push({ outStart: out, srcStart, srcEnd, speed });
    out += (srcEnd - srcStart) / speed;
  };
  const sorted = [...gaps].sort((a, b) => a[0] - b[0]);
  for (const [gapStart, gapEnd] of sorted) {
    const from = Math.max(cursor, gapStart);
    const to = Math.min(end, gapEnd);
    if (to <= from) continue;
    push(cursor, from, 1);
    const length = to - from;
    push(from, to, clamp(length / TIMING.gap.maxSeconds, TIMING.gap.speed, TIMING.gap.maxSpeed));
    cursor = to;
  }
  push(cursor, end, 1);
  return segments;
}

/** Seconds of output the segments fill. */
export function playedSeconds(segments: ClipSegment[]): number {
  const last = segments[segments.length - 1];
  return last ? last.outStart + (last.srcEnd - last.srcStart) / last.speed : 0;
}

/** The clip time shown `outSeconds` into the shot; past the end it holds the last moment. */
export function sourceSeconds(segments: ClipSegment[], outSeconds: number, fallback: number): number {
  let current: ClipSegment | undefined;
  for (const segment of segments) {
    if (segment.outStart <= outSeconds) current = segment;
  }
  if (!current) return segments[0]?.srcStart ?? fallback;
  return Math.min(current.srcEnd, current.srcStart + (outSeconds - current.outStart) * current.speed);
}

/** The play time of a clip-time moment (a click), or null when it falls outside the cut. */
export function outputSeconds(segments: ClipSegment[], clipSeconds: number): number | null {
  for (const segment of segments) {
    if (clipSeconds >= segment.srcStart && clipSeconds <= segment.srcEnd) {
      return segment.outStart + (clipSeconds - segment.srcStart) / segment.speed;
    }
  }
  return null;
}

export type BlockVoiceover = {
  file: string;
  /** Offset from the block start at which the line begins. */
  startSeconds: number;
};

type BlockCommon = {
  id: string;
  startFrame: number;
  startSeconds: number;
  durationInFrames: number;
  durationSeconds: number;
  /** Crossfade from the previous block; 0 for the opening shot. Part of this block's time. */
  transitionInSeconds: number;
  voiceover: BlockVoiceover | null;
};

export type ShotBlock = BlockCommon & {
  kind: 'shot';
  shot: ScriptShot;
  manifestShot: ManifestShot;
  clip: string;
  /** Raw clip time between the manifest's `start` and `end`. */
  clipSeconds: number;
  /** How the clip plays, with idle stretches sped up. */
  segments: ClipSegment[];
  /** Output seconds the action takes once the gaps are sped up. */
  playSeconds: number;
  /** Seconds the result holds (last frame, zoomed onto the focus) after the action. */
  holdSeconds: number;
  /** The next shot continues this one's take: the camera eases back out and the cut runs straight on. */
  runsOn: boolean;
};

export type SummaryBlock = BlockCommon & { kind: 'summary' };

export type Block = ShotBlock | SummaryBlock;

export type Timeline = {
  fps: number;
  width: number;
  height: number;
  blocks: Block[];
  durationSeconds: number;
  durationInFrames: number;
};

export type BuildBlocksInput = {
  script: Script;
  manifest: { width: number; height: number; clip?: string | null; shots: ManifestShot[] };
  voiceover?: Voiceover;
  fps?: number;
};

/**
 * How long a shot holds its result: whatever reading time the caption still
 * needs once the action has played, between 1.15 and 2.9 s, and long enough for
 * the camera to settle when the shot zooms onto a focus.
 */
export function holdSeconds(say: string, playSeconds: number, rect: Rect | null | undefined, runsOn = false): number {
  const floor = rect ? TIMING.shot.focusHoldMin : TIMING.shot.holdMin;
  const hold = clamp(readingSeconds(say) - playSeconds, floor, TIMING.shot.holdMax);
  // Zooming back out before the next shot carries on takes its own time on top of the hold.
  return rect && runsOn ? hold + TIMING.zoomSeconds : hold;
}

/** The recap's readable time: a base plus a beat per bullet, capped unless narration needs longer. */
export function summarySeconds(bullets: number, voiceover: number | null): number {
  const floor = TIMING.summary.base + TIMING.summary.perBullet * bullets;
  const driven = voiceover === null ? null : voiceover + TIMING.summary.voiceoverPad;
  return driven === null ? Math.min(floor, TIMING.summary.ceiling) : Math.max(floor, driven);
}

/**
 * The single source of truth for the cut. The composition renders from this
 * and `scripts/timeline.ts` prints it, so the host can derive chapters,
 * expected duration and caption fit before a render starts.
 */
export function buildBlocks(input: BuildBlocksInput): Timeline {
  const fps = input.fps ?? DEFAULT_FPS;
  const { script, manifest } = input;
  const voiceover = input.voiceover ?? null;

  const blocks: Block[] = [];
  let frame = 0;

  const add = <T extends Block>(
    partial: Omit<T, 'startFrame' | 'startSeconds' | 'durationInFrames' | 'durationSeconds'>,
    readable: number,
  ): T => {
    const durationInFrames = Math.max(1, Math.round((partial.transitionInSeconds + readable) * fps));
    const block = {
      ...partial,
      startFrame: frame,
      startSeconds: frame / fps,
      durationInFrames,
      durationSeconds: durationInFrames / fps,
    } as T;
    blocks.push(block);
    frame += durationInFrames;
    return block;
  };

  type Planned = { shot: ScriptShot; manifestShot: ManifestShot; segments: ClipSegment[]; playSeconds: number; readable: number; runsOn: boolean };
  const planned: Planned[] = [];
  const present = script.shots
    .map((shot) => ({ shot, manifestShot: manifest.shots.find((candidate) => candidate.id === shot.id) }))
    .filter((item): item is { shot: ScriptShot; manifestShot: ManifestShot } => item.manifestShot !== undefined);
  for (const [index, { shot, manifestShot }] of present.entries()) {
    const runsOn = present[index + 1]?.manifestShot.joined === true;
    const finalHold = index === present.length - 1 ? TIMING.shot.finalHold : 0;
    const segments = clipSegments(manifestShot.start, Math.max(manifestShot.start, manifestShot.end), manifestShot.gaps ?? []);
    const playSeconds = playedSeconds(segments);
    const lineSeconds = voiceoverSeconds(voiceover, shot.id);
    const readable = Math.max(
      playSeconds + holdSeconds(shot.say, playSeconds, manifestShot.rect, runsOn),
      lineSeconds === null ? 0 : TIMING.shot.voiceoverLead + lineSeconds + TIMING.shot.voiceoverPad,
    ) + finalHold;
    planned.push({ shot, manifestShot, segments, playSeconds, readable, runsOn });
  }

  const outroSeconds = voiceoverSeconds(voiceover, 'outro');
  const recapSeconds = summarySeconds(script.summary.length, outroSeconds);
  const estimate =
    planned.reduce((total, p) => total + p.readable, 0) +
    planned.filter((p, i) => i > 0 && p.manifestShot.joined !== true).length * TIMING.crossfadeSeconds +
    TIMING.crossfadeSeconds + recapSeconds + TIMING.fadeOutSeconds;
  const stretch = planned.length > 0 ? Math.max(0, TIMING.minimumCutSeconds - estimate) / planned.length : 0;

  for (const { shot, manifestShot, segments, playSeconds, readable, runsOn } of planned) {
    // The opening shot and a shot that carries on the previous take start without a crossfade.
    const transitionInSeconds = blocks.length === 0 || manifestShot.joined === true ? 0 : TIMING.crossfadeSeconds;
    const entry = voiceover?.[shot.id] ?? null;
    const block = add<ShotBlock>(
      {
        kind: 'shot',
        id: shot.id,
        shot,
        manifestShot,
        clip: manifestShot.clip ?? manifest.clip ?? `shots/${shot.id}.webm`,
        clipSeconds: Math.max(0, manifestShot.end - manifestShot.start),
        segments,
        playSeconds,
        holdSeconds: 0,
        runsOn,
        transitionInSeconds,
        voiceover: entry ? { file: entry.file, startSeconds: transitionInSeconds + TIMING.shot.voiceoverLead } : null,
      },
      readable + stretch,
    );
    block.holdSeconds = block.durationSeconds - transitionInSeconds - playSeconds;
  }

  add<SummaryBlock>(
    {
      kind: 'summary',
      id: 'summary',
      transitionInSeconds: TIMING.crossfadeSeconds,
      voiceover: voiceover?.outro ? { file: voiceover.outro.file, startSeconds: TIMING.crossfadeSeconds } : null,
    },
    recapSeconds,
  );

  const durationInFrames = frame + Math.round(TIMING.fadeOutSeconds * fps);

  return {
    fps,
    width: manifest.width,
    height: manifest.height + BROWSER_BAR_HEIGHT,
    blocks,
    durationInFrames,
    durationSeconds: durationInFrames / fps,
  };
}
