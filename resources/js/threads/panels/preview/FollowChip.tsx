import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { followingLabel } from '@/threads/presence/liveWords';
import type { PersonRef } from '@/types/people';

/** "Following Jonas · same page" with a Stop button; shown while the dock follows a teammate. */
export function FollowChip({ person, onStop }: { person: PersonRef; onStop: () => void }) {
    const label = followingLabel(person);
    const [before, after] = label.split(person.firstName);

    return (
        <span className="inline-flex h-7 items-center gap-1.5 rounded-pill bg-panel pr-1 pl-1 text-[12px] whitespace-nowrap text-muted shadow-[0_0_0_1px_var(--person)]" role="status" data-testid="live-follow-chip" data-person-colour={person.colour ?? undefined} data-person-id={person.id}>
            <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={18} />
            <span>
                {before}
                <b className="font-medium text-body">{person.firstName}</b>
                {after}
            </span>
            <button type="button" onClick={onStop} className="h-5 cursor-pointer rounded-pill bg-panel-2 px-2 text-[11.5px] font-medium text-body hover:bg-hair" data-testid="live-follow-stop">
                Stop
            </button>
        </span>
    );
}
