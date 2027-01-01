import { Link } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { claudeAccounts } from '@/routes/settings';
import type { AccountSwitch } from '@/types/threads';
import { SwitchAccountMenu } from './SwitchAccountMenu';
import type { useSwitchAccount } from './useSwitchAccount';

const PRIMARY = 'inline-flex max-w-full items-center justify-center gap-1.5 rounded-card bg-accent px-3 py-1.5 text-[13px] font-medium text-accent-ink disabled:opacity-60 max-sm:min-h-11 max-sm:w-full';
export const SECONDARY = 'inline-flex items-center justify-center gap-1.5 rounded-card border border-hair bg-panel px-3 py-1.5 text-[13px] font-medium text-body hover:bg-panel-2 disabled:text-muted max-sm:min-h-11 max-sm:w-full';

/** The way out of an account problem: move the thread to the suggested account, pick another one, or add one. */
export function SwitchAccountButtons({ accountSwitch, switching }: { accountSwitch: AccountSwitch; switching: ReturnType<typeof useSwitchAccount> }) {
    const { options, suggestedId } = accountSwitch;
    const target = options.find((option) => option.id === (switching.pendingId ?? suggestedId));
    const isPending = switching.pendingId !== null;

    if (suggestedId === null && !isPending) {
        return (
            <Link href={claudeAccounts.url()} className={SECONDARY} data-testid="switch-account-add">
                Add an account
            </Link>
        );
    }

    return (
        <>
            <button type="button" className={PRIMARY} disabled={isPending} onClick={() => suggestedId !== null && switching.switchTo(suggestedId)} data-testid="switch-account-suggested">
                {isPending && <Loader2 size={13} className="shrink-0 animate-spin motion-reduce:animate-none" aria-hidden />}
                <span className="truncate">{isPending ? `Switching to ${target?.name ?? 'the new account'}…` : `Switch to ${target?.name ?? 'another account'} and continue`}</span>
            </button>
            {!isPending && options.filter((option) => !option.isCurrent).length > 1 && <SwitchAccountMenu options={options} onPick={switching.switchTo} label="Another account" className={SECONDARY} />}
        </>
    );
}
