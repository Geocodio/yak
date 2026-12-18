import type { Rect } from './types';

/** `transform: translate(x, y) scale(scale)` with the origin at the top left of the footage. */
export type Camera = { scale: number; x: number; y: number };

/** Footage is filmed at 2x, so zooms up to this stay sharp. */
export const MAX_ZOOM = 1.9;
/** Room kept around the focus once zoomed. */
export const FOCUS_PADDING = 40;
const FILL_WIDTH = 0.72;
const FILL_HEIGHT = 0.62;
/** The focus settles a little above centre, leaving the lower third to the caption. */
const ANCHOR_Y = 0.44;

export const IDENTITY: Camera = { scale: 1, x: 0, y: 0 };

/**
 * The camera that frames `rect` in a `width` x `height` footage area: as
 * close as the focus allows without going past `MAX_ZOOM`, never below 1, and
 * never showing anything outside the footage.
 */
export function focusCamera(rect: Rect, width: number, height: number): Camera {
  const scale = Math.max(
    1,
    Math.min(MAX_ZOOM, (width * FILL_WIDTH) / (rect.w + FOCUS_PADDING * 2), (height * FILL_HEIGHT) / (rect.h + FOCUS_PADDING * 2)),
  );
  const centreX = rect.x + rect.w / 2;
  const centreY = rect.y + rect.h / 2;
  const clamp = (value: number, size: number) => Math.min(0, Math.max(size - size * scale, value));
  return {
    scale,
    x: clamp(width / 2 - centreX * scale, width),
    y: clamp(height * ANCHOR_Y - centreY * scale, height),
  };
}

/** Part way from no zoom to `camera`; `progress` runs 0 to 1. */
export function towards(camera: Camera, progress: number): Camera {
  return { scale: 1 + (camera.scale - 1) * progress, x: camera.x * progress, y: camera.y * progress };
}

/** Where `rect` lands on screen under `camera`. */
export function project(rect: Rect, camera: Camera): Rect {
  return { x: rect.x * camera.scale + camera.x, y: rect.y * camera.scale + camera.y, w: rect.w * camera.scale, h: rect.h * camera.scale };
}
