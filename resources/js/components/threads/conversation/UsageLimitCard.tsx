import { Link, router } from '@inertiajs/react';
import { Gauge, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { useLiveProps } from '@/components/async/useLiveProps';
import { check } from '@/routes/threads/usage-limit';
import { SECONDARY, SwitchAccountButtons } from '@/components/threads/account/SwitchAccountButtons';
import { firstToReset } from '@/components/threads/account/accountWords';
import { useSwitchAccount } from '@/components/threads/account/useSwitchAccount';
import type { ThreadNotice } from '@/types/threads';
import { useCountdown } from './useCountdown';
import { resetLabel } from './usageReset';

const OUTCOME_SHOWN_MS = 5 * 60_000;

export function UsageLimitCard({ notice, threadId, readonly = false }: { notice: ThreadNotice; threadId: string; readonly?: boolean }) {
    const countdown = useCountdown(notice.resetsAt);
    const run = useThreadRun(RUN_KIND.checkUsageLimit);
    const [isSending, setIsSending] = useState(false);
    const switching = useSwitchAccount(threadId);
    const accountSwitch = readonly ? undefined : notice.accountSwitch;
    const nextReady = accountSwitch === undefined ? null : firstToReset(accountSwitch.options);
    const isChecking = isSending || run?.status === 'pending';
    const isRecent = run !== null && run.finishedAt !== null && Date.now() - new Date(run.finishedAt).getTime() < OUTCOME_SHOWN_MS;
    const outcome = isChecking || !isRecent ? null : run.status === 'failed' ? run.message : run.result?.isStillAtLimit === true ? 'Still at the limit, checked just now.' : null;

    useLiveProps({ channel: null, props: ['actionRuns', 'notice', 'composer', 'thread'], isWaiting: run?.status === 'pending' });

    return (
        <div className="rounded-card bg-warn-soft p-4" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start gap-3">
                <Gauge className="mt-0.5 size-4 shrink-0 text-warn" aria-hidden />
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">{notice.title}</p>
                    <p className="mt-1 text-[13px] text-muted">
                        {notice.body}
                        {nextReady?.resetsAt != null && ` Your other accounts and the shared ones are at their limit too. First back is ${nextReady.name}. ${resetLabel(nextReady.resetsAt)}.`}
                    </p>
                    {notice.resetsAt !== null && (
                        <p className="mt-3 text-[13px] text-body" data-testid="usage-reset">
                            {resetLabel(notice.resetsAt)}
                            {countdown !== null && <span className="ml-2 tabular-nums text-muted" data-testid="usage-countdown">in {countdown}</span>}
                        </p>
                    )}
                    <div className="mt-3 flex flex-wrap gap-2 empty:hidden">
                        {accountSwitch !== undefined && <SwitchAccountButtons accountSwitch={accountSwitch} switching={switching} />}
                        {!readonly && (
                            <button
                                type="button"
                                className={SECONDARY}
                                disabled={isChecking || switching.pendingId !== null}
                                onClick={() => router.post(check.url(threadId), {}, { preserveScroll: true, onStart: () => setIsSending(true), onFinish: () => setIsSending(false) })}
                                data-testid="usage-limit-check"
                            >
                                {isChecking && <Loader2 size={13} className="animate-spin motion-reduce:animate-none" aria-hidden />}
                                {isChecking ? 'Checking…' : 'Check again'}
                            </button>
                        )}
                        {accountSwitch === undefined && notice.startOnOwnAccountUrl !== null && (
                            <Link href={notice.startOnOwnAccountUrl} className={SECONDARY} data-testid="usage-limit-new-thread">
                                Start a new thread on another account
                            </Link>
                        )}
                    </div>
                    {switching.failure !== null && <p className="mt-2 text-[13px] text-fail" role="alert" data-testid="switch-account-failure">{switching.failure}</p>}
                    <p className="mt-2 text-[13px] text-muted empty:hidden" role="status" data-testid="usage-limit-outcome">{outcome}</p>
                </div>
            </div>
        </div>
    );
}
