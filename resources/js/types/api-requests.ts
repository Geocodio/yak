/** The rows of parameters and headers as they are sent; mirrors `ThreadApiRequestsData` (`ApiRow`). */
export type ApiRow = { name: string; value: string; isOn: boolean };

export type ApiPerson = { id: number; name: string };

export type ApiResponseState = 'waiting' | 'queued' | 'sending' | 'answered' | 'failed' | 'canceled';

/** One send as the list shows it: no response body, no response headers and not the exact request (see `ApiExactRequest`); mirrors `ThreadApiRequestsData` (`ApiResponseItem`). */
export type ApiResponseItem = {
    id: string;
    requestId: string;
    state: ApiResponseState;
    sentBy: 'yak' | 'person';
    sentByUser: ApiPerson | null;
    method: string;
    path: string;
    keyLabel: string | null;
    expectedStatus: number | null;
    status: number | null;
    contentType: string | null;
    durationMs: number | null;
    bodyBytes: number;
    cutBytes: number;
    isBodyCut: boolean;
    hasBody: boolean;
    error: string | null;
    /** Why a send failed, for the failures that the panel acts on; the sentence in `error` is for display. */
    errorKind: 'timeout' | 'key' | null;
    /** Null means unknown, never "unchanged". Compare it with `threadFingerprint` only when both are set. */
    codeFingerprint: string | null;
    sentAt: string | null;
    finishedAt: string | null;
    createdAt: string;
};

/** A named request and its responses, newest first; mirrors `ThreadApiRequestsData` (`ApiRequestItem`). */
export type ApiRequestItem = {
    id: string;
    app: string;
    name: string;
    /** The method and path of its newest send. */
    method: string;
    path: string;
    createdBy: 'yak' | 'person';
    createdByUser: ApiPerson | null;
    sourceRequestId: string | null;
    sourceName: string | null;
    createdAt: string;
    responses: ApiResponseItem[];
};

/** A test key as the panel lists it. The value and the command that makes it never leave the server. */
export type ApiTestKeyItem = { label: string; placement: 'query' | 'header' | 'bearer' | 'basic'; name: string | null };

/** The exact request of one send; mirrors `ThreadApiRequestsData` (`ApiExactRequest`). */
export type ApiExactRequest = {
    id: string;
    method: string;
    path: string;
    parameters: ApiRow[];
    headers: ApiRow[];
    body: string;
    keyLabel: string | null;
};

/** The body of `threads.api-requests.show`: the exact request of the newest send, or of `?response=` an older one; null when the request has none. */
export type ApiRequestDetail = { id: string; response: ApiExactRequest | null };

/** The body and headers of one response; mirrors `ThreadApiRequestsData::bodyFor`. */
export type ApiResponseBody = {
    id: string;
    body: string | null;
    headers: { name: string; value: string }[];
    contentType: string | null;
    bodyBytes: number;
    cutBytes: number;
    isBodyCut: boolean;
};

/** The body of `threads.api-requests.index`; mirrors `ThreadApiRequestsData::for`. */
export type ApiRequestsResponse = {
    threadFingerprint: string | null;
    isTurnRunning: boolean;
    /** Null while the preview settings are not known (the cached copy expired). */
    keys: ApiTestKeyItem[] | null;
    dataNotice: string | null;
    /** Null while the preview settings are not known. */
    port: number | null;
    requests: ApiRequestItem[];
};

export type ApiEndpointParameter = {
    name: string;
    in: 'query' | 'path' | 'header';
    isRequired: boolean;
    description: string;
    /** Every allowed value from the file, all of them. */
    options: string[];
    /** True when the file has more values than the 5,000 listed. */
    isOptionsCut: boolean;
    /** One comma-separated value (`explode: false`). */
    isList: boolean;
    /** One parameter row per value. */
    isRepeated: boolean;
    hint: string;
    /** True when the parameter differs from the file at the merge base; null when that could not be told. */
    isChanged: boolean | null;
};

/** One operation of the OpenAPI file; mirrors `OpenApiEndpoints` (`ApiEndpoint`). */
export type ApiEndpoint = {
    method: string;
    /** The full path: the base path, then the path of the file. */
    path: string;
    summary: string;
    /** True when parameters were left out: an operation lists at most 200, and the options of all of them are limited. */
    isCut: boolean;
    /** True when the operation differs from the file at the merge base; null when that could not be told. */
    isChanged: boolean | null;
    parameters: ApiEndpointParameter[];
    /** Never `multipart/form-data`. */
    bodyTypes: string[];
    /** True when `multipart/form-data` is the only type the file offers. */
    isUploadOnly: boolean;
    /** `isCut` is true when the example is larger than 100 KB or has too many nodes and was cut. */
    bodyExamples: { name: string; value: string; isCut: boolean }[];
};

/** The body of `threads.api-requests.endpoints`; mirrors `OpenApiEndpoints` (`ApiEndpointsAnswer`). */
export type ApiEndpointsResponse = {
    state: 'ready' | 'none' | 'invalid' | 'asleep';
    file: string | null;
    error: string | null;
    /** True when the file has more endpoints, or the answer would be larger, than what is listed. */
    isCut: boolean;
    endpoints: ApiEndpoint[];
};
