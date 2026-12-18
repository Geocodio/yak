import React from 'react';
import { Easing, interpolate } from 'remotion';
import { keycaps } from '../../lib/v3/keys';
import type { ResolvedFonts } from './useThemeFonts';

export type ClickMark = { at: number; x: number; y: number };
export type KeyMark = { at: number; label: string };

const RIPPLE_SECONDS = 0.45;
const KEY_SECONDS = 1.1;

/**
 * A click: one hairline ring that opens from the pointer tip and fades, with
 * a faint fill under it. Drawn inside the camera, in footage coordinates.
 */
export const ClickRipples: React.FC<{ clicks: ClickMark[]; seconds: number }> = ({ clicks, seconds }) => (
  <>
    {clicks.map((click) => {
      const age = seconds - click.at;
      if (age < 0 || age > RIPPLE_SECONDS) return null;
      const progress = Easing.out(Easing.cubic)(age / RIPPLE_SECONDS);
      const size = 8 + 26 * progress;
      return (
        <div
          key={`${click.at}-${click.x}-${click.y}`}
          style={{
            position: 'absolute',
            left: click.x - size / 2,
            top: click.y - size / 2,
            width: size,
            height: size,
            borderRadius: '50%',
            border: '1.5px solid rgba(255,255,255,0.9)',
            background: 'rgba(255,255,255,0.12)',
            boxShadow: '0 0 0 0.5px rgba(0,0,0,0.25)',
            opacity: 0.85 * (1 - progress),
            pointerEvents: 'none',
          }}
        />
      );
    })}
  </>
);

/** A key press: small keycaps that rise in at the bottom right of the footage and fade. */
export const KeyHints: React.FC<{ keys: KeyMark[]; seconds: number; fonts: ResolvedFonts; bottom: number }> = ({
  keys,
  seconds,
  fonts,
  bottom,
}) => {
  const current = [...keys].reverse().find((key) => seconds >= key.at && seconds - key.at <= KEY_SECONDS);
  if (!current) return null;
  const age = seconds - current.at;
  const opacity = interpolate(age, [0, 0.12, KEY_SECONDS - 0.25, KEY_SECONDS], [0, 1, 1, 0], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });
  const rise = interpolate(age, [0, 0.18], [6, 0], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic) });
  return (
    <div
      data-testid="key-hint"
      style={{
        position: 'absolute',
        right: 32,
        bottom,
        display: 'flex',
        gap: 6,
        opacity,
        transform: `translateY(${rise}px)`,
        pointerEvents: 'none',
      }}
    >
      {keycaps(current.label).map((cap, index) => (
        <div
          key={`${cap}-${index}`}
          style={{
            minWidth: 34,
            height: 34,
            padding: '0 10px',
            boxSizing: 'border-box',
            borderRadius: 8,
            background: 'rgba(24,27,31,0.78)',
            border: '1px solid rgba(255,255,255,0.14)',
            boxShadow: '0 4px 14px rgba(0,0,0,0.22)',
            color: 'rgba(255,255,255,0.95)',
            fontFamily: fonts.mono,
            fontSize: 16,
            display: 'flex',
            alignItems: 'center',
            justifyContent: 'center',
          }}
        >
          {cap}
        </div>
      ))}
    </div>
  );
};
