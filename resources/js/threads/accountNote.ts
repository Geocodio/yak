import type { ThreadEnvironment } from '@/types/thread-changes';

/** The note under the Account row: how the account is set up, or whose it is once several people use the thread. */
export function accountNote(account: NonNullable<ThreadEnvironment['account']>): string {
    if (!account.isShared) {
        return 'Setup token. Fixed for this thread.';
    }

    if (account.isYours) {
        return 'Runs on your Claude account. Requests from everyone use it.';
    }

    if (account.ownerName === null) {
        return 'Runs on a shared Claude account.';
    }

    return `Runs on ${account.ownerName.split(' ')[0]}'s Claude account. Requests from everyone use it.`;
}
