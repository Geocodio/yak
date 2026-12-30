import { CloudOff, KeyRound } from 'lucide-react';
import { SwitchAccountButtons } from '@/components/threads/account/SwitchAccountButtons';
import { useSwitchAccount } from '@/components/threads/account/useSwitchAccount';
import type { ThreadNotice } from '@/types/threads';

export function AccountProblemCard({ notice, threadId, readonly = false }: { notice: ThreadNotice; threadId: string; readonly?: boolean }) {
    const switching = useSwitchAccount(threadId);
    const accountSwitch = readonly ? undefined : notice.accountSwitch;

    return (
        <div className="rounded-card bg-fail-soft p-4" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start gap-3">
                {notice.kind === 'push_failed' || notice.kind === 'sandbox_deleted' ? <CloudOff className="mt-0.5 size-4 shrink-0 text-fail" aria-hidden /> : <KeyRound className="mt-0.5 size-4 shrink-0 text-fail" aria-hidden />}
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">{notice.title}</p>
                    <p className="mt-1 text-[13px] text-muted">{notice.body}</p>
                    <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                        {notice.accountSettingsUrl !== null && (
                            <a href={notice.accountSettingsUrl} data-testid="thread-replace-token" className="rounded-card bg-fail px-3 py-1.5 text-[13px] font-medium text-accent-ink">
                                Replace token
                            </a>
                        )}
                        {accountSwitch !== undefined && <SwitchAccountButtons accountSwitch={accountSwitch} switching={switching} />}
                        {accountSwitch === undefined && notice.startOnOwnAccountUrl !== null && (
                            <a href={notice.startOnOwnAccountUrl} data-testid="thread-start-own-account" className="text-[13px] text-accent-text hover:underline">
                                Start a new thread on your own account
                            </a>
                        )}
                    </div>
                    {switching.failure !== null && <p className="mt-2 text-[13px] text-fail" role="alert" data-testid="switch-account-failure">{switching.failure}</p>}
                </div>
            </div>
        </div>
    );
}
