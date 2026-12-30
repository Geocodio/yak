import type { ThreadEnvironment } from '@/types/thread-changes';

/** The note under the account: whose it is, once several people use the thread. */
export function accountNote(account: NonNullable<ThreadEnvironment['account']>): string | null {
    if (!account.isShared) {
        return null;
    }

    if (account.isYours) {
        return 'Runs on your Claude account. Requests from everyone use it.';
    }

    if (account.ownerName === null) {
        return 'Runs on a shared Claude account.';
    }

    return `Runs on ${account.ownerName.split(' ')[0]}'s Claude account. Requests from everyone use it.`;
}
