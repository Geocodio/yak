import { Img, staticFile } from 'remotion';
import { FONT_SANS, oneLine, tokensFor, type PrTheme } from '../../lib/pr/theme';

export type PrHeaderCardProps = {
  theme: PrTheme;
  title: string;
  subtitle: string;
  avatarUrl: string | null;
  initials: string | null;
  icon: 'person' | 'alert' | 'test' | 'ci' | 'preview';
  mascot: string;
};

const HEADER_ICON_PATHS: Record<Exclude<PrHeaderCardProps['icon'], 'person'>, string[]> = {
  alert: ['m21.73 18-8-14a2 2 0 0 0-3.48 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3', 'M12 9v4', 'M12 17h.01'],
  test: [
    'M10 2v7.527a2 2 0 0 1-.211.896L4.72 20.55a1 1 0 0 0 .9 1.45h12.76a1 1 0 0 0 .9-1.45l-5.069-10.127A2 2 0 0 1 14 9.527V2',
    'M8.5 2h7',
    'M7 16h10',
  ],
  ci: ['M12 2a10 10 0 1 0 0 20 10 10 0 0 0 0-20z', 'm15 9-6 6', 'm9 9 6 6'],
  preview: ['M4 3h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z', 'M8 21h8', 'M12 17v4'],
};

/** The avatar, initials or icon badge both header images start with, at the size each design needs. */
export const HeaderBadge = ({
  theme,
  icon,
  avatarUrl,
  initials,
  size,
  fontSize,
  iconSize,
  iconRadius,
}: Pick<PrHeaderCardProps, 'theme' | 'icon' | 'avatarUrl' | 'initials'> & { size: number; fontSize: number; iconSize: number; iconRadius: number }) => {
  const t = tokensFor(theme);
  return (
    <div
      style={{
        width: size,
        height: size,
        background: t.avatar,
        color: t.avatarInk,
        fontSize,
        fontWeight: 600,
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        flex: 'none',
        overflow: 'hidden',
        borderRadius: icon === 'person' ? '50%' : iconRadius,
      }}
    >
      {icon === 'person' ? (
        avatarUrl ? (
          <Img src={avatarUrl} style={{ width: size, height: size, objectFit: 'cover' }} />
        ) : (
          initials
        )
      ) : (
        <svg viewBox="0 0 24 24" width={iconSize} height={iconSize} fill="none" stroke="currentColor" strokeWidth={2} strokeLinecap="round" strokeLinejoin="round">
          {HEADER_ICON_PATHS[icon].map((d) => (
            <path key={d} d={d} />
          ))}
        </svg>
      )}
    </div>
  );
};

export const PrHeaderCard = ({ theme, title, subtitle, avatarUrl, initials, icon, mascot }: PrHeaderCardProps) => {
  const t = tokensFor(theme);
  return (
    <div
      style={{
        width: 840,
        height: 168,
        boxSizing: 'border-box',
        padding: '0 28px',
        background: t.panel,
        border: `2px solid ${t.border}`,
        borderRadius: 16,
        display: 'flex',
        alignItems: 'center',
        gap: 18,
        overflow: 'hidden',
        fontFamily: FONT_SANS,
        color: t.text,
      }}
    >
      <HeaderBadge theme={theme} icon={icon} avatarUrl={avatarUrl} initials={initials} size={72} fontSize={27} iconSize={38} iconRadius={18} />
      <div style={{ flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column', gap: 4 }}>
        <div style={{ fontSize: 36, fontWeight: 700, lineHeight: 1.15, ...oneLine }}>{title}</div>
        <div style={{ fontSize: 24, fontWeight: 500, lineHeight: 1.25, color: t.muted, ...oneLine }}>{subtitle}</div>
      </div>
      <Img src={staticFile(mascot)} style={{ height: 120, width: 113, alignSelf: 'flex-end', marginBottom: 8, flex: 'none' }} />
      <div
        style={{
          background: t.accent,
          color: t.accentInk,
          fontSize: 24,
          fontWeight: 600,
          padding: '14px 24px',
          borderRadius: 10,
          flex: 'none',
          whiteSpace: 'nowrap',
        }}
      >
        Open thread
      </div>
    </div>
  );
};
