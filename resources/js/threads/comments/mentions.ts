import type { PersonRef } from '../../types/people.ts';

const MAX_QUERY = 40;

/** The `@query` the caret sits in: its `@` starts the text or follows whitespace or a bold or italic mark (`*`, `_`), with no newline or second `@` between. */
export function mentionQuery(text: string, caret: number): { start: number; query: string } | null {
    for (let index = caret - 1; index >= 0 && caret - index <= MAX_QUERY + 1; index--) {
        const character = text[index];

        if (character === '\n') {
            return null;
        }

        if (character === '@') {
            return index === 0 || /[\s*_]/.test(text[index - 1]) ? { start: index, query: text.slice(index + 1, caret) } : null;
        }
    }

    return null;
}

/** People whose full name, or any word in it, starts with the query, ordered by name. */
export function matchPeople(people: PersonRef[], query: string, max = 6): PersonRef[] {
    const needle = query.toLowerCase();

    return people
        .filter((person) => {
            const name = person.name.toLowerCase();

            return name.startsWith(needle) || name.includes(` ${needle}`);
        })
        .sort((a, b) => a.name.localeCompare(b.name))
        .slice(0, max);
}

/** Replaces `@query` (from `start` to the caret) with `@<full name> `. */
export function insertMention(text: string, start: number, caret: number, person: PersonRef): { text: string; caret: number } {
    const inserted = `@${person.name} `;

    return { text: text.slice(0, start) + inserted + text.slice(caret), caret: start + inserted.length };
}
