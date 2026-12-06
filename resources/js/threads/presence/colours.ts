import type { PersonRef } from '../../types/people.ts';

const SLOTS: PersonRef['colour'][] = [1, 2, 3, 4, 5];

/**
 * A colour per member id: the page's known colour first (fresher than the member info captured at join),
 * then the member's own, then a provisional colour. Every client computes the same result.
 *
 * A provisional colour avoids the colours of everyone on the page, present or not, while a slot is free.
 * It depends on the person's own id first: their preferred slot `((id - 1) % 5) + 1` when free (lowest id
 * wins a tie), else the next free slot in ascending id, so a join or leave moves nobody else's colour
 * unless two of them prefer the same slot.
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

    const presentColours = [...resolved.values()];
    const takenColours = [...presentColours, ...known.map((person) => person.colour)];
    // Slots nobody on the page wears come first; slots of people who are away only when those run out.
    const available = [...SLOTS.filter((slot) => !takenColours.includes(slot)), ...SLOTS.filter((slot) => takenColours.includes(slot) && !presentColours.includes(slot))];
    const waiting: number[] = [];

    for (const id of [...new Set(unresolved)].sort((a, b) => a - b)) {
        const preferred = SLOTS[(id - 1) % SLOTS.length];

        if (!takenColours.includes(preferred) && available.includes(preferred)) {
            resolved.set(id, preferred);
            available.splice(available.indexOf(preferred), 1);
        } else {
            waiting.push(id);
        }
    }

    for (const id of waiting) {
        resolved.set(id, available.shift() ?? null);
    }

    return resolved;
}
