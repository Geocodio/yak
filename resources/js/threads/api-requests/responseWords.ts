import type { ApiRequestItem, ApiResponseItem } from '../../types/api-requests.ts';

export type ResponseContext = {
    threadFingerprint: string | null;
    isTurnRunning: boolean;
    isSandboxRemoved?: boolean;
    /** True when the body equals the one from before the code change. */
    isSameAsBefore?: boolean;
    /** The current time in milliseconds, to show how long a send has been going. */
    nowMs?: number;
};

/** Shown above the request when the thread is closed. */
export const threadClosedWords = 'This thread is closed. You can read the responses, but not send.';

const seconds = (count: number) => `${count} ${count === 1 ? 'second' : 'seconds'}`;

/** The sentence under a response, whether the response is out of date, and, apart from it, how much of a cut body is shown. */
export function stateWords(response: ApiResponseItem, request: ApiRequestItem, context: ResponseContext): { text: string; isStale: boolean; cutText: string } {
    const cutText = response.isBodyCut ? `Showing the first ${sizeWords(response.bodyBytes - response.cutBytes)} of ${sizeWords(response.bodyBytes)}.` : '';
    const plain = (text: string) => ({ text, isStale: false, cutText });

    switch (response.state) {
        case 'waiting':
            return plain('Waking your preview. Your request is sent when the app answers.');
        case 'queued':
            return plain('Waiting for the requests sent before it.');
        case 'sending': {
            const sentAtMs = response.sentAt === null ? Number.NaN : Date.parse(response.sentAt);

            return plain(context.nowMs === undefined || Number.isNaN(sentAtMs) ? 'Sending' : `Sending, ${seconds(Math.max(0, Math.round((context.nowMs - sentAtMs) / 1000)))}`);
        }
        case 'canceled':
            return plain(response.error ?? 'Canceled.');
        case 'failed': {
            if (context.isSandboxRemoved) {
                return plain('Restoring starts with fresh data, so old ids may not work.');
            }

            return plain(response.error ?? 'The request failed.');
        }
    }

    if (context.isTurnRunning) {
        return { text: 'Yak is changing the code. This response may come from unfinished work.', isStale: false, cutText };
    }

    if (response.codeFingerprint !== null && context.threadFingerprint !== null && response.codeFingerprint !== context.threadFingerprint) {
        return { text: 'The code changed after this was sent. Send it again to check the current code.', isStale: true, cutText };
    }

    if (context.isSameAsBefore) {
        return plain('Same response as before the code change. If you expected a difference, the app may have answered from a cache, or it may not have reloaded.');
    }

    return plain('');
}

/** 84 bytes, 12 KB, 6.4 MB. */
export function sizeWords(bytes: number): string {
    const trim = (value: number) => String(Math.round(value * 10) / 10);

    if (bytes < 1024) {
        return `${bytes} ${bytes === 1 ? 'byte' : 'bytes'}`;
    }

    // A value that rounds up to 1024 KB is already 1 MB.
    return Number(trim(bytes / 1024)) < 1024 ? `${trim(bytes / 1024)} KB` : `${trim(bytes / 1024 / 1024)} MB`;
}

const statusPhrases: Record<number, string> = {
    200: 'OK', 201: 'Created', 202: 'Accepted', 204: 'No Content', 301: 'Moved Permanently', 302: 'Found', 304: 'Not Modified',
    400: 'Bad Request', 401: 'Unauthorized', 403: 'Forbidden', 404: 'Not Found', 405: 'Method Not Allowed', 409: 'Conflict', 410: 'Gone',
    413: 'Payload Too Large', 415: 'Unsupported Media Type', 422: 'Unprocessable Content', 429: 'Too Many Requests',
    500: 'Internal Server Error', 502: 'Bad Gateway', 503: 'Service Unavailable', 504: 'Gateway Timeout',
};

/** `200 OK`; a status without a well-known phrase is the number alone. */
export function statusWords(status: number): string {
    return statusPhrases[status] === undefined ? String(status) : `${status} ${statusPhrases[status]}`;
}

/** What a screen reader hears when a response arrives: "422, 84 milliseconds". */
export function announce(response: ApiResponseItem): string {
    const status = response.status === null ? 'No answer' : String(response.status);

    return response.durationMs === null ? status : `${status}, ${response.durationMs} ${response.durationMs === 1 ? 'millisecond' : 'milliseconds'}`;
}

const stateLabels: Record<string, string> = { waiting: 'Waiting', queued: 'Waiting', sending: 'Sending', canceled: 'Canceled', failed: 'Failed' };

/** What the status slot of a response says: the status and time when it answered, else the state in words. */
export function stateLabel(response: ApiResponseItem): string {
    return response.state === 'failed' && response.errorKind === 'timeout' ? 'No answer' : (stateLabels[response.state] ?? response.state);
}

/** A send that got no answer in time. */
export const isTimeout = (response: ApiResponseItem): boolean => response.state === 'failed' && response.errorKind === 'timeout';

/** A test key that could not be made. */
export const isKeyFailure = (response: ApiResponseItem): boolean => response.state === 'failed' && response.errorKind === 'key';

/** Next to a 403 the response names the key that was used. */
export function keyWords(response: ApiResponseItem): string | null {
    return response.state === 'answered' && response.status === 403 && response.keyLabel !== null ? `The API answered 403 for the key ${response.keyLabel}.` : null;
}

/** The message that Ask Yak why puts in the composer: the request, what came back and when, never a body. */
export function askWhyMessage(response: ApiResponseItem): string {
    const result = response.status === null ? (response.error ?? 'It failed.') : `It answered ${response.status}.`;

    return `Why did ${response.method} ${response.path} fail? I sent it at ${response.sentAt ?? response.createdAt}. ${result}`;
}

/** Whether the request changes data: a GET is safe to send again. */
export const isChanging = (response: ApiResponseItem): boolean => response.method !== 'GET';
