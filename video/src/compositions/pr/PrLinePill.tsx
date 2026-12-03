import { linePillWidth } from '../../lib/pr/layout';
import { FONT_MONO, tokensFor, type PrTheme } from '../../lib/pr/theme';
import { SEVERITY_FILL, type ReviewSeverity } from './PrVerdictCard';

export type PrLinePillProps = { theme: PrTheme; kind: ReviewSeverity; label: string };

const INK: Record<ReviewSeverity, string | null> = { blocks: '#ffffff', should_fix: '#1b1c1f', nit: null, question: '#ffffff' };

export const linePillMetadata = ({ props }: { props: PrLinePillProps }) => ({ width: linePillWidth(props.label) });

export const PrLinePill = ({ theme, kind, label }: PrLinePillProps) => {
  // One image serves both themes, so the nit pill is always the light neutral fill with dark ink.
  const t = tokensFor(kind === 'nit' ? 'light' : theme);
  return (
    <div style={{ width: linePillWidth(label), height: 40, borderRadius: 9, background: SEVERITY_FILL[kind] ?? t.noArea, color: INK[kind] ?? t.text, fontFamily: FONT_MONO, fontSize: 24, fontWeight: 600, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
      {label}
    </div>
  );
};
