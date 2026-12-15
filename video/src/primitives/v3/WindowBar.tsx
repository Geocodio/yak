import React from 'react';
import { BROWSER_BAR_HEIGHT } from '../../lib/v3/types';
import type { Theme } from '../../lib/v3/types';
import type { ResolvedFonts } from './useThemeFonts';

export type WindowBarProps = {
  /** Null draws no title and no traffic lights: a visual's bar is just a strip of theme background. */
  title: string | null;
  dark: boolean;
  width: number;
  fonts: ResolvedFonts;
  /** Only used by the title-less visual bar. */
  background?: string;
};

const TRAFFIC_LIGHTS = ['#E5645A', '#E9B33F', '#5FC26B'];

/** Window chrome for request, terminal and code shots: three dots and a centred title. */
export const WindowBar: React.FC<WindowBarProps> = ({ title, dark, width, fonts, background }) => {
  const plain = title === null && background !== undefined;
  return (
    <div
      data-testid="window-bar"
      style={{
        position: 'absolute',
        top: 0,
        left: 0,
        width,
        height: BROWSER_BAR_HEIGHT,
        background: plain ? background : dark ? '#2C3338' : '#ECEAE4',
        borderBottom: plain ? 'none' : `1px solid ${dark ? '#1F2428' : '#D6D3CB'}`,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        padding: '0 16px',
        fontFamily: fonts.body,
        fontSize: 15,
        color: dark ? '#D8DCDF' : '#3A3F44',
        boxSizing: 'border-box',
      }}
    >
      {plain ? null : (
        <div style={{ position: 'absolute', left: 16, display: 'flex', gap: 7 }}>
          {TRAFFIC_LIGHTS.map((color) => (
            <div key={color} style={{ width: 12, height: 12, borderRadius: 6, background: color }} />
          ))}
        </div>
      )}
      {title}
    </div>
  );
};
