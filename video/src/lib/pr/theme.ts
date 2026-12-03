import { loadFont as loadMono } from '@remotion/google-fonts/IBMPlexMono';
import { loadFont as loadSans } from '@remotion/google-fonts/IBMPlexSans';

export type PrTheme = 'light' | 'dark';

export type PrTokens = {
  panel: string;
  border: string;
  hairline: string;
  text: string;
  muted: string;
  accent: string;
  accentInk: string;
  avatar: string;
  avatarInk: string;
  added: string;
  removed: string;
  noArea: string;
  steel: string[];
  steelOutline: string;
};

export const TOKENS: Record<PrTheme, PrTokens> = {
  light: {
    panel: '#ffffff',
    border: '#e0e1e6',
    hairline: '#ebecef',
    text: '#282a30',
    muted: '#62666d',
    accent: '#b45c35',
    accentInk: '#fffffe',
    avatar: '#4a6580',
    avatarInk: '#fffffe',
    added: '#3e8e38',
    removed: '#b3261e',
    noArea: '#c5c8cf',
    steel: ['#2f4257', '#4a6580', '#7f9cb4', '#b3c5d4', '#dbe4ec', '#eaf0f5', '#f3f6f9'],
    steelOutline: '#b3c5d4',
  },
  dark: {
    panel: '#171819',
    border: '#303137',
    hairline: '#232428',
    text: '#e6e7ea',
    muted: '#9499a1',
    accent: '#d58f71',
    accentInk: '#101014',
    avatar: '#b3c5d4',
    avatarInk: '#101014',
    added: '#6fbe68',
    removed: '#ff8086',
    noArea: '#4a4c52',
    steel: ['#dbe4ec', '#b3c5d4', '#7f9cb4', '#4a6580', '#35485c', '#2a3a4b', '#223040'],
    steelOutline: '#4a6580',
  },
};

/** Colours of the video poster overlay; the poster has no dark variant. */
export const POSTER = {
  fallback: '#eef0f2',
  scrim: 'rgba(27, 28, 31, 0.3)',
  play: '#ffffff',
  pill: '#1b1c1f',
  pillInk: '#ffffff',
  pillMuted: '#c5c8cf',
};

/** Risk fills are the same in both themes. */
export const RISK_FILL: Record<string, string> = {
  critical: '#c0262d',
  high: '#eb6834',
  unknown: '#4a3aa7',
  medium: '#2572cc',
  low: '#1a9e8f',
};

/** Text on a risk fill: white on the dark fills, near black on the light ones. */
export const RISK_INK: Record<string, string> = {
  critical: '#ffffff',
  high: '#1b1c1f',
  unknown: '#ffffff',
  medium: '#ffffff',
  low: '#1b1c1f',
};

const sans = loadSans('normal', { weights: ['400', '500', '600', '700'], subsets: ['latin'] });
const mono = loadMono('normal', { weights: ['500', '600'], subsets: ['latin'] });

export const FONT_SANS = `"${sans.fontFamily}", system-ui, sans-serif`;
export const FONT_MONO = `"${mono.fontFamily}", ui-monospace, monospace`;

export function tokensFor(theme: PrTheme): PrTokens {
  return TOKENS[theme] ?? TOKENS.light;
}

export const oneLine = {
  whiteSpace: 'nowrap',
  overflow: 'hidden',
  textOverflow: 'ellipsis',
} as const;
