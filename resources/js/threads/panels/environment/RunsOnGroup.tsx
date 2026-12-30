import { Loader2 } from 'lucide-react';
import { AccountName } from '@/components/accounts/AccountName';
import { nearLimit } from '@/components/threads/account/accountWords';
import { SwitchAccountMenu } from '@/components/threads/account/SwitchAccountMenu';
import { useSwitchAccount } from '@/components/threads/account/useSwitchAccount';
import { CHIP_TAG } from '@/components/threads/start/chipStyles';
import { accountNote } from '@/threads/accountNote';
import type { PanelProps } from '@/threads/panels';
import type { ThreadEnvironment } from '@/types/thread-changes';
import { OverviewGroup, RowNote } from './OverviewRow';

const LINK = 'inline-flex shrink-0 cursor-pointer items-center gap-1 text-[13px] text-accent-text hover:underline max-lg:min-h-11';

/** The Claude account the thread runs on, a warning when it is almost out, and the menu that switches it. */
export function RunsOnGroup({ thread, environment }: PanelProps & { environment: ThreadEnvironment }) {
    const { account, accountOptions, finishingAccount } = environment;
    const { switchTo, pendingId, failure } = useSwitchAccount(thread.id);
    const current = accountOptions?.find((option) => option.isCurrent);
    const warning = current === undefined ? null : nearLimit(current);
    const canGoBack = finishingAccount !== null && accountOptions?.some((option) => option.id === finishingAccount.id && option.state === 'ready') === true;
    const pendingName = accountOptions?.find((option) => option.id === pendingId)?.name;
    const note = account === null ? null : accountNote(account);

    return (
        <OverviewGroup title="Runs on" testId="overview-account">
            <div className="flex min-w-0 flex-wrap items-center gap-x-1.5 gap-y-1 text-[13px] text-body" data-testid="environment-account">
                {account === null ? <span className="text-muted">No account chosen yet</span> : <AccountName account={account} size={20} className="flex-1" />}
                {finishingAccount !== null && <span className={CHIP_TAG}>Next turn</span>}
                {accountOptions !== null && pendingId === null && <SwitchAccountMenu options={accountOptions} onPick={switchTo} label="Change" className={LINK} />}
                {warning !== null && <RowNote className="font-medium"><span className="size-[7px] shrink-0 rounded-pill bg-warn" aria-hidden />{warning}</RowNote>}
                {finishingAccount !== null && (
                    <RowNote className="flex-wrap">
                        This turn ends on {finishingAccount.name}.
                        {canGoBack && pendingId === null && (
                            <button type="button" className={LINK} onClick={() => switchTo(finishingAccount.id)} data-testid="switch-account-undo">
                                Undo
                            </button>
                        )}
                    </RowNote>
                )}
                {note !== null && <RowNote>{note}</RowNote>}
            </div>
            <p className="m-0 mt-1.5 flex items-center gap-1.5 text-[12px] text-muted empty:hidden" role="status" data-testid="switch-account-status">
                {pendingId !== null && (
                    <>
                        <Loader2 size={13} className="shrink-0 animate-spin motion-reduce:animate-none" aria-hidden />
                        Switching{pendingName === undefined ? '' : ` to ${pendingName}`}…
                    </>
                )}
                {failure !== null && <span className="text-fail">{failure}</span>}
            </p>
        </OverviewGroup>
    );
}
