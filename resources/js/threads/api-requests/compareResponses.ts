import type { ApiRequestItem, ApiResponseItem } from '../../types/api-requests.ts';

const ignoredHeaders = new Set(['date', 'age', 'x-request-id', 'set-cookie']);

/** The response to compare with: the one before this one, else the latest of the request this one was changed from. */
export function baselineFor(request: ApiRequestItem, response: ApiResponseItem, requests: ApiRequestItem[]): ApiResponseItem | null {
    const index = request.responses.findIndex((candidate) => candidate.id === response.id);
    const before = request.responses.slice(index + 1).find((candidate) => candidate.state === 'answered');

    if (before) {
        return before;
    }

    const source = requests.find((candidate) => candidate.id === request.sourceRequestId);

    return source?.responses.find((candidate) => candidate.state === 'answered') ?? null;
}

const sortKeys = (value: unknown): unknown => {
    if (Array.isArray(value)) {
        return value.map(sortKeys);
    }

    return value !== null && typeof value === 'object' ? Object.fromEntries(Object.entries(value).sort(([first], [second]) => (first < second ? -1 : first > second ? 1 : 0)).map(([key, inner]) => [key, sortKeys(inner)])) : value;
};

/** Deeper than this a body stays as sent: indenting grows with the square of the depth. */
const maximumIndentDepth = 64;

/** The text of a JSON body indented with two spaces, value for value and key for key as the app sent it; null when it nests too deep to indent. */
const indentJson = (text: string): string | null => {
    let out = '';
    let depth = 0;
    let isInString = false;
    let isEscaped = false;
    const newline = () => `\n${'  '.repeat(depth)}`;

    for (let index = 0; index < text.length; index++) {
        const character = text[index];

        if (isInString) {
            out += character;
            isInString = isEscaped || character !== '"';
            isEscaped = !isEscaped && character === '\\';
            continue;
        }

        if (/\s/.test(character)) {
            continue;
        }

        if (character === '{' || character === '[') {
            const closing = text.slice(index + 1).match(/^\s*([\]}])/);

            if (closing) {
                out += character + closing[1];
                index += closing[0].length;
                continue;
            }

            depth++;

            if (depth > maximumIndentDepth) {
                return null;
            }

            out += character + newline();
        } else if (character === '}' || character === ']') {
            depth--;
            out += newline() + character;
        } else if (character === ',') {
            out += `,${newline()}`;
        } else if (character === ':') {
            out += ': ';
        } else {
            out += character;
            isInString = character === '"';
        }
    }

    return out;
};

/** JSON indented with two spaces for reading, every value and key exactly as sent; anything else, or JSON that does not parse, as it came. */
export function readableBody(body: string, contentType: string | null): string {
    if (!/json/i.test(contentType ?? '')) {
        return body;
    }

    try {
        JSON.parse(body);
    } catch {
        return body;
    }

    return indentJson(body) ?? body;
}

/** JSON printed with two spaces and its keys sorted, so that another key order is the same body; anything else as it came. */
export function comparableBody(body: string, contentType: string | null): string {
    if (!/json/i.test(contentType ?? '')) {
        return body;
    }

    // ponytail: integer-like keys reorder and integers above 2^53 lose precision through JSON.parse; a lossless printer if that matters.
    try {
        return JSON.stringify(sortKeys(JSON.parse(body)), null, 2);
    } catch {
        return body;
    }
}

type Header = { name: string; value: string };

/** Headers that differ, were added or are missing, without those that differ on every send. */
export function changedHeaders(before: Header[], after: Header[]): { name: string; before: string | null; after: string | null }[] {
    const collect = (headers: Header[]) => {
        const map = new Map<string, { name: string; values: string[] }>();

        for (const header of headers) {
            const key = header.name.toLowerCase();

            if (!ignoredHeaders.has(key)) {
                map.set(key, { name: map.get(key)?.name ?? header.name, values: [...(map.get(key)?.values ?? []), header.value] });
            }
        }

        return map;
    };
    const was = collect(before);
    const now = collect(after);

    return [...new Set([...was.keys(), ...now.keys()])]
        .map((key) => ({ name: (was.get(key) ?? now.get(key))!.name, before: was.get(key)?.values.join(', ') ?? null, after: now.get(key)?.values.join(', ') ?? null }))
        .filter((header) => header.before !== header.after);
}
