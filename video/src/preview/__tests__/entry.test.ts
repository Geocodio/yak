import { describe, expect, it } from 'vitest';
import { blockOffsets, previewInitialFrame } from '../blockOffsets';
import { TIMING, buildBlocks } from '../../lib/v3/blocks';
import { DEFAULT_FPS } from '../../lib/v3/types';
import { SAMPLE_MANIFEST, SAMPLE_SCRIPT } from '../sample';
import { createPreviewApi } from '../entry';

const timeline = () =>
  buildBlocks({
    script: SAMPLE_SCRIPT,
    manifest: SAMPLE_MANIFEST,
    voiceover: null,
    fps: DEFAULT_FPS,
  });

describe('preview entry', () => {
  it('exposes mount, update, seekToBlock and mountCard', () => {
    const api = createPreviewApi();
    expect(typeof api.mount).toBe('function');
    expect(typeof api.update).toBe('function');
    expect(typeof api.seekToBlock).toBe('function');
    expect(typeof api.mountCard).toBe('function');
  });

  it('reports a frame for the shot, its focus and the recap, in order', () => {
    const offsets = blockOffsets();
    for (const kind of ['shot', 'focus', 'summary'] as const) {
      expect(Number.isInteger(offsets[kind])).toBe(true);
    }
    expect(offsets.shot).toBeGreaterThan(0);
    expect(offsets.focus).toBeGreaterThan(offsets.shot);
    expect(offsets.summary).toBeGreaterThan(offsets.focus);
  });

  it('lands inside each block, past its crossfade, with the camera settled for focus', () => {
    const offsets = blockOffsets();
    const { blocks } = timeline();
    const [shot, recap] = blocks;
    if (shot?.kind !== 'shot' || recap?.kind !== 'summary') throw new Error('sample cut is one shot and a recap');

    expect(offsets.focus).toBeGreaterThanOrEqual(
      shot.startFrame + Math.round((shot.transitionInSeconds + shot.playSeconds + TIMING.zoomSeconds) * DEFAULT_FPS),
    );
    expect(offsets.focus).toBeLessThan(shot.startFrame + shot.durationInFrames);
    expect(offsets.summary).toBeGreaterThanOrEqual(recap.startFrame + Math.round(recap.transitionInSeconds * DEFAULT_FPS));
    expect(offsets.summary).toBeLessThan(recap.startFrame + recap.durationInFrames);
  });

  it('starts the player on the opening shot with its caption in', () => {
    expect(previewInitialFrame()).toBe(blockOffsets().shot);
  });
});
