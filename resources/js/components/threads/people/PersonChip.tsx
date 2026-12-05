import { Badge } from '@geocodio/console-ui';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { PersonRef } from '@/types/people';

export function PersonChip({ person, label }: { person: PersonRef; label: 'for' | 'steered by' | 'asked by' | 'stopped by' }) {
    return (
        <Badge tone="neutral" className="inline-flex items-center gap-1.5" data-testid="person-chip" data-person-colour={person.colour ?? undefined}>
            <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={16} colour={person.colour} initials={person.initials} />
            <span>
                {label} <span className="font-medium">{person.firstName}</span>
            </span>
        </Badge>
    );
}
