import { csrfToken } from '@/lib/csrfToken';

/** An answer that asking again does not change. Without `status` the request did not reach the server. */
export class ReviewRequestFailed extends Error {
    constructor(
        message: string,
        readonly status: number | null,
    ) {
        super(message);
    }

    /** True for a lost connection or a server that is busy: the same request can work later. */
    get isTemporary(): boolean {
        return this.status === null || this.status === 429 || this.status >= 500;
    }
}

let personId: number | null = null;

/** Says whose page this is. The server refuses a change when somebody else is signed in by now. */
export const sendAs = (id: number): void => {
    personId = id;
};

const REASONS: Record<number, string> = {
    401: 'You are signed out. Reload the page to sign in.',
    403: 'You cannot do this on this pull request.',
    404: 'You cannot open this pull request any more.',
    409: 'Somebody else is signed in here now. Reload the page.',
    419: 'This page is too old. Reload it.',
};

/** Sends a change of the review and gives back the JSON of the answer. */
export async function sendReviewRequest<Answer>({ url, method }: { url: string; method: string }, body: Record<string, unknown> = {}): Promise<Answer> {
    let response: Response;

    try {
        response = await fetch(url, {
            method: method.toUpperCase(),
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken(), ...(personId === null ? {} : { 'X-Ask-Person': String(personId) }) },
            credentials: 'same-origin',
            body: JSON.stringify(body),
        });
    } catch {
        throw new ReviewRequestFailed('Yak could not be reached.', null);
    }

    const answer = (await response.json().catch(() => null)) as (Answer & { message?: string }) | null;

    if (!response.ok || answer === null) {
        throw new ReviewRequestFailed((response.status === 422 ? answer?.message : undefined) ?? REASONS[response.status] ?? 'Yak could not do this. Try again.', response.status);
    }

    return answer;
}
