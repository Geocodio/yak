import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { namesSentence } from '@/threads/presence/people';
import { typingLabel, type TypingMode } from '@/threads/presence/typing';
import type { PersonRef } from '@/types/people';

/** "Jonas is writing to Claude": names and a pulse, never the text. Sits above the composer box, which positions it, without moving anything. */
export function TypingLine({ people, mode = 'ask' }: { people: PersonRef[]; mode?: TypingMode }) {
    const label = typingLabel(people, mode);

    if (label === null) {
        return null;
    }

    const names = namesSentence(people);
    const rest = label.slice(names.length);

    return (
        <div
            className="typing-line absolute top-[-31px] -left-px z-10 inline-flex h-6 items-center gap-1.5 rounded-pill border border-hair bg-panel pr-2.5 pl-[3px] text-[12px] text-muted shadow-card"
            role="status"
            aria-live="polite"
            data-testid="thread-typing"
            data-person-colour={people[0].colour ?? undefined}
        >
            <span className="flex items-center gap-0.5">
                {people.slice(0, 2).map((person) => (
                    <PersonAvatar key={person.id} name={person.name} avatarUrl={person.avatarUrl} initials={person.initials} colour={person.colour} size={20} />
                ))}
            </span>
            <span>
                <span className="font-medium text-body">{names}</span>
                {rest}
            </span>
            <span className="flex items-center gap-[3px]" aria-hidden>
                {[0, 1, 2].map((index) => (
                    <span key={index} className="typing-dot size-1 rounded-pill bg-[var(--person,var(--color-muted))]" style={{ animationDelay: `${index * 150}ms` }} />
                ))}
            </span>
        </div>
    );
}
