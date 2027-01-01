import { Button } from '@geocodio/console-ui';
import { useForm } from '@inertiajs/react';
import { ArrowUp, ChevronDown, FolderGit2 } from 'lucide-react';
import { useRef, type FormEvent } from 'react';
import { openNewThread } from '@/components/Sidebar';
import { startHint } from '@/components/projects/threadsOfProject';
import { RepositorySearchMenu } from '@/components/threads/start/RepositoryPicker';
import { useRouterAction } from '@/lib/useRouterAction';
import { refreshThreadList } from '@/lib/threadStar';
import { roadmap } from '@/routes/projects';
import { store } from '@/routes/threads';
import type { ProjectPage } from '@/types/projects';

const FIRST_STEPS = [
    { label: 'Ask me about the goal', text: 'Ask me about the goal of this project, a few questions at a time. Then write it down as a file for the other threads of the project.' },
    { label: 'Look at what we have today', text: 'Look at what we have today for this project, and write down what is there and what is missing. Change nothing yet.' },
];

/** One line that starts the next thread of the project. The full form is one press away, for another model, files or a sandbox. */
export function ProjectStartBox({ page, isEmpty }: { page: ProjectPage; isEmpty: boolean }) {
    const { project, start, files, decisions } = page;
    const { data, setData, post, processing, errors, clearErrors } = useForm({ repo: start.repo, mode: 'fix', description: '', project: project.id });
    const { run, isPending } = useRouterAction();
    const input = useRef<HTMLTextAreaElement>(null);
    const canStart = data.description.trim().length >= 3 && !processing;
    const submit = (event?: FormEvent) => {
        event?.preventDefault();
        if (canStart) {
            post(store.url(), { onSuccess: refreshThreadList });
        }
    };
    const slugs = start.repositories.map(({ slug }) => slug);
    const error = Object.values(errors)[0];

    return (
        <form onSubmit={submit} className="mt-5" data-testid="project-start">
            <div className="flex items-end gap-2 rounded-card border border-hair bg-panel py-2 pr-2 pl-4 shadow-card focus-within:border-hair-strong">
                <textarea
                    ref={input}
                    rows={1}
                    value={data.description}
                    onChange={(event) => { setData('description', event.target.value); clearErrors(); }}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                            event.preventDefault();
                            submit();
                        }
                    }}
                    aria-label={isEmpty ? 'What is the first thing to do?' : 'What should Yak do next?'}
                    placeholder={isEmpty ? 'What is the first thing to do?' : 'What should Yak do next?'}
                    maxLength={10000}
                    aria-invalid={error !== undefined}
                    className="field-sizing-content max-h-48 min-h-9 min-w-0 flex-1 resize-none border-0 bg-transparent py-2 text-[14.5px] leading-5 text-body outline-none placeholder:text-muted max-sm:text-[16px]"
                    data-testid="project-start-text"
                />
                <Button type="submit" variant="primary" icon={<ArrowUp size={14} aria-hidden />} disabled={!canStart} pending={processing} className="h-9 shrink-0 max-sm:h-11" data-testid="project-start-submit">Start</Button>
            </div>
            {error !== undefined && <p role="alert" className="mt-2 mb-0 px-4 text-[12.5px] text-fail" data-testid="project-start-error">{error}</p>}
            {isEmpty && (
                <div className="mt-3 flex flex-wrap gap-2" data-testid="project-first-steps">
                    {FIRST_STEPS.map(({ label, text }) => (
                        <button key={label} type="button" onClick={() => { setData('description', text); input.current?.focus(); }} className="min-h-8 cursor-pointer rounded-pill border border-hair bg-panel px-3 text-[13px] text-muted hover:border-hair-strong hover:text-body max-sm:min-h-11">{label}</button>
                    ))}
                    <button type="button" disabled={isPending('roadmap')} onClick={() => run('roadmap', 'post', roadmap.url(project.id), {}, { onSuccess: refreshThreadList })} className="min-h-8 cursor-pointer rounded-pill border border-hair bg-panel px-3 text-[13px] text-muted hover:border-hair-strong hover:text-body disabled:opacity-60 max-sm:min-h-11" data-testid="project-draw-roadmap">Draw a roadmap</button>
                </div>
            )}
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 px-4 text-[12.5px] text-muted max-sm:px-1">
                {!isEmpty && <span data-testid="project-start-hint">{startHint(files.length, project.instructions !== null, decisions.length)}</span>}
                <RepositorySearchMenu
                    label="Repository of the new thread"
                    trigger={<><FolderGit2 size={13} aria-hidden /><span className="truncate">{data.repo === start.workspace ? 'No repository' : data.repo}</span><ChevronDown size={12} aria-hidden /></>}
                    triggerClassName="inline-flex min-h-7 max-w-full cursor-pointer items-center gap-1.5 rounded-control px-1.5 text-[12.5px] text-muted hover:bg-panel-2 hover:text-body max-sm:min-h-11"
                    disabled={processing}
                    slugs={slugs}
                    value={data.repo}
                    none={{ value: start.workspace, label: 'No repository' }}
                    onPick={(repo) => setData('repo', repo)}
                />
                <button type="button" onClick={() => openNewThread({ prompt: data.description, repository: data.repo, project })} className="min-h-7 cursor-pointer rounded-control px-1.5 hover:bg-panel-2 hover:text-body max-sm:min-h-11" data-testid="project-start-more">More options</button>
            </div>
        </form>
    );
}
