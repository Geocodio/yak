import { useCallback, useEffect, useRef, useState } from 'react';
import { csrfToken } from '@/lib/csrfToken';
import { endpoints as endpointsRoute, destroy, index, show, store, update } from '@/routes/threads/api-requests';
import { reset as resetKeysRoute } from '@/routes/threads/api-requests/keys';
import { cancel as cancelRoute, show as bodyRoute } from '@/routes/threads/api-requests/responses';
import type { ApiEndpointsResponse, ApiRequestDetail, ApiRequestItem, ApiRequestsResponse, ApiResponseBody, ApiResponseItem, ApiRow } from '@/types/api-requests';

/** What a send posts; the server checks the request itself and answers in sentences. */
export type SendPayload = {
    clientKey: string;
    /** Null for a new request, never an empty string. */
    requestId: string | null;
    app: string;
    method: string;
    path: string;
    parameters: ApiRow[];
    headers: ApiRow[];
    body: string;
    keyLabel: string | null;
};

export type ApiRequestsMeta = Omit<ApiRequestsResponse, 'requests'>;

async function call<T>(url: string, method: string, body?: unknown): Promise<T> {
    const response = await fetch(url, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }), 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
        body: body === undefined ? undefined : JSON.stringify(body),
    });

    if (!response.ok) {
        const failure = (await response.json().catch(() => ({}))) as { message?: string; errors?: Record<string, string[]> };

        // The text of a server fault is for the log, not for the person.
        throw new Error((response.status < 500 ? (failure.errors?.request?.[0] ?? failure.message) : undefined) ?? 'Yak could not do that. Try again.');
    }

    return response.status === 204 ? (undefined as T) : ((await response.json()) as T);
}

/**
 * The request list of one app of a thread, read again when `version` changes (the live `api_requests.changed` event),
 * and the OpenAPI endpoints of the app. Reading again replaces the data and nothing else, so what a person is typing stays.
 */
export function useApiRequests(threadId: string, version: number, app: string) {
    // The answer belongs to the thread and app that asked: after either changes, nothing is known until the next answer arrives.
    const [loaded, setLoaded] = useState<{ scope: string; answer: ApiRequestsResponse } | null>(null);
    const scope = `${threadId}:${app}`;
    const answer = loaded !== null && loaded.scope === scope ? loaded.answer : null;
    const [endpoints, setEndpoints] = useState<ApiEndpointsResponse | null>(null);
    const [error, setError] = useState<string | null>(null);
    const latest = useRef(0);

    const load = useCallback(async (): Promise<void> => {
        const ticket = ++latest.current;

        try {
            const next = await call<ApiRequestsResponse>(index.url(threadId, { query: { app } }), 'GET');

            if (ticket === latest.current) {
                setLoaded({ scope: `${threadId}:${app}`, answer: next });
                setError(null);
            }
        } catch (failure) {
            if (ticket === latest.current) {
                setError(failure instanceof Error ? failure.message : 'Yak could not read the requests.');
            }
        }
    }, [threadId, app]);

    useEffect(() => {
        void load();
    }, [load, version]);

    // An asleep sandbox or a failed read is asked again whenever the requests change, which is when a send wakes the sandbox.
    const endpointsVersion = endpoints === null || endpoints.state === 'asleep' ? version : 0;

    useEffect(() => {
        let isCurrent = true;
        call<ApiEndpointsResponse>(endpointsRoute.url(threadId, { query: { app } }), 'GET')
            .then((next) => isCurrent && setEndpoints(next))
            .catch(() => isCurrent && setEndpoints(null));

        return () => {
            isCurrent = false;
        };
    }, [threadId, app, endpointsVersion]);

    const afterwards = useCallback(
        async <T,>(work: Promise<T>): Promise<T> => {
            const result = await work;
            await load();

            return result;
        },
        [load],
    );

    const { requests, ...meta } = answer ?? { requests: [] as ApiRequestItem[] };

    return {
        requests,
        meta: (answer === null ? null : meta) as ApiRequestsMeta | null,
        endpoints,
        error,
        isLoading: answer === null && error === null,
        send: (payload: SendPayload) => afterwards(call<ApiResponseItem>(store.url(threadId), 'POST', payload)),
        cancel: (responseId: string) => afterwards(call<ApiResponseItem>(cancelRoute.url({ thread: threadId, apiResponse: responseId }), 'POST')),
        rename: (requestId: string, name: string) => afterwards(call<{ id: string; name: string }>(update.url({ thread: threadId, apiRequest: requestId }), 'PATCH', { name })),
        remove: (requestId: string) => afterwards(call<void>(destroy.url({ thread: threadId, apiRequest: requestId }), 'DELETE')),
        resetKey: () => call<{ ok: boolean }>(resetKeysRoute.url(threadId), 'POST'),
        loadRequest: (requestId: string, responseId: string | null) => call<ApiRequestDetail>(show.url({ thread: threadId, apiRequest: requestId }, responseId === null ? undefined : { query: { response: responseId } }), 'GET'),
        loadBody: (responseId: string) => call<ApiResponseBody>(bodyRoute.url({ thread: threadId, apiResponse: responseId }), 'GET'),
    };
}

export type ApiRequestsHandle = ReturnType<typeof useApiRequests>;
