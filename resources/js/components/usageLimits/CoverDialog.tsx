import { Button, Dialog, cn } from '@geocodio/console-ui';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { coverUntilText, usageSummary } from '@/pages/UsageLimits/usageLimits';
import { store } from '@/routes/usage/cover';
import type { UsageAccount } from '@/types/usageLimits';

/** Lends one of the person's own accounts to a shared account at its limit: its Yak checks run there until the reset. */
export function CoverDialog({ shared, until, options, now, open, onOpenChange }: { shared: UsageAccount; until: string; options: UsageAccount[]; now: number; open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ account_id: options[0]?.id ?? 0 });
    const untilText = coverUntilText(until, now);

    useEffect(() => {
        if (open) {
            form.setData('account_id', options[0]?.id ?? 0);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const submit = () => form.post(store.url(shared.id), { preserveScroll: true, onSuccess: () => onOpenChange(false) });

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title={`Cover ${shared.name} until ${untilText}`}
            footer={
                <>
                    <Button variant="tertiary" onClick={() => onOpenChange(false)}>
                        Cancel
                    </Button>
                    <Button variant="primary" pending={form.processing} pendingLabel="Covering…" onClick={submit} data-testid="cover-submit">
                        Cover until {untilText}
                    </Button>
                </>
            }
        >
            <div className="flex flex-col gap-3.5">
                <p className="m-0 text-[13px] leading-normal text-muted">Yak checks on {shared.name} run on the account you pick until its limit resets. Threads keep waiting for the reset.</p>
                <fieldset className="m-0 flex flex-col gap-2 border-0 p-0">
                    <legend className="sr-only">Account</legend>
                    {options.map((option) => {
                        const isPicked = form.data.account_id === option.id;

                        return (
                            <label key={option.id} className={cn('flex cursor-pointer items-center gap-3 rounded-control border px-3.5 py-3', isPicked ? 'border-accent bg-accent-soft' : 'border-hair bg-panel')} data-testid="cover-option">
                                <input type="radio" name="cover-account" className="accent-[var(--accent)]" checked={isPicked} onChange={() => form.setData('account_id', option.id)} />
                                <AccountMark appearance={option} size={26} />
                                <span className="min-w-0 flex-1">
                                    <span className="block text-[13px] font-semibold">{option.name}</span>
                                    <span className="mt-0.5 block text-[12px] text-muted">{usageSummary(option, now)}</span>
                                </span>
                            </label>
                        );
                    })}
                </fieldset>
                {form.hasErrors && <p className="m-0 text-[12px] text-fail">Yak could not cover {shared.name} with this account. Reload the page and try again.</p>}
            </div>
        </Dialog>
    );
}
