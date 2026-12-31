import { Button, Dialog, TextInput, cn } from '@geocodio/console-ui';
import { useForm } from '@inertiajs/react';
import { Users } from 'lucide-react';
import { useId, type FormEvent } from 'react';
import { ProjectMark, ProjectTerrain } from '@/components/projects/ProjectMark';
import { refreshThreadList } from '@/lib/threadStar';
import { store } from '@/routes/projects';
import { make } from '@/routes/threads/project';

type Props = {
    initialName?: string;
    /** Makes the project out of this thread. */
    threadId?: string;
    /** What went wrong before the form opened. */
    initialError?: string;
    submitLabel: string;
    hasLabel?: boolean;
    onDone?: () => void;
};

/** One field: a name is enough for a project. */
export function ProjectNameForm({ initialName = '', threadId, initialError, submitLabel, hasLabel = false, onDone }: Props) {
    const { data, setData, post, processing, errors, clearErrors } = useForm({ name: initialName });
    const error = errors.name ?? (data.name === initialName ? initialError : undefined);
    const id = useId();
    const submit = (event: FormEvent) => {
        event.preventDefault();
        post(threadId === undefined ? store.url() : make.url(threadId), { preserveScroll: true, onSuccess: () => { refreshThreadList(); onDone?.(); } });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-2 text-left" data-testid="project-name-form">
            <label htmlFor={id} className={hasLabel ? 'text-[13px] text-muted' : 'sr-only'}>What is it called?</label>
            <div className={hasLabel ? 'flex gap-2 max-sm:flex-col' : 'flex flex-col gap-2'}>
                <TextInput
                    id={id}
                    value={data.name}
                    onChange={(event) => { setData('name', event.target.value); clearErrors('name'); }}
                    placeholder="Name"
                    maxLength={100}
                    autoFocus
                    autoComplete="off"
                    aria-invalid={error !== undefined}
                    aria-describedby={error === undefined ? undefined : `${id}-error`}
                    className={cn('h-10 min-w-0 shrink-0 text-[14px] max-sm:text-[16px]', hasLabel && 'sm:flex-1')}
                    data-testid="project-name"
                />
                {hasLabel && <Button type="submit" variant="secondary" pending={processing} disabled={data.name.trim() === ''} className="h-10" data-testid="project-create">{submitLabel}</Button>}
            </div>
            {error !== undefined && <p id={`${id}-error`} role="alert" className="m-0 text-[12.5px] text-fail" data-testid="project-name-error">{error}</p>}
            {!hasLabel && (
                <>
                    <p className="m-0 flex items-center gap-1.5 text-[12.5px] text-muted"><Users size={13} aria-hidden />Everyone on the team sees it and its threads.</p>
                    <Button type="submit" variant="primary" pending={processing} disabled={data.name.trim() === ''} className="mt-1 self-start max-sm:h-11" data-testid="project-create">{submitLabel}</Button>
                </>
            )}
        </form>
    );
}

/** "New project", or "Make this thread a project" when the name of the thread is taken. */
export function NewProjectDialog({ open, onOpenChange, threadId, initialName, initialError }: { open: boolean; onOpenChange: (open: boolean) => void } & Pick<Props, 'threadId' | 'initialName' | 'initialError'>) {
    return (
        <Dialog open={open} onOpenChange={onOpenChange} title={threadId === undefined ? 'New project' : 'Make this thread a project'} width="w-[440px]" data-testid="new-project-dialog">
            <div className="relative mb-3 flex h-24 items-center justify-center overflow-hidden rounded-control bg-panel-2">
                <ProjectTerrain tone={1} className="inset-0 size-full" />
                <ProjectMark tone={1} size={34} />
            </div>
            <ProjectNameForm initialName={initialName} initialError={initialError} threadId={threadId} submitLabel="Create project" onDone={() => onOpenChange(false)} />
        </Dialog>
    );
}
