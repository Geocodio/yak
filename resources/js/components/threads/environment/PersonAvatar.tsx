import { useState } from 'react';
import type { PersonRef } from '@/types/people';

const sizeClasses = { 16: 'h-4 w-4', 18: 'h-[18px] w-[18px]', 20: 'h-5 w-5', 24: 'h-6 w-6' } as const;
const initialsClasses = { 16: 'text-[10px]', 18: 'text-[9px]', 20: 'text-[10px]', 24: 'text-[11px]' } as const;

export function PersonAvatar({
    name,
    avatarUrl,
    size = 20,
    colour = null,
    initials: givenInitials,
}: {
    name: string;
    avatarUrl?: string | null;
    size?: 16 | 18 | 20 | 24;
    colour?: PersonRef['colour'];
    /** Shown in place of the initials computed from `name`. */
    initials?: string;
}) {
    const [failedUrl, setFailedUrl] = useState<string | null>(null);
    const initials = givenInitials ?? name
        .split(/\s+/)
        .filter((part) => part !== '')
        .slice(0, 2)
        .map((part) => part[0].toUpperCase())
        .join('');
    const sizeClass = sizeClasses[size];
    const colourProps =
        colour === null
            ? {}
            : { 'data-person-colour': colour, style: { boxShadow: '0 0 0 1.5px var(--person)' } };

    if (avatarUrl && avatarUrl !== failedUrl) {
        return <img src={avatarUrl} alt="" referrerPolicy="no-referrer" onError={() => setFailedUrl(avatarUrl)} className={`${sizeClass} shrink-0 rounded-pill object-cover`} {...colourProps} />;
    }

    return (
        <span
            aria-hidden
            className={`inline-flex ${sizeClass} shrink-0 items-center justify-center rounded-pill ${initialsClasses[size]} font-medium ${colour === null ? 'bg-panel-2 text-body ring-1 ring-hair' : 'bg-[var(--person-soft)] text-[var(--person)]'}`}
            style={colour === null ? undefined : { boxShadow: '0 0 0 1.5px var(--person)' }}
            data-person-colour={colour ?? undefined}
        >
            {initials}
        </span>
    );
}
