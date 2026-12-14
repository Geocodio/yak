import { Head, router, usePoll } from '@inertiajs/react';
import { ConfirmDialog, PageHeader } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { AutomationEditDialog } from '@/components/automations/AutomationEditDialog';
import { AutomationItem } from '@/components/automations/AutomationItem';
import { AutomationPromptBox } from '@/components/automations/AutomationPromptBox';
import { CallAddressCard } from '@/components/automations/CallAddressCard';
import { DraftCard } from '@/components/automations/DraftCard';
import { NameOnlyItem } from '@/components/automations/NameOnlyItem';
import { RunHistoryDialog } from '@/components/automations/RunHistoryDialog';
import { RunLegend } from '@/components/automations/RunStrip';
import { SentryRow } from '@/components/automations/SentryRow';
import { AppLayout } from '@/layouts/AppLayout';
import { destroy } from '@/routes/automations';
import type { AutomationsPageProps } from '@/types/automations';
import type { PageProps } from '@/types/shared';

export default function Index({ automations, picker, repositories, publicRepositories, connections, people, sentryUrl, callUrl }: PageProps<AutomationsPageProps>) {
    // Runs arrive while the page is open; a partial reload keeps open dialogs and what is typed.
    usePoll(15000, { only: ['automations'] });

    const [editingId, setEditingId] = useState<string | null>(null);
    const [historyId, setHistoryId] = useState<string | null>(null);
    const [discardId, setDiscardId] = useState<string | null>(null);
    const [isDiscarding, setIsDiscarding] = useState(false);
    const readable = automations.filter((row) => !row.isNameOnly);
    const drafts = readable.filter((row) => row.isDraft);
    const rows = automations.filter((row) => row.isNameOnly || !row.isDraft);
    const knownDrafts = useRef(new Set(drafts.map((row) => row.id)));
    const page = { picker, connections, people, repositories };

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
    const discarding = automations.find((row) => row.id === discardId) ?? null;
    const isDiscardingDraft = discarding !== null && !discarding.isNameOnly && discarding.isDraft;

    return (
        <AppLayout>
            <Head title="Automations" />
            <PageHeader crumbs={['Automations']} />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto w-full max-w-[980px]" data-testid="automations-page">
                    <p className="mb-4 max-w-2xl text-[13.5px] text-muted">Work that starts by itself. You get a thread only when it matters.</p>

                    <AutomationPromptBox picker={picker} repositories={repositories} publicRepositories={publicRepositories} shouldFocus={automations.length === 0} hasExamples={drafts.length === 0} />

                    {callUrl !== null && <CallAddressCard url={callUrl} />}

                    {drafts.map((draft) => (
                        <DraftCard key={draft.id} row={draft} page={page} onChange={() => setEditingId(draft.id)} onDiscard={() => setDiscardId(draft.id)} />
                    ))}

                    <div className="@container mt-5 divide-y divide-hair overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card" data-testid="automation-list">
                        {rows.map((row) => row.isNameOnly
                            ? <NameOnlyItem key={row.id} row={row} onDelete={() => setDiscardId(row.id)} />
                            : <AutomationItem key={row.id} row={row} page={page} onChange={() => setEditingId(row.id)} onHistory={() => setHistoryId(row.id)} />)}
                        <SentryRow url={sentryUrl} />
                    </div>
                    {rows.length === 0 && (
                        <p className="mt-3 px-1 text-[13px] text-muted" data-testid="automations-empty">Nothing of your own yet. Describe one above, or start from an example.</p>
                    )}
                    {rows.length > 0 && <RunLegend />}
                </div>
            </div>

            {editing !== null && <AutomationEditDialog key={editing.id} row={editing} page={page} onClose={() => setEditingId(null)} onDelete={() => { setEditingId(null); setDiscardId(editing.id); }} />}
            {history !== null && <RunHistoryDialog row={history} onClose={() => setHistoryId(null)} />}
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
