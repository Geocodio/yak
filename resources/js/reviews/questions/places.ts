/**
 * A place in a review is one string: `code:{path}:{side}:{line}`, `pr:{line}`, `issue:{identifier}:{line}`,
 * `video:{second}`, `app:{element}` or `all`. No component, so `node --test` runs these rules.
 */
export type Place =
    | { kind: 'code'; path: string; side: string; line: number }
    | { kind: 'pr'; line: number }
    | { kind: 'issue'; identifier: string; line: number }
    | { kind: 'video'; second: number }
    | { kind: 'app'; element: string }
    | { kind: 'all' };

export function parsePlace(place: string): Place {
    let match = /^code:(.+):([A-Za-z]+):(\d+)$/.exec(place);

    if (match !== null) {
        return { kind: 'code', path: match[1], side: match[2], line: Number(match[3]) };
    }

    match = /^issue:([^:]+):(\d+)$/.exec(place);

    if (match !== null) {
        return { kind: 'issue', identifier: match[1], line: Number(match[2]) };
    }

    match = /^(pr|video):(\d+)$/.exec(place);

    if (match !== null) {
        return match[1] === 'pr' ? { kind: 'pr', line: Number(match[2]) } : { kind: 'video', second: Number(match[2]) };
    }

    return place.startsWith('app:') ? { kind: 'app', element: place.slice(4) } : { kind: 'all' };
}

export function placeLabel(place: string): string {
    const parsed = parsePlace(place);

    switch (parsed.kind) {
        case 'code':
            return `${parsed.path.split('/').at(-1)}, line ${parsed.line}`;
        case 'pr':
            return `Description, line ${parsed.line}`;
        case 'issue':
            return `${parsed.identifier}, line ${parsed.line}`;
        case 'video':
            return `Video at ${Math.floor(parsed.second / 60)}:${String(parsed.second % 60).padStart(2, '0')}`;
        case 'app':
            return 'In the running app';
        case 'all':
            return 'This pull request';
    }
}

export const WHOLE_QUESTIONS = ['What does this change do?', 'What breaks if this is wrong?', 'Is this done?'];

export function readyQuestions(place: string, check?: string): string[] {
    if (check !== undefined) {
        return ['Why does this check fail?'];
    }

    return place === 'all' ? WHOLE_QUESTIONS : ['Why is this needed?', 'What breaks if this is wrong?', 'Is this done?'];
}

/** A link to a place. A path can hold parentheses, such as `app/(auth)/page.tsx`. */
const SOURCE_LINK = /\[((?:[^[\]]|\[[^\]]*\])*)\]\(#(?:code|pr|issue):(?:[^()]|\([^()]*\))*\)/g;

/** A comment from an answer: without its last line when that line holds only its sources, and without links. */
export function commentFrom(answer: string): string {
    const lines = answer.trim().split('\n');
    const last = lines[lines.length - 1];
    const rest = last.replace(SOURCE_LINK, '').replace(/^\W*(sources?|from)\b/i, '').replace(/\band\b|[\s,;:.()*_|-]/gi, '');

    if (lines.length > 1 && rest === '' && last.search(SOURCE_LINK) !== -1) {
        lines.pop();
    }

    return lines.join('\n').replace(SOURCE_LINK, '$1').trim();
}

/**
 * Whether the line of a question is not there any more. `lines` are the lines that the review shows now for its file,
 * description or issue: null when the file is not in the change any more. A line that moved is not gone.
 */
export function isPlaceGone(place: string, quote: string | null, lines: string[] | null): boolean {
    const parsed = parsePlace(place);

    if (parsed.kind !== 'code' && parsed.kind !== 'pr' && parsed.kind !== 'issue') {
        return false;
    }

    if (lines === null) {
        return true;
    }

    const words = quote?.trim() ?? '';

    return words !== '' && !lines.some((line) => line.includes(words));
}

/**
 * Whether a live event calls for a read of the questions. The events of a person cover every pull request, so a question
 * that is not in this list is read for once: it was asked in another tab, or it belongs to another pull request.
 */
export function isWorthReading(id: number, known: { id: number }[], asked: Set<number>): boolean {
    if (known.some((question) => question.id === id)) {
        return true;
    }

    const isFirst = !asked.has(id);
    asked.add(id);

    return isFirst;
}
