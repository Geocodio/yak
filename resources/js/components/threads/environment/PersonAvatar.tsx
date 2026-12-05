import { useState } from 'react';
import type { PersonRef } from '@/types/people';

const sizeClasses = { 16: 'h-4 w-4', 20: 'h-5 w-5', 24: 'h-6 w-6' } as const;

export function PersonAvatar({
    name,
    avatarUrl,
    size = 20,
    colour = null,
    initials: givenInitials,
}: {
    name: string;
    avatarUrl?: string | null;
    size?: 16 | 20 | 24;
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
            className={`inline-flex ${sizeClass} shrink-0 items-center justify-center rounded-pill text-[10px] font-medium ${colour === null ? 'bg-app text-body' : 'bg-[var(--person-soft)] text-[var(--person)]'}`}
            data-person-colour={colour ?? undefined}
        >
            {initials}
        </span>
    );
}
