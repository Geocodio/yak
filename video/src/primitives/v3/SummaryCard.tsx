import React from 'react';
import { AbsoluteFill, Easing, interpolate, useCurrentFrame } from 'remotion';
import { isDarkColor } from '../../lib/v3/theme';
import type { Script, Theme } from '../../lib/v3/types';
import { ThemeLogo } from './ThemeLogo';
import type { ResolvedFonts } from './useThemeFonts';

export type SummaryCardProps = {
  script: Script;
  theme: Theme;
  fonts: ResolvedFonts;
  /** Frames between one bullet checking off and the next. */
  bulletStaggerFrames: number;
};

function pullRequest(script: Script): { repo: string; pr: number } | null {
  const repo = script.task?.repo ?? null;
  const pr = script.task?.pr ?? null;
  return repo && typeof pr === 'number' ? { repo, pr } : null;
}

/** `Not shown: the email.` → ['Not shown', 'the email.']; a line without the prefix stays whole. */
function splitOutro(outro: string): [string | null, string] {
  const match = /^(Not shown):\s*(.*)$/s.exec(outro.trim());
  return match ? [match[1], match[2]] : [null, outro];
}

const clamp = { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' } as const;
const ease = Easing.out(Easing.cubic);
/** Title, panel and chip share one centred column, text aligned to its left edge. */
const COLUMN = 1000;

/** Lucide-style stroke icon on a 24 px grid. */
const Icon: React.FC<{ size: number; color: string; children: React.ReactNode; strokeWidth?: number }> = ({
  size,
  color,
  children,
  strokeWidth = 2,
}) => (
  <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke={color} strokeWidth={strokeWidth} strokeLinecap="round" strokeLinejoin="round">
    {children}
  </svg>
);

/** A tinted disc whose check draws itself as `progress` goes 0 → 1. */
const Check: React.FC<{ progress: number; color: string; size: number }> = ({ progress, color, size }) => (
  <svg width={size} height={size} viewBox="0 0 24 24" fill="none" style={{ flex: '0 0 auto' }}>
    <circle cx="12" cy="12" r="11" fill={`color-mix(in srgb, ${color} ${Math.round(16 * progress)}%, transparent)`} />
    <circle cx="12" cy="12" r="10.25" stroke={color} strokeWidth="1.5" opacity={0.35 + 0.65 * progress} />
    <path
      d="m7.5 12.4 3 3 6-6.4"
      stroke={color}
      strokeWidth="2.2"
      strokeLinecap="round"
      strokeLinejoin="round"
      pathLength={1}
      strokeDasharray={1}
      strokeDashoffset={1 - progress}
    />
  </svg>
);

/**
 * Closing recap in the shape of a Yak card: the change's title, then one
 * panel with a "What changed" header, a hairline row per bullet that checks
 * off in turn, the `Not shown` line as its footer, and the pull request chip.
 */
export const SummaryCard: React.FC<SummaryCardProps> = ({ script, theme, fonts, bulletStaggerFrames }) => {
  const frame = useCurrentFrame();
  const { colors } = theme;
  const pull = pullRequest(script);
  const [outroLabel, outroText] = script.outro ? splitOutro(script.outro) : [null, ''];

  // A raised panel: near white on a light theme, a step lighter than the page on a dark one.
  const panel = `color-mix(in srgb, ${colors.background} ${isDarkColor(colors.background) ? 88 : 30}%, white)`;
  const hair = `color-mix(in srgb, ${colors.ink} 11%, transparent)`;
  const enter = interpolate(frame, [0, 12], [0, 1], { ...clamp, easing: ease });
  const count = script.summary.length;

  return (
    <AbsoluteFill style={{ background: colors.background, fontFamily: fonts.body, color: colors.ink }}>
      {theme.logo ? (
        <div style={{ position: 'absolute', top: 56, right: 64 }}>
          <ThemeLogo theme={theme} height={36} />
        </div>
      ) : null}
      <div
        style={{
          position: 'absolute',
          inset: 0,
          display: 'flex',
          flexDirection: 'column',
          justifyContent: 'center',
          alignItems: 'center',
          opacity: enter,
          transform: `translateY(${(1 - enter) * 12}px)`,
        }}
      >
        <div
          style={{
            fontFamily: fonts.display,
            fontWeight: 650,
            fontSize: 50,
            lineHeight: 1.08,
            letterSpacing: -1.4,
            width: COLUMN,
            textWrap: 'balance',
          }}
        >
          {script.title}
        </div>

        <div
          style={{
            marginTop: 36,
            width: COLUMN,
            background: panel,
            border: `1.5px solid ${hair}`,
            borderRadius: 20,
            overflow: 'hidden',
            boxShadow: `0 24px 48px -32px color-mix(in srgb, ${colors.ink} 45%, transparent)`,
          }}
        >
          <div style={{ display: 'flex', alignItems: 'center', gap: 12, padding: '18px 28px', borderBottom: `1.5px solid ${hair}` }}>
            <Icon size={22} color={colors.muted}>
              <path d="M13 5h8M13 12h8M13 19h8" />
              <path d="m3 17 2 2 4-4" />
              <path d="m3 7 2 2 4-4" />
            </Icon>
            <span style={{ fontSize: 22, fontWeight: 600 }}>What changed</span>
            <span style={{ fontSize: 22, color: colors.muted }}>{count === 1 ? '1 change' : `${count} changes`}</span>
          </div>

          {script.summary.map((bullet, index) => {
            const at = 8 + index * bulletStaggerFrames;
            const check = interpolate(frame, [at, at + 10], [0, 1], { ...clamp, easing: ease });
            return (
              <div
                key={bullet}
                style={{
                  display: 'flex',
                  alignItems: 'center',
                  gap: 18,
                  padding: '17px 28px',
                  borderTop: index === 0 ? 'none' : `1.5px solid ${hair}`,
                  fontSize: 28,
                  lineHeight: 1.3,
                }}
              >
                <Check progress={check} color={colors.done} size={30} />
                <span style={{ opacity: 0.55 + 0.45 * check }}>{bullet}</span>
              </div>
            );
          })}

          {script.outro ? (
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 14,
                padding: '16px 28px',
                borderTop: `1.5px solid ${hair}`,
                background: `color-mix(in srgb, ${colors.ink} 3%, transparent)`,
                fontSize: 22,
                lineHeight: 1.4,
                color: colors.muted,
              }}
            >
              <Icon size={22} color={colors.muted}>
                <path d="M10.7 5.1A10.8 10.8 0 0 1 22 12a11 11 0 0 1-1.7 2.6" />
                <path d="M14.1 14.2a3 3 0 0 1-4.3-4.3" />
                <path d="M17.5 17.5A10.8 10.8 0 0 1 2 12a11 11 0 0 1 4.4-5.1" />
                <path d="m2 2 20 20" />
              </Icon>
              <span>
                {outroLabel ? <span style={{ fontWeight: 600, color: colors.ink }}>{outroLabel}: </span> : null}
                {outroText}
              </span>
            </div>
          ) : null}
        </div>

        {pull ? (
          <div style={{ width: COLUMN, marginTop: 24, display: 'flex' }}>
            <div
              style={{
                display: 'flex',
                alignItems: 'center',
                gap: 10,
                padding: '9px 16px 9px 13px',
                borderRadius: 999,
                border: `1.5px solid ${hair}`,
                background: panel,
                fontFamily: fonts.mono,
                fontSize: 19,
              }}
            >
              <Icon size={20} color={colors.ink} strokeWidth={1.8}>
                <path d="M9 19c-4.3 1.4-4.3-2.5-6-3m12 5v-3.5c0-1 .1-1.4-.5-2 2.8-.3 5.5-1.4 5.5-6a4.6 4.6 0 0 0-1.3-3.2 4.2 4.2 0 0 0-.1-3.2s-1.1-.3-3.5 1.3a12.3 12.3 0 0 0-6.2 0C6.5 2.8 5.4 3.1 5.4 3.1a4.2 4.2 0 0 0-.1 3.2A4.6 4.6 0 0 0 4 9.5c0 4.6 2.7 5.7 5.5 6-.6.6-.6 1.2-.5 2V21" />
              </Icon>
              <span>{pull.repo}</span>
              <span style={{ color: colors.muted }}>#{pull.pr}</span>
            </div>
          </div>
        ) : null}
      </div>
    </AbsoluteFill>
  );
};
