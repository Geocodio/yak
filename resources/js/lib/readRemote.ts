/** How long to wait before asking again while a job is still reading from the outside service. */
export const REMOTE_POLL_MS = 1500;

/** The most polls for one answer, so an abandoned job never keeps a form polling for good. */
const MAX_POLLS = 40;

type Remote = { state: 'loading' | 'ready' | 'refreshing' | 'unreachable' };

/**
 * GETs an endpoint that answers from `RemoteRead` at once and asks again until the job behind it has an answer.
 * `loading` is the only state that waits: a cached answer, a refreshing one and an unreachable one return as they are.
 * A 503 whose body names the failure (the iPhone contract of these endpoints) returns its body too.
 */
export async function readRemote<T extends Remote>(
    url: string,
    options: { signal?: AbortSignal; wait?: (milliseconds: number) => Promise<void>; fetcher?: typeof fetch } = {},
): Promise<T> {
    const { signal, wait = (milliseconds) => new Promise<void>((resolve) => setTimeout(resolve, milliseconds)), fetcher = fetch } = options;

    for (let poll = 0; ; poll++) {
        const response = await fetcher(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal });
        const body = response.ok || response.status === 503 ? ((await response.json().catch(() => null)) as T | null) : null;
        // A 503 is the endpoint saying that the outside service could not be reached and nothing was read before.
        const answer = body !== null && response.status === 503 ? ({ ...body, state: 'unreachable' } as T) : body;

        if (answer === null) {
            throw new Error(`Request failed (${response.status})`);
        }

        if (answer.state !== 'loading' || poll >= MAX_POLLS) {
            return answer;
        }

        await wait(REMOTE_POLL_MS);

        if (signal?.aborted) {
            throw new DOMException('Aborted', 'AbortError');
        }
    }
}
