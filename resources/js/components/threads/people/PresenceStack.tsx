import { Tooltip } from '@geocodio/console-ui';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { stackOf } from '@/threads/presence/people';
import type { PersonRef } from '@/types/people';

type Props = {
    members: PersonRef[];
    myId: number | null;
    /** `header` shows 24 px faces with a "here" dot; `row` shows overlapping 18 px faces for the sidebar. */
    variant: 'header' | 'row';
    testId: string;
};

/** Me first, then the others in join order, at most four faces and a `+N` pill. Renders nothing while nobody else is here. */
export function PresenceStack({ members, myId, variant, testId }: Props) {
    const { shown, hidden } = stackOf(members, myId);

    if (shown.length === 0) {
        return null;
    }

    const isHeader = variant === 'header';

    return (
        <span
            className={isHeader ? 'flex shrink-0 items-center gap-[5px]' : 'flex shrink-0 items-center pl-[10px]'}
            data-testid={testId}
            role="group"
            aria-label={`People here: ${shown.map((person) => person.name).join(', ')}`}
        >
            {shown.map((person) => {
                const face = (
                    <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={isHeader ? 24 : 18} />
                );

                return isHeader ? (
                    <Tooltip key={person.id} label={person.id === myId ? `${person.name} (you)` : person.name}>
                        <span className="presence-enter relative flex shrink-0" data-person-id={person.id}>
                            {face}
                            <span className="absolute -right-0.5 -bottom-0.5 size-[9px] rounded-pill bg-ok ring-2 ring-app" aria-hidden />
                        </span>
                    </Tooltip>
                ) : (
                    <span key={person.id} className="presence-enter-row -ml-[10px] flex shrink-0 rounded-pill bg-brand-soft p-[3px]" data-person-id={person.id}>
                        {face}
                    </span>
                );
            })}
            {hidden > 0 && (
                <span className={`inline-flex h-6 shrink-0 items-center rounded-pill bg-panel-2 px-2 text-[11px] font-medium text-muted ${isHeader ? '' : '-ml-[4px]'}`} data-testid="thread-presence-more">
                    +{hidden}
                </span>
            )}
        </span>
    );
}
