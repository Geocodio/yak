import { router } from '@inertiajs/react';
import { Badge, Menu, Spinner, cn, toast } from '@geocodio/console-ui';
import { ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { YakHead } from '@/ask/YakHead';
import { AccountMark } from '@/components/accounts/AccountMark';
import { Card } from '@/components/accounts/AccountsSection';
import { update } from '@/routes/settings/claude-accounts/conversation';
import type { AskAccount } from '@/types/ask';
import type { RoutedAccount, Routing } from '@/types/claudeAccounts';
import { formatMoment } from './routing/routes';

function hintOf(account: RoutedAccount): string {
    const kind = account.isShared ? 'shared' : 'yours';

    if (!account.usable) {
        return `${kind}, needs a new secret`;
    }

    return account.stop === null ? kind : `${kind}, at its limit`;
}

function problemOf(account: RoutedAccount | undefined): string | null {
    if (account === undefined) {
        return 'No Claude account is ready, so Yak cannot answer. Add an account, or ask an admin for a shared one.';
    }

    if (!account.usable) {
        return `${account.name} needs a new secret. Until then your questions get an error.`;
    }

    if (account.stop !== null) {
        return `${account.name} is at its limit${account.stop.resetsAt ? ` until ${formatMoment(account.stop.resetsAt)}` : ''}. Until then your questions get an error. Yak does not move them to another account.`;
    }

    return null;
}

/** The Claude account that answers what this person asks Yak from the palette. */
export function ConversationCard({ conversation, routing, only }: { conversation: AskAccount; routing: Routing; only: string[] }) {
    const [pending, setPending] = useState<number | undefined>(undefined);
    const [error, setError] = useState<string | null>(null);
    const accounts = routing.accounts.filter((account) => account.isShared || account.isMine);
    const chosenId = pending ?? conversation.accountId;
    const chosen = accounts.find((account) => account.id === chosenId);
    const threads = routing.accounts.find((account) => account.id === routing.defaults.threads.accountId);
    const problem = pending === undefined ? problemOf(chosen) : null;

    const save = (accountId: number, isUndo = false) => {
        const previous = conversation.accountId;
        setPending(accountId);
        setError(null);
        // The shared account is the default, so picking it follows whichever account is shared later.
        router.put(update.url(), { account_id: accountId === routing.sharedAccountId ? null : accountId }, {
            only: [...only, 'errors'],
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (!isUndo) {
                    toast.success(`${accounts.find((account) => account.id === accountId)?.name ?? 'The account'} answers your next question`, previous === null ? undefined : { action: { label: 'Undo', onClick: () => save(previous, true) } });
                }
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Could not save the account.'),
            onHttpException: () => {
                setError('Could not save the account. Try again.');

                return false;
            },
            onNetworkError: () => {
                setError('Could not reach Yak. Check your connection and try again.');

                return false;
            },
            onFinish: () => setPending(undefined),
        });
    };

    return (
        <section className="flex flex-col gap-2.5" aria-labelledby="conversation-heading" data-testid="conversation-account">
            <h3 id="conversation-heading" className="flex min-h-8 items-center text-[14px] font-semibold">Your conversation</h3>
            <Card className="overflow-hidden">
                <div className="flex flex-wrap items-center gap-x-5 gap-y-3 px-4 py-3.5">
                    <YakHead className="h-10 w-[30px] shrink-0" isStill />
                    <div className="min-w-0 flex-[1_1_240px]">
                        <p className="text-[13px] font-medium">Which account answers your quick questions?</p>
                        <p className="text-[13px] text-muted">Everything you ask with the command palette. Only you see this setting.</p>
                    </div>
                    {accounts.length > 0 && (
                        <Menu
                            align="end"
                            className="flex h-10 w-full items-center gap-2 rounded-control border border-hair-strong bg-panel pl-2 pr-2.5 text-left text-[13px] font-medium hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent sm:w-[250px]"
                            aria-label={`Account of your conversation: ${chosen?.name ?? 'none'}`}
                            data-testid="conversation-account-picker"
                            items={accounts.map((account) => ({
                                key: String(account.id),
                                label: `${account.name}  ·  ${hintOf(account)}`,
                                icon: <AccountMark appearance={account} size={18} />,
                                checked: account.id === chosenId,
                                disabled: !account.usable,
                                onSelect: () => account.id !== conversation.accountId && save(account.id),
                                testId: `conversation-account-${account.id}`,
                            }))}
                            trigger={
                                <>
                                    {chosen && <AccountMark appearance={chosen} size={22} />}
                                    <span className={cn('min-w-0 truncate', chosen === undefined && 'text-muted')}>{chosen?.name ?? 'Pick an account'}</span>
                                    {chosen?.isShared && <Badge tone="neutral">Shared</Badge>}
                                    <span className="ml-auto">{pending === undefined ? <ChevronDown size={14} className="text-muted" aria-hidden="true" /> : <Spinner />}</span>
                                </>
                            }
                        />
                    )}
                </div>
                {error !== null && <p role="alert" className="border-t border-hair bg-fail-soft px-4 py-2.5 text-[12.5px]" data-testid="conversation-account-error">{error}</p>}
                {problem !== null && <p role="status" className="border-t border-hair bg-warn-soft px-4 py-2.5 text-[12.5px]" data-testid="conversation-account-problem">{problem}</p>}
                {threads !== undefined && <p className="border-t border-hair px-4 py-2.5 text-[12.5px] text-muted">Threads you start from it run on the account of your threads, now {threads.name}.</p>}
            </Card>
        </section>
    );
}
