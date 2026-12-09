import type { PersonRef } from '../../types/people.ts';

const MAX_QUERY = 40;

/** Whether the `@` at `index` starts the text, follows whitespace, an opening bracket or quote, or follows a run of `*`/`_` that itself starts at one of those. */
function startsAtBoundary(text: string, index: number): boolean {
    let start = index;

    while (start > 0 && /[*_]/.test(text[start - 1])) {
        start--;
    }

    return start === 0 || /[\s(\[{"'“‘]/.test(text[start - 1]);
}

/** Whether an unclosed backtick opens before `index` on its line. */
function isInCodeSpan(text: string, index: number): boolean {
    const lineStart = text.lastIndexOf('\n', index) + 1;

    return (text.slice(lineStart, index).match(/`/g) ?? []).length % 2 === 1;
}

/** The `@query` the caret sits in: its `@` starts the text or follows whitespace, an opening bracket or quote, or a run of bold or italic marks (`*`, `_`) that starts at one of those, with no newline or second `@` between, outside a code span. */
export function mentionQuery(text: string, caret: number): { start: number; query: string } | null {
    for (let index = caret - 1; index >= 0 && caret - index <= MAX_QUERY + 1; index--) {
        const character = text[index];

        if (character === '\n') {
            return null;
        }

        if (character === '@') {
            return startsAtBoundary(text, index) && !isInCodeSpan(text, index) ? { start: index, query: text.slice(index + 1, caret) } : null;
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
