/** Why a thread without a change for a pull request cannot open one. */
export const NOTHING_TO_PUBLISH = 'No changes to open a pull request for';

/** Why "Open a pull request" cannot run: the pull request is being opened, waits for a co-owner, or would be empty. */
export function pullRequestUnavailableReason(state: 'opening' | 'held' | 'failed' | null | undefined, hasNothingToPublish = false): string | undefined {
    if (state === 'opening') {
        return 'The pull request is being opened';
    }

    if (state === 'held') {
        return 'Waiting for a co-owner';
    }

    return hasNothingToPublish ? NOTHING_TO_PUBLISH : undefined;
}
