import { Deferred, Head, router } from '@inertiajs/react';
import { Button, ConfirmDialog, EmptyState, PageHeader } from '@geocodio/console-ui';
import { Loader2, Lock, Plug, Plus } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { ConnectionDialog } from '@/components/connections/ConnectionDialog';
import { ConnectionItem, YakConnectionItem } from '@/components/connections/ConnectionItem';
import { LegacyServers } from '@/components/connections/LegacyServers';
import { PeopleDialog } from '@/components/connections/PeopleDialog';
import { AppLayout } from '@/layouts/AppLayout';
import { destroy, update } from '@/routes/connections';
import mcp from '@/routes/mcp';
import type { ConnectionRow, ConnectionsPageProps, LegacyMcpServer } from '@/types/connections';
import type { PageProps } from '@/types/shared';

const RELOAD = ['connections', 'people', 'flash'];

export default function Connections({ connections, people, canManage, legacyServers, docsUrl }: PageProps<ConnectionsPageProps>) {
    const [openSlug, setOpenSlug] = useState<string | null>(null);
    const [isAdding, setIsAdding] = useState(false);
    const [editing, setEditing] = useState<ConnectionRow | null>(null);
    const [choosingFor, setChoosingFor] = useState<ConnectionRow | null>(null);
    const [removing, setRemoving] = useState<ConnectionRow | null>(null);
    const [removingLegacy, setRemovingLegacy] = useState<LegacyMcpServer | null>(null);
    const [isBusy, setIsBusy] = useState(false);
    const toggle = (slug: string) => setOpenSlug((current) => (current === slug ? null : slug));
    const done = () => setIsBusy(false);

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
                            <ConnectionItem key={connection.id} connection={connection} people={people} isOpen={openSlug === connection.slug} onToggle={() => toggle(connection.slug)} onEdit={() => setEditing(connection)} onRemove={() => setRemoving(connection)} onChoosePeople={() => setChoosingFor(connection)} />
                        ))}
                        <YakConnectionItem isOpen={openSlug === 'yak'} onToggle={() => toggle('yak')} />
                    </ul>

                    <p className="mt-3 flex items-center gap-2 text-[12px] text-faint"><Lock className="size-3.5 shrink-0" aria-hidden />Tokens of connections stay in Yak. Sandboxes never get them.</p>

                    <Deferred data="legacyServers" fallback={<p className="mt-6 flex items-center gap-2 text-[12px] text-faint" role="status"><Loader2 className="size-3.5 shrink-0 animate-spin motion-reduce:animate-none" aria-hidden />Looking for servers outside connections</p>}>
                        <LegacyServers servers={legacyServers ?? []} onRemove={setRemovingLegacy} />
                    </Deferred>
                </div>
            </div>

            <ConnectionDialog open={isAdding || editing !== null} onOpenChange={(open) => { if (!open) { setIsAdding(false); setEditing(null); } }} connection={editing} people={people} />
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
