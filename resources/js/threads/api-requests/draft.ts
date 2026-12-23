import type { ApiExactRequest, ApiRow } from '../../types/api-requests.ts';

/** What the fields of the panel hold: the request as the person is editing it. */
export type ApiDraft = {
    method: string;
    path: string;
    parameters: ApiRow[];
    headers: ApiRow[];
    body: string;
    keyLabel: string | null;
};

export function draftOf(response: ApiExactRequest): ApiDraft {
    return {
        method: response.method,
        path: response.path,
        parameters: response.parameters.map((row) => ({ ...row })),
        headers: response.headers.map((row) => ({ ...row })),
        body: response.body,
        keyLabel: response.keyLabel,
    };
}

/** True when the draft differs from the request as sent. Row order counts. */
export function isChanged(draft: ApiDraft, response: ApiExactRequest): boolean {
    return JSON.stringify(normalized(draft)) !== JSON.stringify(normalized(draftOf(response)));
}

function normalized(draft: ApiDraft): unknown[] {
    // A row without a name is never sent, so it is not a change.
    const rows = (list: ApiRow[]) => list.filter((row) => row.name !== '').map((row) => [row.name, row.value, row.isOn]);

    return [draft.method, draft.path, rows(draft.parameters), rows(draft.headers), draft.body, draft.keyLabel];
}

const isRows = (value: unknown): boolean =>
    Array.isArray(value) && value.every((row) => row !== null && typeof row === 'object' && typeof row.name === 'string' && typeof row.value === 'string' && typeof row.isOn === 'boolean');

function isDraft(value: unknown): value is ApiDraft {
    const draft = value as Record<string, unknown> | null;

    return (
        draft !== null &&
        typeof draft === 'object' &&
        typeof draft.method === 'string' &&
        typeof draft.path === 'string' &&
        typeof draft.body === 'string' &&
        (draft.keyLabel === null || typeof draft.keyLabel === 'string') &&
        isRows(draft.parameters) &&
        isRows(draft.headers)
    );
}

const KEY_PREFIX = 'yak.apiDrafts.';
const storageKey = (threadId: number | string) => `${KEY_PREFIX}${threadId}`;

/** The drafts of this browser tab by request id; empty when storage is missing or holds something else. */
export function readDrafts(threadId: number | string): Record<string, ApiDraft> {
    try {
        const parsed: unknown = JSON.parse(window.sessionStorage.getItem(storageKey(threadId)) ?? '{}');

        if (parsed === null || typeof parsed !== 'object' || Array.isArray(parsed)) {
            return {};
        }

        return Object.fromEntries(Object.entries(parsed).filter(([, draft]) => isDraft(draft)));
    } catch {
        return {};
    }
}

/** True while this browser tab keeps an edited request of any thread. */
export function holdsDrafts(): boolean {
    return Object.keys(window.sessionStorage).some((key) => key.startsWith(KEY_PREFIX) && window.sessionStorage.getItem(key) !== '{}');
}

export function writeDrafts(threadId: number | string, drafts: Record<string, ApiDraft>): void {
    try {
        window.sessionStorage.setItem(storageKey(threadId), JSON.stringify(drafts));
    } catch {
        // Storage can be full or blocked; the drafts then last as long as the page.
    }
}
