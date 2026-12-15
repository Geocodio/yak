import { Head, router, usePoll } from '@inertiajs/react';
import { ConfirmDialog, PageHeader } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { AutomationEditDialog } from '@/components/automations/AutomationEditDialog';
import { AutomationItem } from '@/components/automations/AutomationItem';
import { AutomationPromptBox } from '@/components/automations/AutomationPromptBox';
import { BuiltInItem } from '@/components/automations/BuiltInItem';
import { CallAddressCard } from '@/components/automations/CallAddressCard';
import { DraftCard } from '@/components/automations/DraftCard';
import { NameOnlyItem } from '@/components/automations/NameOnlyItem';
import { RunHistoryDialog } from '@/components/automations/RunHistoryDialog';
import { RunLegend } from '@/components/automations/RunStrip';
import { AppLayout } from '@/layouts/AppLayout';
import { destroy, runs as runsRoute } from '@/routes/automations';
import { runs as builtInRunsRoute } from '@/routes/automations/built-in';
import type { AutomationsPageProps } from '@/types/automations';
import type { PageProps } from '@/types/shared';

export default function Index({ automations, picker, teamAccountIds, repositories, publicRepositories, connections, people, builtIns, callUrl }: PageProps<AutomationsPageProps>) {
    // Runs arrive while the page is open; a partial reload keeps open dialogs and what is typed.
    usePoll(15000, { only: ['automations', 'builtIns'] });

    const [editingId, setEditingId] = useState<string | null>(null);
    const [historyId, setHistoryId] = useState<string | null>(null);
    const [builtInHistoryId, setBuiltInHistoryId] = useState<string | null>(null);
    const [discardId, setDiscardId] = useState<string | null>(null);
    const [isDiscarding, setIsDiscarding] = useState(false);
    const readable = automations.filter((row) => !row.isNameOnly);
    const drafts = readable.filter((row) => row.isDraft);
    const settled = readable.filter((row) => !row.isDraft);
    const groups = [
        { id: 'team', title: 'Team', text: 'Everyone sees these. The person who set one up, or an admin, can change it.', rows: settled.filter((row) => !row.isPrivate) },
        { id: 'private', title: 'Only me', text: 'Nobody else sees what these do or the threads they open.', rows: settled.filter((row) => row.isPrivate) },
        { id: 'others', title: 'Private to somebody else', text: 'You see the names because you are an admin. You can turn one off or delete it.', rows: automations.filter((row) => row.isNameOnly) },
    ];
    const knownDrafts = useRef(new Set(drafts.map((row) => row.id)));
    const page = { picker, teamAccountIds, connections, people, repositories };

    // A sentence that Yak could not read gives a draft with an empty name: open its form at once.
    useEffect(() => {
        for (const draft of drafts) {
            if (!knownDrafts.current.has(draft.id)) {
                knownDrafts.current.add(draft.id);
                if (draft.name.trim() === '') {
                    setEditingId(draft.id);
                }
            }
        }
    }, [drafts]);

    const editing = readable.find((row) => row.id === editingId) ?? null;
    const history = readable.find((row) => row.id === historyId) ?? null;
    const builtInHistory = builtIns.find((row) => row.id === builtInHistoryId) ?? null;
    const discarding = automations.find((row) => row.id === discardId) ?? null;
    const isDiscardingDraft = discarding !== null && !discarding.isNameOnly && discarding.isDraft;

    return (
        <AppLayout>
            <Head title="Automations" />
            <PageHeader crumbs={['Automations']} />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto w-full max-w-[980px]" data-testid="automations-page">
                    <p className="mb-4 max-w-2xl text-[13.5px] text-muted">Work that starts by itself. You get a thread only when it matters.</p>

                    <AutomationPromptBox picker={picker} teamAccountIds={teamAccountIds} repositories={repositories} publicRepositories={publicRepositories} shouldFocus={automations.length === 0} hasExamples={drafts.length === 0} hasLinear={connections.some((connection) => connection.slug === 'linear')} />

                    {callUrl !== null && <CallAddressCard url={callUrl} />}

                    {drafts.map((draft) => (
                        <DraftCard key={draft.id} row={draft} page={page} onChange={() => setEditingId(draft.id)} onDiscard={() => setDiscardId(draft.id)} />
                    ))}

                    {groups.every((group) => group.rows.length === 0) && <p className="mt-6 px-1 text-[12.5px] text-muted" data-testid="automations-empty">Nothing yet. Describe one above, or start from an example.</p>}

                    {groups.map(({ id, title, text, rows }) => rows.length > 0 && (
                        <section key={id} aria-labelledby={`${id}-automations`} className="mt-6">
                            <h2 id={`${id}-automations`} className="px-1 text-[13.5px] font-semibold text-body">{title}</h2>
                            <p className="mb-2 px-1 text-[12.5px] text-muted">{text}</p>
                            <div className="@container divide-y divide-hair overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card" data-testid={`${id}-list`}>
                                {rows.map((row) => row.isNameOnly
                                    ? <NameOnlyItem key={row.id} row={row} onDelete={() => setDiscardId(row.id)} />
                                    : <AutomationItem key={row.id} row={row} page={page} onChange={() => setEditingId(row.id)} onHistory={() => setHistoryId(row.id)} />)}
                            </div>
                        </section>
                    ))}

                    <section aria-labelledby="built-in-automations" className="mt-6">
                        <h2 id="built-in-automations" className="px-1 text-[13.5px] font-semibold text-body">Built in</h2>
                        <p className="mb-2 px-1 text-[12.5px] text-muted">Yak does these for the whole team. An admin can turn them off.</p>
                        <div className="@container divide-y divide-hair overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card" data-testid="built-in-list">
                            {builtIns.map((row) => <BuiltInItem key={row.id} row={row} onHistory={() => setBuiltInHistoryId(row.id)} />)}
                        </div>
                    </section>
                    <RunLegend />
                </div>
            </div>

            {editing !== null && <AutomationEditDialog key={editing.id} row={editing} page={page} onClose={() => setEditingId(null)} onDelete={() => { setEditingId(null); setDiscardId(editing.id); }} />}
            {history !== null && <RunHistoryDialog name={history.name} url={runsRoute.url(history.id)} onClose={() => setHistoryId(null)} />}
            {builtInHistory !== null && <RunHistoryDialog name={builtInHistory.name} url={builtInRunsRoute.url(builtInHistory.id)} onClose={() => setBuiltInHistoryId(null)} />}
            <ConfirmDialog
                open={discarding !== null}
                onOpenChange={(open) => !open && setDiscardId(null)}
                title={isDiscardingDraft ? 'Throw this draft away?' : `Delete ${discarding?.name ?? 'the automation'}?`}
                body={isDiscardingDraft ? 'Nothing has run. The draft is removed.' : 'It stops for good. The threads it already made stay.'}
                confirmLabel={isDiscardingDraft ? 'Throw it away' : 'Delete'}
                destructive
                busy={isDiscarding}
                onConfirm={() => {
                    if (discarding === null) {
                        return;
                    }
                    setIsDiscarding(true);
                    router.delete(destroy.url(discarding.id), { preserveScroll: true, onFinish: () => { setIsDiscarding(false); setDiscardId(null); } });
                }}
            />
        </AppLayout>
    );
}
