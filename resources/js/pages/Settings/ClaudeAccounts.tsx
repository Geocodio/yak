import { Deferred, Head, Link, router } from '@inertiajs/react';
import { Button, EmptyState, Skeleton } from '@geocodio/console-ui';
import { AlertTriangle, KeyRound, Plus, RefreshCw, Terminal } from 'lucide-react';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useUserActionRuns } from '@/components/async/useUserActionRuns';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import type { PaletteAction } from '@/commandPalette/types';
import { AccountCard } from '@/components/accounts/AccountCard';
import { AccountDialog, type AccountDialogMode } from '@/components/accounts/AccountDialog';
import { Card } from '@/components/accounts/AccountsSection';
import { AwakeShareCard, type AwakeShareRow } from '@/components/accounts/AwakeShareCard';
import { ConversationCard } from '@/components/accounts/ConversationCard';
import { EditAccountDialog } from '@/components/accounts/EditAccountDialog';
import { RemoveAccountDialog } from '@/components/accounts/RemoveAccountDialog';
import { RoutingGrid } from '@/components/accounts/routing/RoutingGrid';
import { FallbackCard } from '@/components/accounts/routing/FallbackCard';
import { routeCount } from '@/components/accounts/routing/routes';
import { StopBanners } from '@/components/accounts/routing/StopBanners';
import { useRouting } from '@/components/accounts/routing/useRouting';
import { TeleportSetupDialog } from '@/components/teleport/TeleportSetupDialog';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { usage } from '@/routes';
import type { PageProps } from '@/types/shared';
import type { AskAccount } from '@/types/ask';
import type { ClaudeAccount, ModelFamily, Routing } from '@/types/claudeAccounts';

type Props = PageProps<{
    accounts?: ClaudeAccount[];
    yakAccounts?: ClaudeAccount[];
    routing?: Routing;
    /** Deferred, so absent until it arrives. */
    conversation?: AskAccount;
    canManageYakAccounts: boolean;
    awakeShare: AwakeShareRow[] | null;
    models: ModelFamily[];
    docsUrl: string;
}>;

const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';

function DocsLink({ href, children }: { href: string; children: ReactNode }) {
    return <a href={href} target="_blank" rel="noreferrer" className={`whitespace-nowrap rounded-[3px] text-accent-text underline ${FOCUS}`}>{children}</a>;
}

function LoadingRows() {
    return (
        <Card className="divide-y divide-hair" role="status" aria-busy="true" aria-label="Loading accounts" data-testid="accounts-loading">
            {[0, 1, 2].map((index) => (
                <div key={index} className="flex items-center gap-3 px-4 py-3.5">
                    <Skeleton className="size-8 rounded-control" />
                    <div className="flex flex-1 flex-col gap-2"><Skeleton className="h-3.5 w-40" /><Skeleton className="h-3 w-64 max-w-full" /></div>
                    <Skeleton className="h-8 w-24" />
                </div>
            ))}
        </Card>
    );
}

function EmptyAccounts({ docsUrl, sharedName, onAdd }: { docsUrl: string; sharedName?: string; onAdd: () => void }) {
    const tiles = [
        [Terminal, 'Use your Claude subscription', 'Run one command in your terminal and paste the token. Tasks use your plan\'s limits.'],
        [KeyRound, 'Use an API key', 'Paste a key from the Anthropic Console. Anthropic bills each task as it runs.'],
    ] as const;

    return (
        <Card className="p-5" data-testid="no-accounts">
            <div className="flex flex-col gap-4">
                <div>
                    <h3 className="text-[14px] font-semibold">Run your tasks on your own Claude account</h3>
                    <p className="mt-1 max-w-[480px] text-[12.5px] leading-relaxed text-muted">Until you add one, your tasks run on {sharedName ? `the shared Yak account, ${sharedName}` : 'a shared Yak account'}. With your own account, usage counts against your plan and your teammates cannot spend it.</p>
                </div>
                <div className="grid gap-3 sm:grid-cols-2">
                    {tiles.map(([Icon, title, text]) => (
                        <button key={title} type="button" onClick={onAdd} className={`flex flex-col items-start gap-2 rounded-card border border-hair bg-panel p-3.5 text-left hover:border-hair-strong hover:bg-panel-2 ${FOCUS}`}>
                            <span className="grid size-8 place-items-center rounded-control bg-panel-2 text-muted"><Icon size={15} aria-hidden="true" /></span>
                            <span className="text-[13px] font-medium">{title}</span>
                            <span className="text-[12px] leading-snug text-muted">{text}</span>
                        </button>
                    ))}
                </div>
                <p className="text-[12px] text-muted">Secrets are checked with a test message, stored encrypted and never shown again. <DocsLink href={docsUrl}>Read how accounts work</DocsLink></p>
            </div>
        </Card>
    );
}

const ROUTING_PROPS = ['accounts', 'yakAccounts', 'routing', 'conversation'];

export default function ClaudeAccounts({ accounts, yakAccounts, routing: savedRouting, conversation, canManageYakAccounts, awakeShare, models, docsUrl }: Props) {
    const { routing, route } = useRouting(savedRouting, ROUTING_PROPS);
    const [dialog, setDialog] = useState<{ mode: AccountDialogMode; account?: ClaudeAccount } | null>(null);
    const [editing, setEditing] = useState<ClaudeAccount | null>(null);
    const [removing, setRemoving] = useState<ClaudeAccount | null>(null);
    const [armedId, setArmedId] = useState<number | null>(null);
    const [isTeleportOpen, setIsTeleportOpen] = useState(false);
    const [didLoadFail, setDidLoadFail] = useState(false);
    const { runs } = useUserActionRuns([...ROUTING_PROPS, 'setup'], [...(accounts ?? []), ...(yakAccounts ?? [])].some((account) => account.status === 'checking'));

    useEffect(() => {
        const fail = () => setDidLoadFail(true);
        const offs = [router.on('httpException', fail), router.on('networkError', fail)];

        return () => offs.forEach((off) => off());
    }, []);

    const retry = () => {
        setDidLoadFail(false);
        router.reload({ only: ROUTING_PROPS });
    };

    const rowProps = {
        models,
        runs,
        onRotate: (account: ClaudeAccount) => setDialog({ mode: 'rotate', account }),
        onEdit: setEditing,
        onRemove: setRemoving,
    };
    const hasDefault = (accounts ?? []).some((account) => account.isDefault);
    const isLoaded = accounts !== undefined && yakAccounts !== undefined && routing !== undefined;

    const actions = useMemo<PaletteAction[]>(
        () => [
            ...(isLoaded ? [{ id: 'claude-accounts-add', label: 'Add Claude account', keywords: ['new', 'token', 'subscription', 'key'], run: () => setDialog({ mode: 'add' }) }] : []),
            ...(isLoaded && canManageYakAccounts ? [{ id: 'claude-accounts-add-yak', label: 'Add Yak account', keywords: ['shared', 'admin', 'new'], run: () => setDialog({ mode: 'addSystem' }) }] : []),
        ],
        [isLoaded, canManageYakAccounts],
    );
    useCommandPaletteActions('Claude accounts', actions);

    const failedCard = (
        <Card className="p-4" data-testid="accounts-load-failed">
            <EmptyState icon={<AlertTriangle size={18} />} title="Could not load your accounts" body="Yak could not reach its server, so the list is missing. Your accounts are safe. Check your connection and try again." action={<Button variant="secondary" icon={<RefreshCw size={13} />} onClick={retry}>Try again</Button>} />
        </Card>
    );

    const coverOf = (accountId: number) => {
        const standIn = routing?.accounts.find((routed) => routed.id === accountId)?.standIn;
        const name = routing?.accounts.find((routed) => routed.id === standIn?.accountId)?.name;

        return standIn && name ? { name, until: standIn.until } : undefined;
    };

    const cards = (list: ClaudeAccount[], readOnly: boolean) => list.map((account) => (
        <AccountCard
            key={account.id}
            account={account}
            routed={routing?.accounts.find((routed) => routed.id === account.id)}
            routeCount={routing ? routeCount(routing, account.id) : 0}
            isArmed={armedId === account.id}
            onArm={(routed) => setArmedId((current) => (current === routed.id ? null : routed.id))}
            readOnly={readOnly}
            isFallback={routing?.fallbackAccountId === account.id}
            cover={coverOf(account.id)}
            {...rowProps}
        />
    ));

    return (
        <>
            <Head title="Claude accounts" />

            <div className="flex flex-col gap-7 pt-4">
                {isLoaded && <StopBanners routing={routing} only={ROUTING_PROPS} onRoute={route} onReplaceSecret={(id) => setDialog({ mode: 'rotate', account: [...accounts, ...yakAccounts].find((account) => account.id === id) })} />}

                <section className="flex flex-col gap-3" aria-labelledby="accounts-heading">
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <h3 id="accounts-heading" className="flex items-baseline gap-3 text-[14px] font-semibold">
                            Accounts
                            <span className="flex gap-3 text-[12px] font-normal"><Link href={usage.url()} className={`rounded-[3px] text-accent-text hover:underline ${FOCUS}`} data-testid="usage-link">Usage</Link><DocsLink href={docsUrl}>Docs</DocsLink></span>
                        </h3>
                        {isLoaded && (
                            <div className="flex flex-wrap gap-2">
                                {canManageYakAccounts && yakAccounts.length > 0 && <Button variant="secondary" icon={<Plus size={14} />} onClick={() => setDialog({ mode: 'addSystem' })} data-testid="add-yak-account">Add shared account</Button>}
                                {accounts.length > 0 && <Button variant="primary" icon={<Plus size={14} />} onClick={() => setDialog({ mode: 'add' })} data-testid="add-account">Add account</Button>}
                            </div>
                        )}
                    </div>
                    {didLoadFail && !isLoaded ? failedCard : (
                        <Deferred data={['accounts', 'yakAccounts', 'routing']} fallback={<LoadingRows />}>
                            {isLoaded && (
                                <div className="content-enter flex flex-col gap-3">
                                    {accounts.length === 0 && <EmptyAccounts docsUrl={docsUrl} sharedName={yakAccounts.find((account) => account.status === 'active')?.name} onAdd={() => setDialog({ mode: 'add' })} />}
                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                        {cards(accounts, false)}
                                        <div className="contents" data-testid="system-accounts">{cards(yakAccounts, !canManageYakAccounts)}</div>
                                    </div>
                                    {yakAccounts.length === 0 && <Card className="p-4"><EmptyState title="No shared account yet" body="Work nobody started, like Sentry alerts, cannot run until an admin adds one." action={canManageYakAccounts ? <Button variant="primary" icon={<Plus size={14} />} onClick={() => setDialog({ mode: 'addSystem' })} data-testid="add-yak-account">Add shared account</Button> : undefined} /></Card>}
                                </div>
                            )}
                        </Deferred>
                    )}
                </section>

                {isLoaded && conversation && <ConversationCard conversation={conversation} routing={routing} only={ROUTING_PROPS} />}

                {isLoaded && <FallbackCard routing={routing} only={ROUTING_PROPS} onAddShared={canManageYakAccounts ? () => setDialog({ mode: 'addSystem' }) : undefined} />}

                {isLoaded && routing.accounts.length > 0 && <RoutingGrid routing={routing} armed={routing.accounts.find((account) => account.id === armedId) ?? null} onDisarm={() => setArmedId(null)} onRoute={route} />}

                {awakeShare !== null && (
                    <section className="flex flex-col gap-3" aria-labelledby="awake-heading">
                        <h3 id="awake-heading" className="text-[14px] font-semibold">Awake share</h3>
                        <AwakeShareCard rows={awakeShare} />
                    </section>
                )}
            </div>

            {dialog && <AccountDialog key={`${dialog.mode}-${dialog.account?.id ?? 'new'}`} mode={dialog.mode} account={dialog.account} models={models} hasDefault={hasDefault} onClose={() => setDialog(null)} onSetUpTeleport={() => setIsTeleportOpen(true)} />}
            {isTeleportOpen && <TeleportSetupDialog open onClose={() => setIsTeleportOpen(false)} />}
            {editing && <EditAccountDialog key={editing.id} account={editing} models={models} onClose={() => setEditing(null)} />}
            <RemoveAccountDialog account={removing} onClose={() => setRemoving(null)} />
        </>
    );
}

ClaudeAccounts.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="claude-accounts">{page}</SettingsLayout></AppLayout>;
