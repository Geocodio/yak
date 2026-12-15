/** The rows of parameters and headers as they are sent; mirrors `ThreadApiRequestsData` (`ApiRow`). */
export type ApiRow = { name: string; value: string; isOn: boolean };

export type ApiPerson = { id: number; name: string };

export type ApiResponseState = 'waiting' | 'queued' | 'sending' | 'answered' | 'failed' | 'canceled';

/** One send, with the exact request and without the response body; mirrors `ThreadApiRequestsData` (`ApiResponseItem`). */
export type ApiResponseItem = {
    id: string;
    requestId: string;
    state: ApiResponseState;
    sentBy: 'yak' | 'person';
    sentByUser: ApiPerson | null;
    method: string;
    path: string;
    parameters: ApiRow[];
    headers: ApiRow[];
    body: string;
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
    createdBy: 'yak' | 'person';
    createdByUser: ApiPerson | null;
    sourceRequestId: string | null;
    sourceName: string | null;
    createdAt: string;
    responses: ApiResponseItem[];
};

/** A test key as the panel lists it. The value and the command that makes it never leave the server. */
export type ApiTestKeyItem = { label: string; placement: 'query' | 'header' | 'bearer'; name: string | null };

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
    keys: ApiTestKeyItem[];
    dataNotice: string | null;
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
    /** One comma-separated value (`explode: false`). */
    isList: boolean;
    /** One parameter row per value. */
    isRepeated: boolean;
    hint: string;
};

/** One operation of the OpenAPI file; mirrors `OpenApiEndpoints` (`ApiEndpoint`). */
export type ApiEndpoint = {
    method: string;
    /** The full path: the base path, then the path of the file. */
    path: string;
    summary: string;
    /** True when the operation differs from the file at the merge base. */
    isChanged: boolean;
    parameters: ApiEndpointParameter[];
    /** Never `multipart/form-data`. */
    bodyTypes: string[];
    /** True when `multipart/form-data` is the only type the file offers. */
    isUploadOnly: boolean;
    bodyExamples: { name: string; value: string }[];
};

/** The body of `threads.api-requests.endpoints`; mirrors `OpenApiEndpoints` (`ApiEndpointsAnswer`). */
export type ApiEndpointsResponse = {
    state: 'ready' | 'none' | 'invalid' | 'asleep';
    file: string | null;
    error: string | null;
    endpoints: ApiEndpoint[];
};
