import { Button } from '@geocodio/console-ui';
import { Globe } from 'lucide-react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { joinChipText } from '@/threads/presence/liveWords';
import type { PersonRef } from '@/types/people';

/** "Priya and Jonas are in board.html · Join them": names and a place, never anything a teammate typed. */
export function JoinThemChip({ people, place, onJoin }: { people: PersonRef[]; place: string; onJoin: () => void }) {
    const { names, verb } = joinChipText(people);

    return (
        <div
            className="inline-flex h-[34px] items-center gap-2 rounded-pill border border-hair bg-panel pr-1 pl-1.5 text-[12.5px] whitespace-nowrap text-muted shadow-card"
            role="status"
            data-testid="live-join-chip"
            data-person-colour={people[0].colour ?? undefined}
        >
            <span className="flex items-center">
                {people.slice(0, 3).map((person) => (
                    <span key={person.id} className="-ml-1 flex rounded-pill ring-2 ring-panel first:ml-0" data-person-id={person.id}>
                        <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={20} />
                    </span>
                ))}
            </span>
            <span>
                <b className="font-medium text-body">{names}</b> {verb} in {place}
            </span>
            <span className="h-4 w-px bg-hair" aria-hidden />
            <Button variant="secondary" className="h-[26px] gap-1.5 rounded-pill" onClick={onJoin} data-testid="live-join-chip-button">
                <Globe size={12} aria-hidden />
                Join them
            </Button>
        </div>
    );
}
