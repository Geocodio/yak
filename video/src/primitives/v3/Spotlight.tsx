import React from 'react';
import type { Rect } from '../../lib/v3/types';

export type SpotlightProps = {
  /** Focus rect in footage coordinates; the spotlight sits inside the camera. */
  rect: Rect;
  accent: string;
  /** Current camera zoom, so the ring stays a hairline however close the camera is. */
  scale: number;
  /** 0 = invisible, 1 = the page around the focus softly dimmed and a thin accent ring. */
  progress: number;
};

const PADDING = 12;
const DIM = 0.38;

/** Softly dim everything outside the focus rect and ring it in the theme accent. */
export const Spotlight: React.FC<SpotlightProps> = ({ rect, accent, scale, progress }) => (
  <div
    style={{
      position: 'absolute',
      left: rect.x - PADDING,
      top: rect.y - PADDING,
      width: rect.w + PADDING * 2,
      height: rect.h + PADDING * 2,
      borderRadius: 12,
      boxShadow: `0 0 0 9999px rgba(20,24,28,${DIM * progress}), 0 0 ${24 / scale}px rgba(0,0,0,${0.18 * progress})`,
      outline: `${2 / scale}px solid ${accent}`,
      outlineOffset: 0,
      opacity: progress,
      pointerEvents: 'none',
    }}
  />
);
