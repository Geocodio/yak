import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { update } from '@/routes/threads/account';

const FAILURE_SHOWN_MS = 5 * 60_000;

/** Moves the thread to another Claude account. `pendingId` is the account it is moving to, `failure` why the last try did not work. */
export function useSwitchAccount(threadId: string): { switchTo: (accountId: number) => void; pendingId: number | null; failure: string | null } {
    const run = useThreadRun(RUN_KIND.switchAccount);
    const [sendingId, setSendingId] = useState<number | null>(null);
    const [isNotSent, setIsNotSent] = useState(false);
    const isPending = run?.status === 'pending';
    const isFreshFailure = run?.status === 'failed' && run.finishedAt !== null && Date.now() - new Date(run.finishedAt).getTime() < FAILURE_SHOWN_MS;

    useLiveProps({ channel: null, props: ['actionRuns', 'notice', 'composer', 'thread'], isWaiting: isPending });

    return {
        pendingId: sendingId ?? (isPending ? Number(run.result?.accountId ?? 0) : null),
        failure: sendingId !== null || isPending ? null : isNotSent ? 'Yak could not switch the account. Try again.' : isFreshFailure ? run.message : null,
        switchTo: (accountId) =>
            router.put(update.url(threadId), { claude_account_id: accountId }, {
                preserveScroll: true,
                onStart: () => {
                    setSendingId(accountId);
                    setIsNotSent(false);
                },
                onError: () => setIsNotSent(true),
                onNetworkError: () => setIsNotSent(true),
                onHttpException: () => {
                    setIsNotSent(true);

                    return false;
                },
                onFinish: () => setSendingId(null),
            }),
    };
}
