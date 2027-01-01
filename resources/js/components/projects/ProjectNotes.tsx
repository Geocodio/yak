import { Button, Textarea } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { Plus, X } from 'lucide-react';
import { useState, type KeyboardEvent } from 'react';
import { dayOf } from '@/components/projects/threadsOfProject';
import { useRouterAction } from '@/lib/useRouterAction';
import { update } from '@/routes/projects';
import { destroy, store } from '@/routes/projects/decisions';
import { show } from '@/routes/threads';
import type { ProjectDecision, ProjectPage } from '@/types/projects';
import type { PageProps } from '@/types/shared';

const HEADING = 'm-0 text-[14.5px] font-semibold text-body';
const FIELD = 'w-full text-[13.5px] max-sm:text-[16px]';

/** Escape closes the field, and the shortcut of every message box saves it. */
const fieldKeys = (save: () => void, close: () => void) => (event: KeyboardEvent) => {
    if (event.key === 'Escape') {
        event.stopPropagation();
        close();
    } else if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
        event.preventDefault();
        save();
    }
};

/** What every thread of the project should know. When two people write at the same time, the second one reads the first text before saving. */
export function ProjectInstructions({ project, isEmpty }: { project: ProjectPage['project']; isEmpty: boolean }) {
    const [draft, setDraft] = useState<string | null>(null);
    /** The version of the text that the draft started from. */
    const [seenAt, setSeenAt] = useState<string | null>(null);
    const [theirs, setTheirs] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const { run, isPending } = useRouterAction();
    const open = () => {
        setDraft(project.instructions ?? '');
        setSeenAt(project.instructionsChangedAt);
        setTheirs(null);
        setError(null);
    };
    const close = () => setDraft(null);
    const isOpen = draft !== null || (isEmpty && project.instructions === null);
    const save = () => {
        run('save', 'patch', update.url(project.id), { instructions: (draft ?? '').trim() === '' ? null : draft, changed_at: seenAt }, {
            preserveState: true,
            onSuccess: (page) => {
                const props = page.props as unknown as PageProps<ProjectPage>;
                if (props.flash.error) {
                    // Somebody was faster. Their text stands above the draft, and the next save replaces it.
                    setTheirs(props.project.instructions ?? '');
                    setSeenAt(props.project.instructionsChangedAt);
                } else {
                    close();
                }
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Could not save the instructions. Try again.'),
        });
    };

    return (
        <section aria-label="Instructions" data-testid="project-instructions">
            <div className="mb-1.5 flex min-h-7 items-center justify-between gap-2">
                <h2 className={HEADING}>{isEmpty && project.instructions === null ? 'Tell every thread something' : 'Instructions'}</h2>
                {!isOpen && <Button variant="tertiary" onClick={open} className="-mr-2 max-sm:h-11" data-testid="project-instructions-edit">{project.instructions === null ? 'Write' : 'Edit'}</Button>}
            </div>
            {isOpen ? (
                <div className="grid gap-2">
                    {theirs !== null && (
                        <div role="alert" className="rounded-control bg-warn-soft px-3 py-2 text-[12.5px] text-body" data-testid="project-instructions-conflict">
                            <p className="m-0 font-medium">{project.instructionsByName === null || project.instructionsByName === 'you' ? 'The text changed' : `${project.instructionsByName} changed the text`} while you wrote:</p>
                            <p className="mt-1 mb-0 max-h-40 overflow-y-auto whitespace-pre-wrap text-muted">{theirs === '' ? 'The text is empty now.' : theirs}</p>
                        </div>
                    )}
                    <Textarea value={draft ?? ''} onChange={(event) => { if (draft === null) { setSeenAt(project.instructionsChangedAt); } setDraft(event.target.value); setError(null); }} onKeyDown={fieldKeys(save, close)} autoFocus={!isEmpty} rows={isEmpty ? 3 : 6} maxLength={10000} aria-label="Instructions for every thread" placeholder="The goal, a deadline, what to leave alone" className={FIELD} data-testid="project-instructions-text" />
                    {error !== null && <p role="alert" className="m-0 text-[12.5px] text-fail">{error}</p>}
                    {draft !== null && (
                        <div className="flex gap-2">
                            <Button variant="primary" onClick={save} pending={isPending('save')} className="max-sm:h-11" data-testid="project-instructions-save">{theirs === null ? 'Save' : 'Save mine'}</Button>
                            <Button variant="tertiary" onClick={close} className="max-sm:h-11">Cancel</Button>
                        </div>
                    )}
                </div>
            ) : project.instructions === null ? (
                <p className="m-0 text-[13px] text-muted">What should every thread here know?</p>
            ) : (
                <>
                    <p className="m-0 max-h-72 overflow-y-auto text-[13px] leading-[1.55] break-words whitespace-pre-wrap text-body">{project.instructions}</p>
                    {project.instructionsChangedAt !== null && <p className="mt-1.5 mb-0 text-[12px] text-muted">{dayOf(project.instructionsChangedAt)}{project.instructionsByName !== null && `, by ${project.instructionsByName}`}</p>}
                </>
            )}
        </section>
    );
}

/** Where a decision comes from: its day, and the thread or the person. */
export function DecisionSource({ decision, className }: { decision: ProjectDecision; className?: string }) {
    return (
        <span className={className}>
            {dayOf(decision.at)}
            {decision.thread !== null ? <>, from <Link href={show.url(decision.thread.id)} className="underline-offset-2 hover:text-body hover:underline">{decision.thread.title}</Link></> : decision.isFromHiddenThread ? ', from a thread you cannot open' : decision.byName !== null && `, by ${decision.byName}`}
        </span>
    );
}

/** The decisions that every thread follows. Only a person adds one, here or under their own message in a thread. */
export function ProjectDecisions({ project, decisions }: { project: ProjectPage['project']; decisions: ProjectDecision[] }) {
    const [draft, setDraft] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const { run, isPending } = useRouterAction();
    const close = () => { setDraft(null); setError(null); };
    const save = () => {
        if ((draft ?? '').trim() === '') {
            setError('Write the decision.');

            return;
        }
        run('save', 'post', store.url(project.id), { text: (draft ?? '').trim() }, {
            preserveState: true,
            onSuccess: (page) => { if (!(page.props as unknown as PageProps).flash.error) { close(); } },
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Could not add the decision. Try again.'),
        });
    };

    return (
        <section aria-label="Decisions" data-testid="project-decisions">
            <div className="mb-1 flex min-h-7 items-center justify-between gap-2">
                <h2 className={HEADING}>Decisions</h2>
                {draft === null && !project.isClosed && <Button variant="tertiary" icon={<Plus size={13} aria-hidden />} onClick={() => setDraft('')} className="-mr-2 max-sm:h-11" data-testid="project-decision-add">Add</Button>}
            </div>
            {draft !== null && (
                <div className="mb-3 grid gap-2">
                    <Textarea value={draft} onChange={(event) => { setDraft(event.target.value); setError(null); }} onKeyDown={fieldKeys(save, close)} autoFocus rows={3} maxLength={2000} aria-label="The decision" aria-invalid={error !== null} placeholder="What did you decide?" className={FIELD} data-testid="project-decision-text" />
                    {error !== null && <p role="alert" className="m-0 text-[12.5px] text-fail">{error}</p>}
                    <div className="flex gap-2">
                        <Button variant="primary" onClick={save} pending={isPending('save')} className="max-sm:h-11" data-testid="project-decision-save">Add</Button>
                        <Button variant="tertiary" onClick={close} className="max-sm:h-11">Cancel</Button>
                    </div>
                </div>
            )}
            {decisions.length === 0 && draft === null ? (
                <p className="m-0 text-[13px] text-muted">{project.isClosed ? 'None.' : 'Nothing yet. Add one here, or keep a message of yours in a thread.'}</p>
            ) : (
                <ul className="m-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-hair">
                    {decisions.map((decision) => (
                        <li key={decision.id} className="group/decision relative py-2 pr-7" data-testid={`project-decision-${decision.id}`}>
                            <p className="m-0 text-[13px] leading-[1.5] break-words whitespace-pre-wrap text-body">{decision.text}</p>
                            <DecisionSource decision={decision} className="mt-0.5 block text-[12px] text-muted" />
                            <button type="button" aria-label={`Remove "${decision.text.slice(0, 80)}"`} title="Remove" onClick={() => router.delete(destroy.url({ project: project.id, decision: decision.id }), { preserveScroll: true })} className="absolute top-1.5 right-0 flex size-6 cursor-pointer items-center justify-center rounded-control text-muted opacity-0 group-hover/decision:opacity-100 hover:bg-panel-2 hover:text-body focus-visible:opacity-100 pointer-coarse:size-9 pointer-coarse:opacity-100" data-testid="project-decision-remove"><X size={13} aria-hidden /></button>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
