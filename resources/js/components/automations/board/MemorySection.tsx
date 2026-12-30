import { Button, Combobox, Dialog, Skeleton, cn } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import type { EditorView } from '@codemirror/view';
import { BookOpen, History, Lock, RotateCcw, TriangleAlert } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { CodeEditor } from '@/components/editor/CodeEditor';
import { csrfToken } from '@/lib/csrfToken';
import { formatWhen } from '@/lib/format';
import { restore as restoreMemory, show as showMemory, update as updateMemory } from '@/routes/automations/memory';
import { show as showThread } from '@/routes/threads';
import type { AutomationBoardProps } from '@/types/automationBoard';
import { DiffView } from './DiffView';
import { addNote, editorState, followSaved, readMemoryAnswer, type MemoryCurrent } from './memoryEdit.ts';
import { lockCompartment, lockExtension, memoryExtensions } from './markdownEditor.ts';
import { Alert, SectionHead } from './parts';
import { Segmented } from '@/components/connections/Segmented';
import { Fold } from '@/components/Fold';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Props = Pick<AutomationBoardProps, 'automation' | 'memory'> & { repository: string; onRepository: (slug: string) => void };

type Saving = { status: 'idle' } | { status: 'saving' } | { status: 'failed'; message: string; isNetwork: boolean };

/**
 * What the automation remembers, for one repository: the markdown file in the editor of AGENTS.md. It is read only while a run works
 * (that run saves it at its end), and a save that finds a newer version shows the difference and lets the person choose.
 */
export function MemorySection({ automation, memory, repository, onRepository }: Props) {
    const version = memory.versions[repository] ?? null;
    const saved = version?.content ?? '';
    const lock = memory.lockedBy[repository] ?? null;
    const isLocked = lock !== null || !automation.canEdit;
    const [draft, setDraft] = useState(saved);
    const [base, setBase] = useState(version?.number ?? 0);
    const [isBehind, setIsBehind] = useState(false);
    const [conflict, setConflict] = useState<MemoryCurrent | null | 'unknown'>(null);
    const [saving, setSaving] = useState<Saving>({ status: 'idle' });
    const [isHistoryOpen, setIsHistoryOpen] = useState(false);
    const [note, setNote] = useState('');
    const [hasStarted, setHasStarted] = useState(false);
    const view = useRef<EditorView | null>(null);
    const focusWhenReady = useRef(false);
    const savedRef = useRef({ repository, saved });
    const isEmpty = saved.trim() === '' && draft.trim() === '';
    const state = editorState(draft, saved, memory.limit, isLocked, saving.status === 'saving');
    const extensions = useMemo(() => memoryExtensions(isLocked), []); // oxlint-disable-line react-hooks/exhaustive-deps -- the lock changes through its compartment, not by rebuilding the editor

    // Another repository, or a version that arrived while the editor was clean, replaces the text; one that arrived under a draft only warns.
    useEffect(() => {
        const previous = savedRef.current;
        savedRef.current = { repository, saved };

        if (previous.repository !== repository) {
            setDraft(saved);
            setBase(version?.number ?? 0);
            setIsBehind(false);
            setConflict(null);
            setHasStarted(false);
            setSaving({ status: 'idle' });

            return;
        }

        if (previous.saved !== saved) {
            setDraft((current) => {
                const next = followSaved(current, previous.saved, saved);
                setIsBehind(next.isBehind);
                if (!next.isBehind) {
                    setBase(version?.number ?? 0);
                }

                return next.draft;
            });
        }
    }, [repository, saved, version?.number]);

    useEffect(() => {
        if (!isEmpty) {
            setHasStarted(true);
        }
    }, [isEmpty]);

    useEffect(() => {
        view.current?.dispatch({ effects: lockCompartment.reconfigure(lockExtension(isLocked)) });
    }, [isLocked]);

    const send = useCallback(async (content: string, baseNumber: number) => {
        setSaving({ status: 'saving' });

        try {
            const response = await fetch(updateMemory.url({ automation: automation.id, repository }), {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
                body: JSON.stringify({ base_number: baseNumber, content }),
            });
            const body: unknown = await response.json().catch(() => ({}));
            const answer = readMemoryAnswer(response.status, body);

            if (answer.kind === 'saved') {
                setSaving({ status: 'idle' });
                setConflict(null);
                setIsBehind(false);
                router.reload({ only: ['memory', 'memoryEdits', 'runs', 'automation'] });

                return;
            }

            if (answer.kind === 'conflict') {
                setSaving({ status: 'idle' });
                setConflict(answer.current ?? 'unknown');

                return;
            }

            setSaving({ status: 'failed', message: answer.message, isNetwork: false });
        } catch {
            setSaving({ status: 'failed', message: 'Could not reach Yak. Your text is still here.', isNetwork: true });
        }
    }, [automation.id, repository]);

    const take = (theirs: MemoryCurrent) => {
        setDraft(theirs.content);
        setBase(theirs.number);
        setConflict(null);
        setIsBehind(false);
    };

    const reloadTheirs = () => {
        router.reload({ only: ['memory'], onSuccess: () => setConflict(null) });
        setBase(version?.number ?? 0);
        setDraft(saved);
        setIsBehind(false);
    };

    const repositoryOptions = memory.repositories.map((slug) => ({ value: slug, label: slug.split('/').pop() ?? slug }));
    const showsNote = isEmpty && !hasStarted && lock === null && automation.canEdit;
    // The editor waits for the first line, then stays so it does not vanish when someone deletes everything they typed.
    const showsEditor = !showsNote;
    const lines = draft.split('\n').reduce((count, line) => count + Math.max(1, Math.ceil(line.length / 90)), 0);

    return (
        <section id="memory" aria-labelledby="memory-title" className="scroll-mt-16 overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="memory-section" data-locked={isLocked}>
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2.5 border-b border-hair px-4 py-3.5">
                <div className="min-w-0 flex-1 basis-64">
                    <SectionHead id="memory-title" icon={<BookOpen size={15} aria-hidden />} title="Memory" />
                    <p className="mt-0.5 text-[12.5px] leading-relaxed text-muted">Every run starts by reading this file and can change it before it ends. Write in it too: what to avoid, what to try next. Kept in Yak, never in the repository.</p>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    {memory.repositories.length > 1 && (memory.repositories.length <= 4 ? <Segmented label="Repository" value={repository} options={repositoryOptions} onChange={onRepository} /> : (
                        <div className="w-56"><Combobox aria-label="Repository" placeholder="Search for a repository" value={repository} options={memory.repositories.map((slug) => ({ value: slug, label: slug }))} onChange={(next) => next !== null && onRepository(next)} /></div>
                    ))}
                    <Button icon={<History size={13} />} onClick={() => setIsHistoryOpen(true)} data-testid="memory-history">History</Button>
                </div>
            </div>

            {lock !== null && (
                <div role="status" className="ab-rise flex items-center gap-2 border-b border-hair bg-accent-soft px-4 py-2 text-[12.5px] text-accent-text" data-testid="memory-lock">
                    <Lock size={13} aria-hidden className="shrink-0" />
                    <span><b className="font-semibold">A run is working</b> and may change this file. You can edit again when it ends.</span>
                    {lock.threadId !== null && <Link href={showThread.url(lock.threadId)} className="ml-auto whitespace-nowrap underline underline-offset-2">Open thread</Link>}
                </div>
            )}

            {isBehind && conflict === null && (
                <div className="border-b border-hair px-4 py-2.5">
                    <Alert tone="warn" title="A newer version was saved while you were editing" testId="memory-behind" actions={<><Button onClick={reloadTheirs}>Use the newer version</Button><span className="text-[12px] text-muted">Or keep going: saving then shows what differs.</span></>}>
                        Your changes are still here.
                    </Alert>
                </div>
            )}

            {conflict !== null && (
                <div className="border-b border-hair px-4 py-3" data-testid="memory-conflict">
                    <Alert
                        tone="warn"
                        role="alert"
                        icon={<TriangleAlert size={15} aria-hidden className="lead mt-0.5 shrink-0" />}
                        title={conflict === 'unknown' ? 'The memory changed while you were editing' : `${conflict.by ?? 'A run'} saved version ${conflict.number} while you were editing`}
                        actions={
                            <>
                                <Button variant="primary" onClick={() => (conflict === 'unknown' ? reloadTheirs() : take(conflict))}>Use their version</Button>
                                {conflict !== 'unknown' && <Button onClick={() => void send(draft, conflict.number)}>Keep mine and save over it</Button>}
                                <Button variant="tertiary" onClick={() => setConflict(null)}>Keep editing</Button>
                            </>
                        }
                    >
                        Nothing was lost: your text is still in the editor.
                    </Alert>
                    {conflict !== 'unknown' && <DiffView before={conflict.content} after={draft} className="mt-3" label="Their version against yours" />}
                </div>
            )}

            {showsNote && (
                <div className="border-b border-hair px-4 py-3.5" data-testid="memory-empty">
                    <p className="text-[13px]"><b className="font-semibold">Nothing remembered yet.</b> <span className="text-muted">The first run writes down what it measured and tried. You can start it off with what you already know.</span></p>
                    <form className="mt-2.5 flex gap-2" onSubmit={(event) => { event.preventDefault(); if (note.trim() !== '') { setDraft(addNote(draft, note)); setNote(''); focusWhenReady.current = true; } }}>
                        <input aria-label="Add to memory" data-testid="memory-note" value={note} onChange={(event) => setNote(event.target.value)} placeholder="Don't touch docker/, infra owns the CI images" className="h-8 min-w-0 flex-1 rounded-control border border-hair-strong bg-panel px-2.5 text-[13px] focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft" />
                        <Button type="submit" disabled={note.trim() === ''}>Add</Button>
                    </form>
                </div>
            )}

            {showsEditor && (
                <div className={cn('transition-opacity duration-300 motion-reduce:transition-none', isLocked && 'opacity-70')} style={{ height: Math.min(Math.max(lines, 6), 22) * 21 + 16 }}>
                    <CodeEditor key={repository} value={draft} onChange={setDraft} onSave={() => state.canSave && void send(draft, base)} languageExtensions={extensions} ariaLabel={`Memory for ${repository}`} data-testid="memory-editor" onReady={(next) => { view.current = next; if (next !== null && focusWhenReady.current) { focusWhenReady.current = false; next.focus(); } }} />
                </div>
            )}

            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t border-hair bg-app px-4 py-2 text-[12px] text-muted">
                <span>{version === null ? 'Not saved yet' : <>Version {version.number}, {version.by !== null ? `edited by ${version.by}` : version.runId !== null ? 'written by a run' : 'saved'} {formatWhen(version.at)}</>}</span>
                <span className={cn('tabular-nums', state.isTooLong && 'font-medium text-fail')} data-testid="memory-count">{state.countText}</span>
            </div>

            {saving.status === 'failed' && (
                <p role="alert" className="border-t border-hair px-4 py-2.5 text-[12.5px] text-fail" data-testid="memory-error">{saving.message}</p>
            )}

            <div className="flex flex-wrap items-center justify-between gap-2.5 border-t border-hair px-4 py-3">
                <span className="flex-1 basis-64 text-[12.5px] text-muted">{isLocked ? (lock === null ? 'Only the person it acts for and admins edit this.' : 'Editing unlocks when the run ends.') : state.isDirty ? 'Unsaved changes. Ctrl+S saves.' : 'The next run reads what you save here.'}</span>
                <span className="flex gap-2">
                    <Button disabled={!state.isDirty || saving.status === 'saving'} onClick={() => { setDraft(saved); setSaving({ status: 'idle' }); }}>Discard</Button>
                    <Button variant="primary" disabled={!state.canSave} pending={saving.status === 'saving'} onClick={() => void send(draft, base)} data-testid="memory-save">{saving.status === 'failed' && saving.isNetwork ? 'Try again' : 'Save'}</Button>
                </span>
            </div>

            {isHistoryOpen && <MemoryHistory automationId={automation.id} repository={repository} canRestore={automation.canEdit && lock === null} onClose={() => setIsHistoryOpen(false)} />}
        </section>
    );
}

type HistoryVersion = { id: number | null; number: number; content: string; at: string | null; by: string | null };
type History = { status: 'loading' } | { status: 'failed' } | { status: 'ready'; versions: HistoryVersion[] };

/** Every version of the file of one repository, newest first, each with its difference from the one before and a way back to it. */
function MemoryHistory({ automationId, repository, canRestore, onClose }: { automationId: string; repository: string; canRestore: boolean; onClose: () => void }) {
    const [history, setHistory] = useState<History>({ status: 'loading' });
    const [attempt, setAttempt] = useState(0);
    const [openNumber, setOpenNumber] = useState<number | null>(null);
    const entrance = useContentEntrance(history.status === 'loading');

    useEffect(() => {
        const controller = new AbortController();
        setHistory({ status: 'loading' });
        fetch(showMemory.url({ automation: automationId, repository }), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then((response) => (response.ok ? (response.json() as Promise<{ versions?: Record<string, unknown>[] }>) : Promise.reject(new Error(String(response.status)))))
            .then((body) => setHistory({ status: 'ready', versions: (body.versions ?? []).map(toHistoryVersion).sort((a, b) => b.number - a.number) }))
            .catch((error: unknown) => !(error instanceof DOMException && error.name === 'AbortError') && setHistory({ status: 'failed' }));

        return () => controller.abort();
    }, [automationId, repository, attempt]);

    const restore = (memoryVersion: number) => {
        fetch(restoreMemory.url({ automation: automationId, repository, memoryVersion }), {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        })
            .then((response) => (response.ok ? router.reload({ only: ['memory', 'memoryEdits', 'automation'], onSuccess: onClose }) : setHistory({ status: 'failed' })))
            .catch(() => setHistory({ status: 'failed' }));
    };

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()} title={`History of the memory of ${repository.split('/').pop()}`} width="w-[min(640px,100vw)]" footer={<Button onClick={onClose}>Close</Button>}>
            <div className={cn('min-h-32', entrance)} aria-live="polite" data-testid="memory-history-list">
                {history.status === 'loading' && <div className="grid gap-2" role="status" aria-label="Loading the history">{[0, 1, 2].map((i) => <Skeleton key={i} className="h-10 w-full" />)}</div>}
                {history.status === 'failed' && <Alert tone="fail" role="alert" title="Could not read the history" actions={<Button onClick={() => setAttempt((n) => n + 1)}>Try again</Button>}>Nothing was changed.</Alert>}
                {history.status === 'ready' && history.versions.length === 0 && <p className="py-6 text-center text-[13px] text-muted">No version yet.</p>}
                {history.status === 'ready' && history.versions.map((version, index) => {
                    const before = history.versions[index + 1]?.content ?? '';

                    return (
                        <div key={version.number} className="border-t border-hair first:border-t-0">
                            <div className="flex items-center gap-2 py-2 text-[13px]">
                                <button type="button" aria-expanded={openNumber === version.number} className="cursor-pointer font-medium hover:underline" onClick={() => setOpenNumber(openNumber === version.number ? null : version.number)}>Version {version.number}</button>
                                <span className="text-muted">{version.by ?? 'a run'}{version.at === null ? '' : `, ${formatWhen(version.at)}`}</span>
                                {canRestore && version.id !== null && index > 0 && (
                                    <Button className="ml-auto" variant="tertiary" icon={<RotateCcw size={12} />} onClick={() => restore(version.id as number)}>Restore</Button>
                                )}
                            </div>
                            <Fold isOpen={openNumber === version.number}>{openNumber === version.number && <DiffView before={before} after={version.content} className="mb-2" label={`Version ${version.number} against the one before`} />}</Fold>
                        </div>
                    );
                })}
            </div>
        </Dialog>
    );
}

function toHistoryVersion(raw: Record<string, unknown>): HistoryVersion {
    const createdBy = raw.created_by ?? raw.createdBy ?? raw.by;

    return {
        id: typeof raw.id === 'number' ? raw.id : null,
        number: Number(raw.number),
        content: String(raw.content ?? ''),
        at: typeof raw.created_at === 'string' ? raw.created_at : typeof raw.at === 'string' ? raw.at : typeof raw.createdAt === 'string' ? raw.createdAt : null,
        by: typeof createdBy === 'string' ? createdBy : typeof (createdBy as { name?: unknown } | null)?.name === 'string' ? (createdBy as { name: string }).name : null,
    };
}

