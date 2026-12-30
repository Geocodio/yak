/**
 * Where a comment of a review belongs, as one string that every part of the review page shares. The same grammar is in
 * app/Services/Reviews/ReviewPlace.php. In a `code:` place the side is `LEFT` for the old file and `RIGHT` for the new
 * one, as on GitHub.
 */
export type Side = 'old' | 'new';

export type Place =
    | { kind: 'code'; path: string; side: Side; line: number }
    | { kind: 'pr'; line: number }
    | { kind: 'issue'; identifier: string; line: number }
    | { kind: 'video'; second: number }
    | { kind: 'app'; element: string }
    | { kind: 'all' };

export const codePlace = (path: string, side: Side, line: number): string => `code:${path}:${side === 'old' ? 'LEFT' : 'RIGHT'}:${line}`;

export function parsePlace(place: string): Place {
    const code = /^code:(.+):(LEFT|RIGHT):(\d+)$/s.exec(place);

    if (code !== null) {
        return { kind: 'code', path: code[1], side: code[2] === 'LEFT' ? 'old' : 'new', line: Number(code[3]) };
    }

    const issue = /^issue:([^:]+):(\d+)$/.exec(place);

    if (issue !== null) {
        return { kind: 'issue', identifier: issue[1], line: Number(issue[2]) };
    }

    const numbered = /^(pr|video):(\d+)$/.exec(place);

    if (numbered !== null) {
        return numbered[1] === 'pr' ? { kind: 'pr', line: Number(numbered[2]) } : { kind: 'video', second: Number(numbered[2]) };
    }

    return place.startsWith('app:') ? { kind: 'app', element: place.slice(4) } : { kind: 'all' };
}

export const videoTime = (second: number): string => `${Math.floor(second / 60)}:${String(Math.floor(second) % 60).padStart(2, '0')}`;

/** The place in words, above a comment. */
export function placeLabel(place: string, startLine: number | null = null): string {
    const parsed = parsePlace(place);

    switch (parsed.kind) {
        case 'code': {
            const lines = startLine === null || startLine === parsed.line ? `line ${parsed.line}` : `lines ${startLine} to ${parsed.line}`;

            return `${parsed.path.split('/').at(-1)}, ${lines}${parsed.side === 'old' ? ' of the old file' : ''}`;
        }
        case 'pr':
            return 'PR description';
        case 'issue':
            return parsed.identifier;
        case 'video':
            return `Video at ${videoTime(parsed.second)}`;
        case 'app':
            return 'App';
        case 'all':
            return 'The whole pull request';
    }
}
