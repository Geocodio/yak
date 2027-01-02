import { Img, staticFile } from 'remotion';
import { FONT_MONO, FONT_SANS, POSTER, tokensFor } from '../../lib/pr/theme';

export type PrPosterProps = {
  theme?: 'light' | 'dark';
  frame: string;
  /** Empty when the length is unknown: the pill then holds the word only. */
  duration: string;
};

export const PrPoster = ({ frame, duration }: PrPosterProps) => (
  <div style={{ width: 840, height: 472, position: 'relative', overflow: 'hidden', borderRadius: 16, background: POSTER.fallback }}>
    <Img src={staticFile(frame)} style={{ position: 'absolute', inset: 0, width: 840, height: 472, objectFit: 'cover' }} />
    <div style={{ position: 'absolute', inset: 0, background: POSTER.scrim }} />
    <div
      style={{
        position: 'absolute',
        left: 364,
        top: 180,
        width: 112,
        height: 112,
        borderRadius: '50%',
        background: tokensFor('light').accent,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
      }}
    >
      <svg viewBox="0 0 24 24" width={52} height={52}>
        <path d="M8 5v14l11-7z" fill={POSTER.play} />
      </svg>
    </div>
    <div
      style={{
        position: 'absolute',
        left: 24,
        bottom: 24,
        background: POSTER.pill,
        color: POSTER.pillInk,
        borderRadius: 10,
        padding: '10px 20px',
        fontFamily: FONT_SANS,
        fontSize: 26,
        fontWeight: 600,
        display: 'flex',
        gap: 14,
        alignItems: 'baseline',
      }}
    >
      <span>Walkthrough</span>
      {duration !== '' && <span style={{ fontFamily: FONT_MONO, fontWeight: 500, color: POSTER.pillMuted }}>{duration}</span>}
    </div>
  </div>
);
