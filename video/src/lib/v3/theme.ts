import type { PartialTheme, Theme } from './types';

/** Spec §9 defaults: a neutral palette, no Yak colors and no mascot. */
export const DEFAULT_THEME: Theme = {
  colors: {
    background: '#f5f0e8',
    surface: '#3d4f5f',
    ink: '#1f2428',
    muted: '#4e5049',
    accent: '#c4744a',
    done: '#7a8c5e',
    captionBg: 'rgba(31,36,40,0.92)',
  },
  fonts: {
    display: 'Bricolage Grotesque',
    body: 'Instrument Sans',
    mono: 'JetBrains Mono',
  },
  logo: null,
};

export function resolveTheme(theme?: PartialTheme | null): Theme {
  return {
    colors: { ...DEFAULT_THEME.colors, ...(theme?.colors ?? {}) },
    fonts: { ...DEFAULT_THEME.fonts, ...(theme?.fonts ?? {}) },
    logo: theme?.logo ?? null,
  };
}

/** True for a dark `#rgb` / `#rrggbb` color; anything else reads as light. */
export function isDarkColor(color: string): boolean {
  const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(color.trim())?.[1];
  if (!hex) return false;
  const full = hex.length === 3 ? [...hex].map((c) => c + c).join('') : hex;
  const [r, g, b] = [0, 2, 4].map((i) => parseInt(full.slice(i, i + 2), 16));
  return 0.299 * r + 0.587 * g + 0.114 * b < 128;
}
