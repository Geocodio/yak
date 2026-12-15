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
    const rows = (list: ApiRow[]) => list.map((row) => [row.name, row.value, row.isOn]);

    return [draft.method, draft.path, rows(draft.parameters), rows(draft.headers), draft.body, draft.keyLabel];
}

const storageKey = (threadId: number | string) => `yak.apiDrafts.${threadId}`;

/** The drafts of this browser tab by request id; empty when storage is missing or holds something else. */
export function readDrafts(threadId: number | string): Record<string, ApiDraft> {
    try {
        const parsed: unknown = JSON.parse(window.sessionStorage.getItem(storageKey(threadId)) ?? '{}');

        return parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed) ? (parsed as Record<string, ApiDraft>) : {};
    } catch {
        return {};
    }
}

export function writeDrafts(threadId: number | string, drafts: Record<string, ApiDraft>): void {
    try {
        window.sessionStorage.setItem(storageKey(threadId), JSON.stringify(drafts));
    } catch {
        // Storage can be full or blocked; the drafts then last as long as the page.
    }
}
