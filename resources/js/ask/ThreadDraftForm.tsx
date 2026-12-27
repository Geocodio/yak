import { Button, Checkbox, Select, Spinner, TextInput, cn } from '@geocodio/console-ui';
import type { AskSetup } from '@/types/ask';
import { changeDraft, type ThreadDraft } from './askStore';

const KINDS = [['fix', 'Change', 'Opens a pull request'], ['research', 'Research', 'Reads and reports']] as const;

/** The thread as its readers will see it, before anybody can read it. */
export function ThreadDraftForm({ id, draft, setup, onStart, onCancel }: { id: string; draft: ThreadDraft; setup: AskSetup | null; onStart: () => void; onCancel: () => void }) {
    const repositories = setup?.repositories ?? [];
    const repository = repositories.find((candidate) => candidate.slug === draft.repo);
    const canStart = draft.title.trim() !== '' && draft.repo !== null && !draft.isStarting;

    return (
        <form
            className="mt-3 flex flex-col gap-3.5 rounded-card border border-hair bg-panel p-4 shadow-card"
            aria-label="New thread"
            data-testid="ask-draft"
            onSubmit={(event) => {
                event.preventDefault();

                if (canStart) {
                    onStart();
                }
            }}
        >
            <label className="flex flex-col gap-1 text-[12px] font-medium text-muted">
                Title
                <TextInput autoFocus value={draft.title} maxLength={120} disabled={draft.isStarting} onChange={(event) => changeDraft(id, { title: event.target.value })} data-testid="ask-draft-title" />
            </label>
            <div className="flex flex-wrap items-end gap-3">
                <div className="flex min-w-0 flex-[1_1_220px] flex-col gap-1">
                    <span className="text-[12px] font-medium text-muted">Repository</span>
                    {repositories.length === 0
                        ? <p className="text-[13px]">You can open no repository yet.</p>
                        : <Select aria-label="Repository" className="w-full" value={draft.repo} placeholder="Pick a repository" disabled={draft.isStarting} options={repositories.map(({ slug }) => ({ value: slug, label: slug }))} onChange={(repo) => changeDraft(id, { repo })} data-testid="ask-draft-repository" />}
                </div>
                <div role="group" aria-label="Kind" className="flex gap-0.5 rounded-control bg-panel-2 p-0.5">
                    {KINDS.map(([mode, label, hint]) => (
                        <button key={mode} type="button" aria-pressed={draft.mode === mode} title={hint} disabled={draft.isStarting} onClick={() => changeDraft(id, { mode })} className={cn('h-7 rounded-chip px-3 text-[12.5px] text-muted hover:text-body max-lg:h-9', draft.mode === mode && 'bg-panel font-medium text-body shadow-card')}>
                            {label}
                        </button>
                    ))}
                </div>
            </div>
            {draft.facts.length > 0 && (
                <fieldset className="flex flex-col gap-2" disabled={draft.isStarting}>
                    <legend className="mb-1.5 text-[12px] font-medium text-muted">What Yak takes along</legend>
                    {draft.facts.map((fact, index) => (
                        <Checkbox
                            key={index}
                            checked={fact.isTaken}
                            disabled={draft.isStarting}
                            label={fact.text}
                            onCheckedChange={(isTaken) => changeDraft(id, { facts: draft.facts.map((other, position) => (position === index ? { ...other, isTaken } : other)) })}
                            className={cn('ask-fact items-start text-[13px] leading-snug whitespace-pre-line break-words', !fact.isTaken && 'text-muted')}
                            data-testid="ask-draft-fact"
                        />
                    ))}
                </fieldset>
            )}
            <p className="text-[12.5px] text-muted" data-testid="ask-draft-readers">
                {setup?.isPrivateByDefault ? 'Only you can open this thread until you share it.' : 'Your team can read this thread: the title and what is ticked above. The rest of this conversation stays yours.'}
                {repository?.isPublic && ' The repository is public, so its pull request will be too.'}
            </p>
            {draft.error !== null && <p role="alert" className="rounded-control bg-fail-soft px-3 py-2 text-[12.5px]" data-testid="ask-draft-error">The thread did not start. {draft.error}</p>}
            <div className="flex gap-2">
                <Button type="submit" variant="primary" disabled={!canStart} icon={draft.isStarting ? <Spinner /> : undefined} data-testid="ask-draft-start">{draft.isStarting ? 'Starting' : draft.error === null ? 'Start thread' : 'Try again'}</Button>
                <Button type="button" variant="secondary" disabled={draft.isStarting} onClick={onCancel}>Cancel</Button>
            </div>
        </form>
    );
}
