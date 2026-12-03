import { Img, staticFile } from 'remotion';
import { FONT_SANS, oneLine, tokensFor } from '../../lib/pr/theme';
import { HeaderBadge, type PrHeaderCardProps } from './PrHeaderCard';

/** The header as one slim line for wide screens; `PrHeaderCard` is the same content for narrow ones. */
export const PrHeaderBanner = ({ theme, title, subtitle, avatarUrl, initials, icon, mascot }: PrHeaderCardProps) => {
  const t = tokensFor(theme);
  return (
    <div
      style={{
        width: 974,
        height: 68,
        boxSizing: 'border-box',
        padding: '0 14px 0 16px',
        background: t.panel,
        border: `1px solid ${t.border}`,
        borderRadius: 10,
        display: 'flex',
        alignItems: 'center',
        gap: 12,
        overflow: 'hidden',
        fontFamily: FONT_SANS,
        color: t.text,
      }}
    >
      <HeaderBadge theme={theme} icon={icon} avatarUrl={avatarUrl} initials={initials} size={40} fontSize={15} iconSize={22} iconRadius={10} />
      <div style={{ flex: 1, minWidth: 0, fontSize: 17, lineHeight: 1.3, ...oneLine }}>
        <span style={{ fontWeight: 700 }}>{title}</span>
        <span style={{ fontWeight: 500, color: t.muted }}> {subtitle}</span>
      </div>
      <Img src={staticFile(mascot)} style={{ height: 58, width: 55, alignSelf: 'flex-end', marginBottom: 2, flex: 'none' }} />
      <div style={{ background: t.accent, color: t.accentInk, fontSize: 15, fontWeight: 600, padding: '8px 16px', borderRadius: 8, flex: 'none', whiteSpace: 'nowrap' }}>
        Open thread
      </div>
    </div>
  );
};
