import type { ApiRow } from '../../types/api-requests.ts';

const decode = (text: string): string => {
    try {
        return decodeURIComponent(text.replace(/\+/g, ' '));
    } catch {
        return text;
    }
};

/** Moves a typed query string into parameter rows. A name without `=` is sent empty. */
export function splitPath(typed: string): { path: string; parameters: ApiRow[] } {
    const withoutFragment = typed.split('#')[0];
    const at = withoutFragment.indexOf('?');

    if (at === -1) {
        return { path: withoutFragment, parameters: [] };
    }

    const parameters = withoutFragment
        .slice(at + 1)
        .split('&')
        .filter((pair) => pair !== '')
        .map((pair): ApiRow => {
            const equals = pair.indexOf('=');

            return equals === -1 ? { name: decode(pair), value: '', isOn: true } : { name: decode(pair.slice(0, equals)), value: decode(pair.slice(equals + 1)), isOn: true };
        });

    return { path: withoutFragment.slice(0, at), parameters };
}

/** The draft with a typed query string moved into parameter rows; the same draft when the path holds none. */
export function withSplitPath<T extends { path: string; parameters: ApiRow[] }>(draft: T): T {
    if (!/[?#]/.test(draft.path)) {
        return draft;
    }
    const { path, parameters } = splitPath(draft.path);

    return { ...draft, path, parameters: [...draft.parameters, ...parameters] };
}

/** The names inside `{braces}`, each once, in order. */
export function pathParameters(path: string): string[] {
    return [...new Set([...path.matchAll(/\{([^}/]+)\}/g)].map((match) => match[1]))];
}

/** Puts the values into the braces; a name without a value stays as it is. */
export function fillPath(path: string, values: Record<string, string>): string {
    return path.replace(/\{([^}/]+)\}/g, (whole, name: string) => (values[name] ? encodeURIComponent(values[name]) : whole));
}
