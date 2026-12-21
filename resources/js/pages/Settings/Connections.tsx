import { Head, router, usePage } from '@inertiajs/react';
import { Button, ConfirmDialog, EmptyState, PageHeader } from '@geocodio/console-ui';
import { Lock, Plug, Plus } from 'lucide-react';
import { useCallback, useState, type ReactNode } from 'react';
import { FetchedSection } from '@/components/async/FetchedSection';
import { useUserActionRuns } from '@/components/async/useUserActionRuns';
import { ConnectionDialog } from '@/components/connections/ConnectionDialog';
import { ConnectionItem, YakConnectionItem } from '@/components/connections/ConnectionItem';
import { LegacyServers } from '@/components/connections/LegacyServers';
import { PeopleDialog } from '@/components/connections/PeopleDialog';
import { SignInWaitingDialog } from '@/components/connections/SignInWaitingDialog';
import { AppLayout } from '@/layouts/AppLayout';
import { destroy, signIn, update } from '@/routes/connections';
import mcp from '@/routes/mcp';
import type { ConnectionRow, ConnectionsPageProps, LegacyMcpServer } from '@/types/connections';
import type { PageProps } from '@/types/shared';

const RELOAD = ['connections', 'people', 'flash'];

function LegacyServersSkeleton() {
    return <div className="mt-3 space-y-2" aria-hidden="true"><div className="h-10 animate-pulse rounded-control bg-panel-2 motion-reduce:animate-none" /><div className="h-10 animate-pulse rounded-control bg-panel-2 motion-reduce:animate-none" /></div>;
}

export default function Connections({ connections, people, canManage, legacyServers, docsUrl }: PageProps<ConnectionsPageProps>) {
    const [openSlug, setOpenSlug] = useState<string | null>(null);
    const [isAdding, setIsAdding] = useState(false);
    const [editing, setEditing] = useState<ConnectionRow | null>(null);
    const [choosingFor, setChoosingFor] = useState<ConnectionRow | null>(null);
    const [removing, setRemoving] = useState<ConnectionRow | null>(null);
    const [removingLegacy, setRemovingLegacy] = useState<LegacyMcpServer | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const [waitingForId, setWaitingForId] = useState<string | null>(null);
    const stopWaiting = useCallback(() => setWaitingForId(null), []);
    const isDesktopSession = usePage<PageProps>().props.isDesktopSession === true;
    const { runs } = useUserActionRuns(['connections', 'legacyServers'], legacyServers.state !== 'ready');
    const removingNames = Object.entries(runs).filter(([kind, run]) => kind.startsWith('skills.mcp-remove:') && run.status === 'pending').map(([kind]) => kind.slice('skills.mcp-remove:'.length));
    const toggle = (slug: string) => setOpenSlug((current) => (current === slug ? null : slug));
    const done = () => setIsBusy(false);
    // The Mac app sends the service's sign-in page to the browser, so its page waits for the browser to finish.
    const startSignIn = (connection: ConnectionRow) => (isDesktopSession && connection.kind === 'mcp' ? setWaitingForId(connection.id) : window.location.assign(signIn.url(connection.id)));

    const savePeople = (ids: number[]) => {
        if (choosingFor === null) {
            return;
        }

        setIsBusy(true);
        router.patch(update.url(choosingFor.id), { user_ids: ids }, { preserveScroll: true, preserveState: true, only: RELOAD, onSuccess: () => setChoosingFor(null), onFinish: done });
    };

    const remove = () => {
        if (removing === null) {
            return;
        }

        setIsBusy(true);
        router.delete(destroy.url(removing.id), { preserveScroll: true, only: RELOAD, onFinish: () => { done(); setRemoving(null); } });
    };

    const removeLegacy = () => {
        if (removingLegacy === null) {
            return;
        }

        setIsBusy(true);
        router.delete(mcp.destroy.url(removingLegacy.name), { preserveScroll: true, onFinish: () => { done(); setRemovingLegacy(null); } });
    };

    return (
        <>
            <Head title="Connections" />
            <PageHeader
                crumbs={['Settings', 'Connections']}
                actions={canManage && connections.length > 0 ? <Button variant="primary" icon={<Plus size={13} />} onClick={() => setIsAdding(true)} data-testid="connection-add"><span>Add<span className="hidden sm:inline"> a connection</span></span></Button> : undefined}
            />
            <div className="min-h-0 flex-1 overflow-auto">
                <div className="mx-auto w-full max-w-[980px] px-4 py-6 sm:px-8">
                    <p className="max-w-prose text-[13px] leading-relaxed text-muted">
                        Tools and data for your threads.{' '}
                        {docsUrl !== null && <a href={docsUrl} target="_blank" rel="noopener noreferrer" className="underline underline-offset-2 hover:text-body">How connections work</a>}
                    </p>

                    {connections.length === 0 ? (
                        <div className="mt-4"><EmptyState title="No connections yet" body={canManage ? 'Add a remote MCP server and Yak can read from it in your threads.' : 'An admin can add a remote MCP server for Yak to read from.'} icon={<Plug size={20} />} action={canManage ? <Button variant="primary" icon={<Plus size={13} />} onClick={() => setIsAdding(true)} data-testid="connection-add">Add a connection</Button> : undefined} /></div>
                    ) : null}

                    <ul className="mt-4 overflow-hidden rounded-card border border-hair bg-panel shadow-card" aria-label="Connections">
                        {connections.map((connection) => (
                            <ConnectionItem key={connection.id} connection={connection} people={people} isOpen={openSlug === connection.slug} onToggle={() => toggle(connection.slug)} onEdit={() => setEditing(connection)} onRemove={() => setRemoving(connection)} onChoosePeople={() => setChoosingFor(connection)} onSignIn={() => startSignIn(connection)} />
                        ))}
                        <YakConnectionItem isOpen={openSlug === 'yak'} onToggle={() => toggle('yak')} />
                    </ul>

                    <p className="mt-3 flex items-center gap-2 text-[12px] text-faint"><Lock className="size-3.5 shrink-0" aria-hidden />Tokens of connections stay in Yak. Sandboxes never get them.</p>

                    <div className="mt-6">
                        <FetchedSection fetched={legacyServers} label="Looking for servers outside connections" skeleton={<LegacyServersSkeleton />} source="the Claude command line tool" onRetry={() => router.reload({ only: ['legacyServers'] })} testId="legacy-servers-fetched">
                            {(data) => (
                                <>
                                    {data.warning && <p className="mb-2 text-[12px] text-warn" role="status">{data.warning}</p>}
                                    <LegacyServers servers={data.servers} onRemove={setRemovingLegacy} removing={removingNames} />
                                </>
                            )}
                        </FetchedSection>
                    </div>
                </div>
            </div>

            <ConnectionDialog open={isAdding || editing !== null} onOpenChange={(open) => { if (!open) { setIsAdding(false); setEditing(null); } }} connection={editing} people={people} onSignInNeeded={startSignIn} />
            <SignInWaitingDialog connection={connections.find((connection) => connection.id === waitingForId) ?? null} onClose={stopWaiting} />
            <PeopleDialog open={choosingFor !== null} onOpenChange={(open) => !open && setChoosingFor(null)} title={`Who may use ${choosingFor?.name ?? ''}`} people={people} selectedIds={choosingFor?.personIds ?? []} isSaving={isBusy} onSave={savePeople} />
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(open) => !open && setRemoving(null)}
                title={`Remove ${removing?.name ?? ''}?`}
                body={`Yak forgets its tokens and sign-ins, and threads lose its tools on the next turn. The log of past uses goes with it.${removing?.isSensitive ? ' What threads read from it stays closed to people who may not use it.' : ''}`}
                confirmLabel="Remove"
                busy={isBusy}
                onConfirm={remove}
            />
            <ConfirmDialog
                open={removingLegacy !== null}
                onOpenChange={(open) => !open && setRemovingLegacy(null)}
                title={`Remove ${removingLegacy?.displayName ?? ''}?`}
                body="Removes the server from the shared config and clears its stored login. Threads lose its tools on their next turn."
                confirmLabel="Remove"
                busy={isBusy}
                onConfirm={removeLegacy}
            />
        </>
    );
}

Connections.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
