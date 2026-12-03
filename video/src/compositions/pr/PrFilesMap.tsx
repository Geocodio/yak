import { barShares, filesMapHeight, formatCount } from '../../lib/pr/layout';
import { FONT_MONO, FONT_SANS, oneLine, tokensFor, type PrTheme } from '../../lib/pr/theme';

export type PrFilesMapProps = {
  theme: PrTheme;
  fileCount: number;
  additions: number;
  deletions: number;
  kinds: { label: string; files: number; additions: number; lines: number }[];
};

export const filesMapMetadata = ({ props }: { props: PrFilesMapProps }) => ({ height: filesMapHeight(props.kinds.length) });

export const PrFilesMap = ({ theme, fileCount, additions, deletions, kinds }: PrFilesMapProps) => {
  const t = tokensFor(theme);
  const shares = barShares(kinds.map((kind) => (kind.files > 0 ? Math.max(kind.lines, 1) : 0)), 0.02);
  const colour = (index: number) => t.steel[Math.min(index, t.steel.length - 1)];
  const outline = (index: number) => (index >= 4 ? `inset 0 0 0 2px ${t.steelOutline}` : undefined);

  return (
    <div
      style={{
        width: 840,
        height: filesMapHeight(kinds.length),
        boxSizing: 'border-box',
        padding: '28px 36px',
        background: t.panel,
        border: `2px solid ${t.border}`,
        borderRadius: 16,
        display: 'flex',
        flexDirection: 'column',
        gap: 26,
        fontFamily: FONT_SANS,
        color: t.text,
      }}
    >
      <div style={{ display: 'flex', alignItems: 'baseline', justifyContent: 'space-between' }}>
        <div style={{ fontSize: 30, fontWeight: 700, lineHeight: 1.2 }}>
          {formatCount(fileCount)} {fileCount === 1 ? 'file' : 'files'} changed
        </div>
        <div style={{ display: 'flex', gap: 20, fontFamily: FONT_MONO, fontSize: 28, fontWeight: 600 }}>
          <span style={{ color: t.added }}>+{formatCount(additions)}</span>
          <span style={{ color: t.removed }}>−{formatCount(deletions)}</span>
        </div>
      </div>
      <div style={{ display: 'flex', gap: 3, height: 36, borderRadius: 8, overflow: 'hidden' }}>
        {kinds.map((kind, index) => (
          <div
            key={kind.label}
            style={{ flex: `${shares[index]} 1 0`, minWidth: 12, background: colour(index), borderRadius: 3, boxShadow: outline(index) }}
          />
        ))}
      </div>
      <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, minmax(0, 1fr))', columnGap: 24, rowGap: 14 }}>
        {kinds.map((kind, index) => (
          <div key={kind.label} style={{ display: 'flex', gap: 12, alignItems: 'flex-start', minWidth: 0 }}>
            <div style={{ width: 20, height: 20, borderRadius: 5, background: colour(index), marginTop: 6, flex: 'none', boxShadow: outline(index) }} />
            <div style={{ minWidth: 0 }}>
              <div style={{ fontSize: 24, fontWeight: 600, lineHeight: 1.3, ...oneLine }}>{kind.label}</div>
              <div style={{ fontSize: 24, fontWeight: 500, lineHeight: 1.3, color: t.muted, ...oneLine }}>
                {kind.files} {kind.files === 1 ? 'file' : 'files'}, +{formatCount(kind.additions)}
              </div>
            </div>
          </div>
        ))}
      </div>
    </div>
  );
};
