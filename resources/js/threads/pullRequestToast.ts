type OpeningState = 'opening' | 'held' | 'failed' | null;

export type PullRequestToast =
    | { kind: 'open'; number: number; url: string }
    | { kind: 'held' }
    | { kind: 'failed'; reason: string | null }
    | null;

/**
 * Which toast, if any, ends an Open PR: only the step out of `opening` says how it went. A failure can arrive in a
 * page that never saw `opening` (the live reload landed after the job had already failed), so a step from nothing
 * straight to `failed` still says it.
 */
export function pullRequestToast(was: OpeningState, now: OpeningState, pullRequest: { number: number; url: string } | null, error: string | null): PullRequestToast {
    if (was === null && now === 'failed' && pullRequest === null) {
        return { kind: 'failed', reason: error };
    }
    if (was !== 'opening' || now === 'opening') {
        return null;
    }
    // With several repositories one pull request can open while another fails, and the failure is what needs a person.
    if (now === 'failed') {
        return { kind: 'failed', reason: error };
    }
    if (pullRequest !== null) {
        return { kind: 'open', number: pullRequest.number, url: pullRequest.url };
    }
    if (now === 'held') {
        return { kind: 'held' };
    }

    return null;
}

/** The state to compare against: a thread switch is not a transition, so it compares against its own current state. */
export function stateBefore(previousThreadId: string, previousState: OpeningState, threadId: string, state: OpeningState): OpeningState {
    return previousThreadId === threadId ? previousState : state;
}
