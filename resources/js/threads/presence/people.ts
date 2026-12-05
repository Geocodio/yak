import type { PersonRef } from '../../types/people.ts';

/** One entry per person: the first occurrence wins, order is kept, entries without an id are dropped. */
export function uniqueMembers(members: PersonRef[]): PersonRef[] {
    const seen = new Set<number>();

    return members.filter((member) => {
        if (member.id === null || seen.has(member.id)) {
            return false;
        }

        seen.add(member.id);

        return true;
    });
}

export function othersOf(members: PersonRef[], myId: number | null): PersonRef[] {
    return uniqueMembers(members).filter((member) => member.id !== myId);
}

/** Me first, then the others in join order; empty while nobody else is here. */
export function stackOf(members: PersonRef[], myId: number | null, max = 4): { shown: PersonRef[]; hidden: number } {
    const others = othersOf(members, myId);

    if (others.length === 0) {
        return { shown: [], hidden: 0 };
    }

    const me = uniqueMembers(members).filter((member) => member.id === myId);
    const everyone = [...me, ...others];

    return { shown: everyone.slice(0, max), hidden: Math.max(0, everyone.length - max) };
}

/** First names: "Priya", "Priya and Jonas", "Priya, Jonas and 2 more". */
export function namesSentence(people: PersonRef[], max = 2): string {
    const names = people.map((person) => person.firstName);

    if (names.length <= 1) {
        return names.join('');
    }

    if (names.length <= max) {
        return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
    }

    return `${names.slice(0, max).join(', ')} and ${names.length - max} more`;
}
