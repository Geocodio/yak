import type { PersonRef } from '../../types/people.ts';

const SLOTS: PersonRef['colour'][] = [1, 2, 3, 4, 5];

/**
 * A colour per member id: the page's known colour first (fresher than the member info captured at join),
 * then the member's own, then a provisional free slot handed out in ascending user id.
 */
export function presenceColours(members: PersonRef[], known: PersonRef[]): Map<number, PersonRef['colour']> {
    const resolved = new Map<number, PersonRef['colour']>();
    const unresolved: number[] = [];

    for (const member of members) {
        if (member.id === null) {
            continue;
        }

        const colour = known.find((person) => person.id === member.id)?.colour ?? member.colour;

        if (colour === null) {
            unresolved.push(member.id);
        } else {
            resolved.set(member.id, colour);
        }
    }

    const free = SLOTS.filter((slot) => ![...resolved.values()].includes(slot));

    for (const id of [...new Set(unresolved)].sort((a, b) => a - b)) {
        resolved.set(id, free.shift() ?? null);
    }

    return resolved;
}
