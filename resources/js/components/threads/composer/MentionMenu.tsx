import { cn } from '@geocodio/console-ui';
import { useEffect, useRef } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { PersonRef } from '@/types/people';

export const MENTION_MENU_ID = 'thread-mention-menu';

export const mentionOptionId = (person: PersonRef) => `thread-mention-option-${person.id}`;

/** Teammates the comment box offers once the caret sits in an `@query`; the textarea keeps focus and drives it as a combobox. */
export function MentionMenu({ people, activeId, onPick, failed = false }: { people: PersonRef[]; activeId: number | null; onPick: (person: PersonRef) => void; failed?: boolean }) {
    const activeRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        activeRef.current?.scrollIntoView({ block: 'nearest' });
    }, [activeId]);

    const base = 'absolute inset-x-0 bottom-full z-20 mb-2 max-h-72 overflow-y-auto rounded-card border border-hair bg-panel p-1.5 shadow-card';

    if (failed || people.length === 0) {
        return (
            <div className={cn(base, 'px-3 py-3 text-[13px] text-muted')} data-testid="mention-menu-empty" role="status">
                {failed ? 'Could not load people.' : 'No one by that name can see this thread.'}
            </div>
        );
    }

    return (
        <div id={MENTION_MENU_ID} role="listbox" aria-label="People" className={base} data-testid="mention-menu">
            {people.map((person) => {
                const isActive = person.id === activeId;

                return (
                    <div
                        key={person.id}
                        id={mentionOptionId(person)}
                        ref={isActive ? activeRef : undefined}
                        role="option"
                        aria-selected={isActive}
                        // The textarea must keep focus, so the press is not allowed to move it.
                        onMouseDown={(event) => event.preventDefault()}
                        onClick={() => onPick(person)}
                        className={cn('flex cursor-pointer items-center gap-2.5 rounded-[7px] px-2.5 py-2 text-[13px] text-body max-sm:min-h-11', isActive && 'bg-panel-2')}
                        data-testid={`mention-option-${person.id}`}
                    >
                        <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={20} />
                        {person.name}
                    </div>
                );
            })}
        </div>
    );
}
