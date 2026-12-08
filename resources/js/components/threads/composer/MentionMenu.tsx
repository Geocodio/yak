import { cn } from '@geocodio/console-ui';
import { useEffect, useRef } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { PersonRef } from '@/types/people';

export const MENTION_MENU_ID = 'thread-mention-menu';

export const mentionOptionId = (person: PersonRef) => `thread-mention-option-${person.id}`;

/** Teammates the comment box offers once the caret sits in an `@query`, listed inside the composer above the text; the textarea keeps focus and drives it as a combobox. */
export function MentionMenu({ people, activeId, onPick, failed = false }: { people: PersonRef[]; activeId: number | null; onPick: (person: PersonRef) => void; failed?: boolean }) {
    const activeRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        activeRef.current?.scrollIntoView({ block: 'nearest' });
    }, [activeId]);

    // In the flow, at the top of the composer box: it grows the composer upwards instead of floating over the recap card or the conversation.
    const base = 'max-h-44 overflow-y-auto border-b border-hair p-1.5 max-sm:basis-full';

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
