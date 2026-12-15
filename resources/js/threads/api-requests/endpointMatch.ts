import type { ApiEndpoint } from '../../types/api-requests.ts';

const versionPattern = /^v\d+(\.\d+)*$/;

function matches(template: string, path: string): boolean {
    const source = template
        .split(/(\{[^}/]+\})/)
        .map((part) => (part.startsWith('{') ? '[^/]+' : part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
        .join('');

    return new RegExp(`^${source}$`).test(path);
}

/**
 * The endpoint of the file that a typed path names. An exact match wins. Else a path that starts
 * with another API version (`/v1.9/parse`) takes the hints of the same endpoint in the file's version.
 */
export function endpointFor(path: string, endpoints: ApiEndpoint[]): { endpoint: ApiEndpoint; hintsFrom: string | null } | null {
    const exact = endpoints.find((endpoint) => matches(endpoint.path, path));

    if (exact) {
        return { endpoint: exact, hintsFrom: null };
    }

    const [, version, ...rest] = path.split('/');

    if (!versionPattern.test(version ?? '')) {
        return null;
    }

    for (const endpoint of endpoints) {
        const [, endpointVersion, ...endpointRest] = endpoint.path.split('/');

        if (versionPattern.test(endpointVersion ?? '') && matches(['', ...endpointRest].join('/'), ['', ...rest].join('/'))) {
            return { endpoint, hintsFrom: endpointVersion };
        }
    }

    return null;
}
