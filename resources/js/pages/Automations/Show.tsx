import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ConfirmDialog, PageHeader } from '@geocodio/console-ui';
import { Copy, RotateCcw } from 'lucide-react';
import { useCallback, useMemo, useState } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { scrollToId } from '@/components/automations/board/parts';
import { Banners } from '@/components/automations/board/Banners';
import { Board } from '@/components/automations/board/Board';
import { BoardHeader } from '@/components/automations/board/BoardHeader';
import { Inspector, type SaveState } from '@/components/automations/board/Inspector';
import { LedgerSection } from '@/components/automations/board/LedgerSection';
import { MemoryLog } from '@/components/automations/board/MemoryLog';
import { MemorySection } from '@/components/automations/board/MemorySection';
import { NeedsYouStrip } from '@/components/automations/board/NeedsYou';
import { ValueSection } from '@/components/automations/board/ValueSection';
import { VersionsDialog } from '@/components/automations/board/VersionsDialog';
import { needsYou, type InspectorKey } from '@/components/automations/board/boardModel';
import { payloadOf, type CardDraft } from '@/components/automations/board/cardEdit';
import { canReplay } from '@/components/automations/board/runs';
import { AppLayout } from '@/layouts/AppLayout';
import { duplicate, index, reset, runNow, toggle, update } from '@/routes/automations';
import { update as updateBuiltIn } from '@/routes/automations/built-in';
import { show as showThread } from '@/routes/threads';
import type { AutomationBoardProps } from '@/types/automationBoard';
import type { PageProps } from '@/types/shared';
import '@/components/automations/board/board.css';

/** What a poll or a live event reloads: the parts that change while a run works. The counts, the chart and the cost wait for the next visit. */
const LIVE_PROPS = ['automation', 'runs', 'memory', 'drafts', 'suggestions', 'effects', 'automationCount'];

export default function Show(props: PageProps<AutomationBoardProps>) {
    const { automation, guardrails, memory, memoryEdits, runs, drafts, suggestions, effects, versions, options, counts, value, cost, auth } = props;
    const userId = auth.user?.id;
    const isBusy = runs.some((run) => run.state === 'running' || run.state === 'waiting');
    const [repository, setRepository] = useState(memory.repositories[0] ?? automation.repositories[0] ?? '');
    const [selectedRunId, setSelectedRunId] = useState<number | null>(null);
    // Counts the asks of the run detail to replay its run; the board starts one replay for each.
    const [replayRequest, setReplayRequest] = useState(0);
    const [openBox, setOpenBox] = useState<InspectorKey | null>(null);
    const [save, setSave] = useState<SaveState>({ status: 'idle' });
    const [isVersionsOpen, setIsVersionsOpen] = useState(false);
    const [isToggling, setIsToggling] = useState(false);
    const [isTrying, setIsTrying] = useState(false);
    const [isResetAsked, setIsResetAsked] = useState(false);
    const [isResetting, setIsResetting] = useState(false);

    // A run works: a slow poll is the fallback for the live event, a fast one follows the run to its end.
    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: LIVE_PROPS, isWaiting: false });
    usePoll(isBusy ? 8000 : 45000, { only: LIVE_PROPS });

    const needs = useMemo(() => needsYou(runs, drafts, suggestions), [runs, drafts, suggestions]);
    const selectedRun = runs.find((run) => run.id === selectedRunId) ?? runs.find(canReplay) ?? null;
    const questionRun = runs.find((run) => run.isAsking && run.threadId !== null) ?? null;
    const activeRepository = memory.repositories.includes(repository) ? repository : (memory.repositories[0] ?? repository);

    const turn = useCallback((on: boolean) => {
        setIsToggling(true);
        const options = { preserveScroll: true, onFinish: () => setIsToggling(false) };

        if (automation.builtIn !== null) {
            router.patch(updateBuiltIn.url(automation.builtIn.key), { on }, options);
        } else {
            router.post(toggle.url(automation.id), { on, revision: automation.revision }, options);
        }
    }, [automation.builtIn, automation.id, automation.revision]);

    const tryNow = useCallback(() => {
        setIsTrying(true);
        router.post(runNow.url(automation.id), { revision: automation.revision }, { preserveScroll: true, onFinish: () => setIsTrying(false) });
    }, [automation.id, automation.revision]);

    const saveChanges = useCallback((changes: CardDraft) => {
        if (Object.keys(changes).length === 0) {
            return;
        }

        router.patch(update.url(automation.id), payloadOf(changes) as never, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setSave({ status: 'saving' }),
            onSuccess: () => {
                setSave({ status: 'idle' });
                setOpenBox(null);
            },
            onError: (errors) => setSave({ status: 'failed', message: Object.values(errors)[0] ?? 'Yak refused the change.', isNetwork: false }),
            onNetworkError: () => {
                setSave({ status: 'failed', message: 'Your connection dropped before it was saved.', isNetwork: true });

                return true;
            },
            onHttpException: (response) => {
                setSave({ status: 'failed', message: `Yak answered ${response.status}. Nothing was saved.`, isNetwork: false });

                return true;
            },
        });
    }, [automation.id]);

    const open = (key: InspectorKey | null) => {
        setSave({ status: 'idle' });
        setOpenBox(key);
    };

    const editMemory = () => {
        setOpenBox(null);
        scrollToId('memory');
        // The scroll is the only movement: focus must not start a second, jumping one. Before the first line the note field stands where the editor will be.
        document.querySelector<HTMLElement>('[data-testid="memory-note"], [data-testid="memory-editor"] .cm-content')?.focus({ preventScroll: true });
    };

    const showRun = (id: number) => {
        setSelectedRunId(id);
        scrollToId('value-title');
    };

    return (
        <AppLayout>
            <Head title={automation.name} />
            <PageHeader
                crumbs={[<Link key="index" href={index.url()} className="hover:text-body hover:underline" data-testid="crumb-automations">Automations</Link>, automation.name]}
                overflow={automation.builtIn !== null && automation.canEdit ? [
                    { key: 'reset', label: "Reset to Yak's version", icon: <RotateCcw size={13} />, onSelect: () => setIsResetAsked(true), testId: 'builtin-reset' },
                    { key: 'duplicate', label: 'Duplicate as a custom automation', icon: <Copy size={13} />, onSelect: () => router.post(duplicate.url(automation.id), {}), testId: 'builtin-duplicate' },
                ] : undefined}
            />

            <div className="flex-1 overflow-auto p-4 sm:p-5">
                <div className="mx-auto flex w-full max-w-[1120px] flex-col gap-5" data-testid="automation-page" data-automation={automation.id}>
                    <section aria-label={automation.name} className="overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card" data-testid="automation-window">
                        <BoardHeader automation={automation} guardrails={guardrails} needs={needs} onToggle={turn} isToggling={isToggling} onTry={tryNow} isTrying={isTrying} onVersions={() => setIsVersionsOpen(true)} openBox={openBox} onOpen={open} />
                        <Banners automation={automation} runs={runs} onTurnOn={() => turn(true)} isToggling={isToggling} onTry={tryNow} isTrying={isTrying} onOpenRun={(run) => showRun(run.id)} onChangeWhere={() => open('where')} />
                        <NeedsYouStrip automation={automation} needs={needs} runs={runs} />
                        <div className={automation.isActive ? undefined : '[&_.ab-node]:opacity-70'} data-testid="board-wrap" data-active={automation.isActive}>
                        <Board automation={automation} guardrails={guardrails} memory={memory} counts={counts} cost={cost} repository={activeRepository} selectedRun={selectedRun} replayRequest={replayRequest} openBox={openBox} onOpen={open}>
                            {(isStacked) => <Inspector boxKey={openBox} automation={automation} guardrails={guardrails} options={options} isAdmin={auth.user?.isAdmin === true} isStacked={isStacked} save={save} onSave={saveChanges} onClose={() => open(null)} onOpen={open} onEditMemory={editMemory} questionThreadUrl={questionRun === null ? null : showThread.url(questionRun.threadId as string)} />}
                        </Board>
                        </div>
                    </section>

                    <ValueSection automation={automation} runs={runs} counts={counts} value={value} cost={cost} selectedRunId={selectedRunId} onSelectRun={setSelectedRunId} onReplay={() => setReplayRequest((count) => count + 1)} onTry={tryNow} isTrying={isTrying} />
                    <MemorySection automation={automation} memory={memory} repository={activeRepository} onRepository={setRepository} />
                    <MemoryLog automation={automation} runs={runs} edits={memoryEdits} repository={activeRepository} />
                    <LedgerSection automationId={automation.id} effects={effects} />
                </div>
            </div>

            <ConfirmDialog
                open={isResetAsked}
                onOpenChange={setIsResetAsked}
                title="Reset to Yak's version?"
                body={`${automation.name} goes back to how Yak ships it. Your changes to the card are replaced, and that saves a new version; nothing is deleted.`}
                confirmLabel="Reset"
                busy={isResetting}
                confirmTestId="builtin-reset-confirm"
                onConfirm={() => {
                    setIsResetting(true);
                    router.post(reset.url(automation.id), {}, { preserveScroll: true, onFinish: () => { setIsResetting(false); setIsResetAsked(false); } });
                }}
            />
            {isVersionsOpen && <VersionsDialog automationId={automation.id} versions={versions} canRestore={automation.canEdit} onClose={() => setIsVersionsOpen(false)} />}
        </AppLayout>
    );
}
