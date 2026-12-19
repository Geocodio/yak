import { TIMING, buildBlocks, type ShotBlock } from '../lib/v3/blocks';
import { DEFAULT_FPS } from '../lib/v3/types';
import { SAMPLE_MANIFEST, SAMPLE_SCRIPT } from './sample';

/** The moments of the cut the theme page lets you jump to. */
export type BlockKind = 'shot' | 'focus' | 'summary';

/** How far into the recap the preview settles, once its checklist has ticked in. */
const RECAP_SETTLE_SECONDS = 1.2;

/**
 * The frame for each moment of the sample cut: the shot with its caption in,
 * the same shot once the camera has settled on the focus, and the finished
 * recap card. Each lands where the frame is fully painted, never on a fade.
 */
export function blockOffsets(): Record<BlockKind, number> {
  const { blocks } = buildBlocks({
    script: SAMPLE_SCRIPT,
    manifest: SAMPLE_MANIFEST,
    voiceover: null,
    fps: DEFAULT_FPS,
  });
  const fps = DEFAULT_FPS;
  const shot = blocks.find((block): block is ShotBlock => block.kind === 'shot');
  const recap = blocks.find((block) => block.kind === 'summary');
  const last = (block: { startFrame: number; durationInFrames: number }) => block.startFrame + block.durationInFrames - 1;

  return {
    shot: shot ? shot.startFrame + Math.round((shot.transitionInSeconds + TIMING.captionFadeSeconds + 0.2) * fps) : 0,
    focus: shot
      ? Math.min(last(shot), shot.startFrame + Math.round((shot.transitionInSeconds + shot.playSeconds + TIMING.zoomSeconds) * fps))
      : 0,
    summary: recap ? Math.min(last(recap), recap.startFrame + Math.round(RECAP_SETTLE_SECONDS * fps)) : 0,
  };
}

/** The frame `<Player>` opens on: the opening shot with its caption in. */
export function previewInitialFrame(): number {
  return blockOffsets().shot;
}
