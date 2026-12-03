import { FONT_MONO, FONT_SANS, RISK_FILL, oneLine, tokensFor, type PrTheme } from '../../lib/pr/theme';

export type ReviewSeverity = 'blocks' | 'should_fix' | 'nit' | 'question';

export type PrVerdictCardProps = {
  theme: PrTheme;
  verdict: 'blocks' | 'should_fix' | 'clean';
  headline: string;
  commit: string;
  counts: { kind: ReviewSeverity; label: string }[];
  details: { label: string; value: string }[];
};

export const SEVERITY_FILL: Record<ReviewSeverity, string | null> = {
  blocks: RISK_FILL.critical,
  should_fix: RISK_FILL.high,
  nit: null,
  question: RISK_FILL.unknown,
};

const VERDICT_FILL = { blocks: RISK_FILL.critical, should_fix: RISK_FILL.high, clean: RISK_FILL.low } as const;
const VERDICT_INK = { blocks: '#ffffff', should_fix: '#1b1c1f', clean: '#1b1c1f' } as const;
const VERDICT_ICON = {
  blocks: ['M18 6 6 18', 'm6 6 12 12'],
  should_fix: ['M12 7v6', 'M12 17h.01'],
  clean: ['M20 6 9 17l-5-5'],
} as const;

/** 60 for borders and padding, a 48px header, then 46 for the counts line, and 27 for the divider plus 40 per detail line. */
export function verdictCardHeight(counts: number, details: number): number {
  return 4 + 60 + 48 + (counts > 0 ? 18 + 32 : 0) + (details > 0 ? 45 + 40 * details - 8 : 0);
}

export const verdictCardMetadata = ({ props }: { props: PrVerdictCardProps }) => ({
  height: verdictCardHeight(props.counts.length, props.details.length),
});

export const PrVerdictCard = ({ theme, verdict, headline, commit, counts, details }: PrVerdictCardProps) => {
  const t = tokensFor(theme);

  return (
    <div
      style={{
        width: 840,
        height: verdictCardHeight(counts.length, details.length),
        boxSizing: 'border-box',
        padding: '30px 36px',
        background: t.panel,
        border: `2px solid ${t.border}`,
        borderRadius: 16,
        display: 'flex',
        flexDirection: 'column',
        fontFamily: FONT_SANS,
        color: t.text,
      }}
    >
      <div style={{ display: 'flex', alignItems: 'center', gap: 16, height: 48, flex: 'none' }}>
        <div style={{ width: 48, height: 48, borderRadius: '50%', background: VERDICT_FILL[verdict], color: VERDICT_INK[verdict], display: 'flex', alignItems: 'center', justifyContent: 'center', flex: 'none' }}>
          <svg viewBox="0 0 24 24" width={28} height={28} fill="none" stroke="currentColor" strokeWidth={3} strokeLinecap="round" strokeLinejoin="round">
            {VERDICT_ICON[verdict].map((d) => (
              <path key={d} d={d} />
            ))}
          </svg>
        </div>
        <div style={{ flex: 1, minWidth: 0, fontSize: 30, fontWeight: 700, lineHeight: 1.2, ...oneLine }}>{headline}</div>
        <div style={{ fontFamily: FONT_MONO, fontSize: 24, fontWeight: 500, color: t.muted, flex: 'none' }}>{commit}</div>
      </div>
      {counts.length > 0 && (
        <div style={{ display: 'flex', columnGap: 28, height: 32, marginTop: 18, alignItems: 'center', fontSize: 24, fontWeight: 500, whiteSpace: 'nowrap', flex: 'none' }}>
          {counts.map((count) => (
            <div key={count.kind} style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
              <div style={{ width: 20, height: 20, borderRadius: 5, background: SEVERITY_FILL[count.kind] ?? t.noArea, flex: 'none' }} />
              <span>{count.label}</span>
            </div>
          ))}
        </div>
      )}
      {details.length > 0 && <div style={{ height: 2, background: t.hairline, margin: '22px 0 21px', flex: 'none' }} />}
      <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
        {details.map((detail) => (
          <div key={detail.label} style={{ display: 'flex', alignItems: 'center', height: 32, fontSize: 24, fontWeight: 500, lineHeight: 1.3 }}>
            <div style={{ width: 150, color: t.muted, flex: 'none' }}>{detail.label}</div>
            <div style={{ flex: 1, minWidth: 0, ...oneLine }}>{detail.value}</div>
          </div>
        ))}
      </div>
    </div>
  );
};
