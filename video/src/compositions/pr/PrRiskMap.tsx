import { barShares, baseName, formatCount, legendLineCount, riskHeadline, riskMapHeight } from '../../lib/pr/layout';
import { FONT_MONO, FONT_SANS, RISK_FILL, RISK_INK, oneLine, tokensFor, type PrTheme } from '../../lib/pr/theme';

export type PrRiskMapProps = {
  theme: PrTheme;
  level: string;
  attentionFiles: number;
  fileCount: number;
  levels: { level: string; files: number; lines: number }[];
  areas: { name: string; level: string; additions: number; deletions: number; files: string[] }[];
  moreAreas: number;
};

const legendLabel = (entry: { level: string; files: number }) =>
  entry.level === 'none' ? `${entry.files} in no area` : `${entry.files} ${entry.level}`;

export function riskMapHeightFor(props: Pick<PrRiskMapProps, 'areas' | 'moreAreas' | 'levels'>): number {
  const labels = props.levels.filter((entry) => entry.files > 0).map(legendLabel);
  return riskMapHeight(props.areas.length, props.moreAreas > 0, legendLineCount(labels));
}

export const riskMapMetadata = ({ props }: { props: PrRiskMapProps }) => ({ height: riskMapHeightFor(props) });

const capitalize = (value: string) => value.charAt(0).toUpperCase() + value.slice(1);

export const PrRiskMap = (props: PrRiskMapProps) => {
  const { theme, level, attentionFiles, fileCount, levels, areas, moreAreas } = props;
  const t = tokensFor(theme);
  const fill = (key: string) => (key === 'none' ? t.noArea : RISK_FILL[key] ?? t.noArea);
  const shown = levels.filter((entry) => entry.files > 0);
  const shares = barShares(shown.map((entry) => Math.max(entry.lines, 1)), 0.05);
  const mono = { fontFamily: FONT_MONO, fontSize: 24, fontWeight: 500, color: t.muted } as const;

  return (
    <div
      style={{
        width: 840,
        height: riskMapHeightFor(props),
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
      <div style={{ display: 'flex', alignItems: 'center', gap: 16, marginBottom: 20 }}>
        <div
          style={{
            background: fill(level),
            color: RISK_INK[level] ?? '#ffffff',
            fontSize: 26,
            fontWeight: 700,
            lineHeight: 1.2,
            padding: '6px 16px',
            borderRadius: 8,
            flex: 'none',
            whiteSpace: 'nowrap',
          }}
        >
          {capitalize(level)} risk
        </div>
        <div style={{ fontSize: 28, fontWeight: 600, lineHeight: 1.2, minWidth: 0, ...oneLine }}>
          {riskHeadline(attentionFiles, fileCount)}
        </div>
      </div>
      <div style={{ display: 'flex', gap: 3, height: 36, marginBottom: 14 }}>
        {shown.map((entry, index) => (
          <div
            key={entry.level}
            style={{
              flex: `${shares[index]} 1 0`,
              minWidth: 0,
              background: fill(entry.level),
              borderRadius: `${index === 0 ? 8 : 3}px ${index === shown.length - 1 ? 8 : 3}px ${index === shown.length - 1 ? 8 : 3}px ${index === 0 ? 8 : 3}px`,
            }}
          />
        ))}
      </div>
      <div style={{ display: 'flex', columnGap: 28, rowGap: 6, flexWrap: 'wrap', fontSize: 24, fontWeight: 500, lineHeight: 1.3, whiteSpace: 'nowrap' }}>
        {shown.map((entry) => (
          <div key={entry.level} style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <div style={{ width: 20, height: 20, borderRadius: 5, background: fill(entry.level), flex: 'none' }} />
            <span>{legendLabel(entry)}</span>
          </div>
        ))}
      </div>
      {areas.length + moreAreas > 0 && <div style={{ height: 2, background: t.hairline, margin: '22px 0', flex: 'none' }} />}
      <div style={{ display: 'flex', flexDirection: 'column', gap: 18 }}>
        {areas.map((area) => (
          <div key={area.name} style={{ display: 'flex', flexDirection: 'column', gap: 6 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 14 }}>
              <div style={{ width: 18, height: 18, borderRadius: '50%', background: fill(area.level), flex: 'none' }} />
              <div style={{ flex: 1, minWidth: 0, fontSize: 26, fontWeight: 700, lineHeight: 1.3, ...oneLine }}>{area.name}</div>
              <div style={{ ...mono, flex: 'none', whiteSpace: 'nowrap' }}>
                +{formatCount(area.additions)} −{formatCount(area.deletions)}
              </div>
            </div>
            <div style={{ ...mono, paddingLeft: 32, lineHeight: 1.3, ...oneLine }}>
              {area.files.map(baseName).join(', ')}
            </div>
          </div>
        ))}
        {moreAreas > 0 && (
          <div style={{ fontSize: 24, fontWeight: 500, lineHeight: 1.3, color: t.muted, whiteSpace: 'nowrap' }}>
            and {moreAreas} more {moreAreas === 1 ? 'area' : 'areas'}
          </div>
        )}
      </div>
    </div>
  );
};
