import { describe, expect, it } from 'vitest';
import { MAX_ZOOM, focusCamera, project, towards } from '../camera';
import { keycaps } from '../keys';

describe('focusCamera', () => {
  it('zooms onto a small focus, at most 1.9x, and keeps it in frame', () => {
    const camera = focusCamera({ x: 600, y: 400, w: 120, h: 40 }, 1440, 900);
    expect(camera.scale).toBe(MAX_ZOOM);
    const onScreen = project({ x: 600, y: 400, w: 120, h: 40 }, camera);
    expect(onScreen.x + onScreen.w / 2).toBeCloseTo(720, 3);
    expect(onScreen.y).toBeGreaterThan(0);
  });

  it('does not zoom when the focus already fills the frame', () => {
    expect(focusCamera({ x: 0, y: 0, w: 1400, h: 850 }, 1440, 900)).toEqual({ scale: 1, x: 0, y: 0 });
  });

  it('never shows past the edge of the footage', () => {
    const camera = focusCamera({ x: 0, y: 0, w: 100, h: 30 }, 1440, 900);
    expect(camera.x).toBe(0);
    expect(camera.y).toBe(0);
    const corner = focusCamera({ x: 1400, y: 880, w: 40, h: 20 }, 1440, 900);
    expect(corner.x).toBeCloseTo(1440 - 1440 * corner.scale, 6);
    expect(corner.y).toBeCloseTo(900 - 900 * corner.scale, 6);
  });

  it('eases from no zoom', () => {
    expect(towards({ scale: 1.8, x: -100, y: -50 }, 0).scale).toBe(1);
    expect(towards({ scale: 1.8, x: -100, y: -50 }, 0.5)).toEqual({ scale: 1.4, x: -50, y: -25 });
  });
});

describe('keycaps', () => {
  it('turns Playwright keys into keycaps', () => {
    expect(keycaps('Enter')).toEqual(['↵']);
    expect(keycaps('Meta+k')).toEqual(['⌘', 'K']);
    expect(keycaps('Control+Shift+KeyP')).toEqual(['Ctrl', '⇧', 'P']);
    expect(keycaps('Escape')).toEqual(['Esc']);
  });
});
