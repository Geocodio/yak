import { Button, Dialog, IconButton, Menu, TextInput, cn } from '@geocodio/console-ui';
import { Head, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { Archive, Ellipsis, ExternalLink, FolderInput, Link2, Link2Off, Pencil, Pin, RefreshCw, RotateCcw, SquareCheck, Users, X } from 'lucide-react';
import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { PROJECT_COLUMNS, ProjectHeading } from '@/components/projects/ProjectHeading';
import { ProjectFiles } from '@/components/projects/ProjectFiles';
import { ProjectMenu } from '@/components/projects/ProjectMenu';
import { ProjectDecisions, ProjectInstructions } from '@/components/projects/ProjectNotes';
import { ProjectStartBox } from '@/components/projects/ProjectStartBox';
import { BringInList, ProjectThreads } from '@/components/projects/ProjectThreads';
import { dayOf } from '@/components/projects/threadsOfProject';
import { AppLayout } from '@/layouts/AppLayout';
import { clockTime } from '@/lib/format';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { close, open, pin, unpin, update } from '@/routes/projects';
import { link, retry, unlink } from '@/routes/projects/linear';
import { undo as undoOpen } from '@/routes/projects/open';
import type { ProjectPage } from '@/types/projects';
import type { PageProps } from '@/types/shared';

const DAY_MS = 86_400_000;

function Notice({ children, icon, action, testId }: { children: ReactNode; icon: ReactNode; action?: ReactNode; testId: string }) {
    return (
        <div role="status" className="mt-5 flex items-center gap-3 rounded-card border border-hair bg-panel px-4 py-3 text-[13px] text-muted max-sm:flex-wrap" data-testid={testId}>
            {icon}
            <span className="min-w-0 flex-1">{children}</span>
            {action}
        </div>
    );
}

/** Why and when it closed, in words. */
function closedWords(closed: NonNullable<ProjectPage['project']['closed']>): string {
    const isJustNow = Date.now() - Date.parse(closed.at) < 60_000;
    const day = isJustNow ? 'just now' : dayOf(closed.at) === 'Today' ? 'today' : `on ${dayOf(closed.at)}`;

    return closed.reason === 'linear_completed' ? `Completed in Linear ${day}.` : closed.reason === 'linear_canceled' ? `Canceled in Linear ${day}.` : `Closed ${day}${closed.byName === null || isJustNow ? '' : ` by ${closed.byName}`}.`;
}

function reopenedWords({ cause, byName, thread }: NonNullable<ProjectPage['project']['reopened']>): string {
    const by = byName === 'you' ? 'You' : byName;
    const title = thread === null ? 'A thread' : `"${thread.title}"`;

    return cause === 'person' ? `${by ?? 'Somebody'} opened this project again.` : cause === 'linear' ? (thread === null ? 'Linear opened this project again.' : `${title} joined through Linear and opened this project again.`) : `${title}${by === null ? '' : `, from ${byName},`} opened this project again.`;
}

function RenameDialog({ project, onClose }: { project: ProjectPage['project']; onClose: () => void }) {
    const { data, setData, patch, processing, errors } = useForm({ name: project.name });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        patch(update.url(project.id), { preserveScroll: true, onSuccess: () => { refreshThreadList(); onClose(); } });
    };

    return (
        <Dialog open onOpenChange={onClose} title="Rename the project" width="w-[400px]" data-testid="project-rename-dialog">
            <form onSubmit={submit} className="grid gap-2">
                <TextInput value={data.name} onChange={(event) => setData('name', event.target.value)} aria-label="Name" maxLength={100} autoFocus aria-invalid={errors.name !== undefined} className="h-10 max-sm:text-[16px]" data-testid="project-rename-name" />
                {errors.name !== undefined && <p role="alert" className="m-0 text-[12.5px] text-fail">{errors.name}</p>}
                <Button type="submit" variant="primary" pending={processing} disabled={data.name.trim() === ''} className="mt-1 justify-self-start max-sm:h-11" data-testid="project-rename-save">Rename</Button>
            </form>
        </Dialog>
    );
}

export default function Show(page: PageProps<ProjectPage>) {
    const { project, threads, closedThreadCount, hiddenThreadCount, linearFailingSince, isLinearConnected } = page;
    usePoll(10_000);

    const { url } = usePage();
    const [isFirstVisit, setIsFirstVisit] = useState(() => new URLSearchParams(url.split('?')[1] ?? '').get('made') === '1');
    const [isRenaming, setIsRenaming] = useState(false);
    const [isLinking, setIsLinking] = useState(false);
    const menu = useRef<HTMLSpanElement>(null);
    const { run, isPending } = useRouterAction();
    const isEmpty = threads.length + closedThreadCount + hiddenThreadCount === 0 && !project.isClosed;
    const act = (key: string, method: 'post' | 'put' | 'delete', address: string, data = {}) => run(key, method, address, data, { onSuccess: refreshThreadList });
    const reopened = project.reopened !== null && Date.now() - Date.parse(project.reopened.at) < DAY_MS ? project.reopened : null;
    const openCount = threads.length;

    const items = [
        { key: 'rename', label: 'Rename', icon: <Pencil size={14} />, onSelect: () => setIsRenaming(true), testId: 'project-menu-rename' },
        ...(project.isClosed ? [] : [{ key: 'pin', label: project.isPinned ? 'Take out of your sidebar' : 'Keep in your sidebar', icon: <Pin size={14} className={cn(project.isPinned && 'fill-current')} />, onSelect: () => act('pin', project.isPinned ? 'delete' : 'put', (project.isPinned ? unpin : pin).url(project.id)), testId: 'project-menu-pin' }]),
        ...(project.linear !== null ? [
            ...(project.linear.url === null ? [] : [{ key: 'linear', label: 'Open in Linear', icon: <ExternalLink size={14} />, onSelect: () => window.open(project.linear?.url ?? '', '_blank', 'noreferrer'), testId: 'project-menu-linear' }]),
            { key: 'unlink', label: 'Unlink from Linear', icon: <Link2Off size={14} />, onSelect: () => act('unlink', 'delete', unlink.url(project.id)), testId: 'project-menu-unlink' },
        ] : isLinearConnected ? [{ key: 'link', label: 'Link to Linear', icon: <Link2 size={14} />, onSelect: () => setIsLinking(true), testId: 'project-menu-link' }] : []),
        project.isClosed
            ? { key: 'open', label: 'Open again', icon: <RotateCcw size={14} />, dividerAbove: true, onSelect: () => act('open', 'post', open.url(project.id)), testId: 'project-menu-open' }
            : { key: 'close', label: 'Close project', icon: <Archive size={14} />, dividerAbove: true, onSelect: () => act('close', 'post', close.url(project.id)), testId: 'project-menu-close' },
    ];

    return (
        <div className="min-h-0 flex-1 overflow-y-auto" data-testid="project-page">
            <Head title={project.name} />
            {linearFailingSince !== null && (
                <div role="status" className="flex items-center gap-3 bg-warn-soft px-4 py-2.5 text-[13px] text-body sm:px-6 max-sm:flex-wrap" data-testid="project-linear-down">
                    <span aria-hidden className="size-2 shrink-0 rounded-pill bg-warn" />
                    <span className="min-w-0 flex-1"><strong className="font-semibold">Linear has not answered since {clockTime(linearFailingSince)}.</strong> Threads stay where they are. Yak catches up by itself.</span>
                    <Button variant="secondary" icon={<RefreshCw size={13} aria-hidden />} pending={isPending('retry')} onClick={() => act('retry', 'post', retry.url())} className="max-sm:h-11">Try again</Button>
                </div>
            )}
            <ProjectHeading
                project={project}
                meta={
                    <>
                        {project.linear !== null ? (
                            <a href={project.linear.url ?? undefined} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1.5 hover:text-body" title={project.linear.name ?? undefined} data-testid="project-linear"><SquareCheck size={14} aria-hidden />{project.linear.number === null ? 'In Linear' : <><span className="font-mono text-[12px]">{project.linear.number}</span> in Linear</>}</a>
                        ) : isLinearConnected && !project.isClosed && (
                            <button type="button" onClick={() => setIsLinking(true)} className="cursor-pointer font-medium text-accent-text hover:underline max-sm:min-h-11" data-testid="project-link-linear">Link to Linear</button>
                        )}
                        <span className="inline-flex items-center gap-1.5" title="Everyone on the team sees it and its threads."><Users size={14} aria-hidden />Everyone on the team</span>
                    </>
                }
                menu={
                    <span ref={menu} className="inline-flex shrink-0">
                        <Menu trigger={<Ellipsis size={16} aria-hidden />} aria-label="More for this project" align="end" items={items} className="flex size-9 cursor-pointer items-center justify-center rounded-control border border-hair bg-panel text-muted hover:text-body data-[popup-open]:text-body max-sm:size-11" data-testid="project-more" />
                        <ProjectMenu label="Link to a project in Linear" open={isLinking} onOpenChange={setIsLinking} anchor={menu} align="end" yourIds={[]} onPickLinear={(linear) => act('link', 'put', link.url(project.id), { linear_project: linear.id })} />
                    </span>
                }
            >
                {project.closed !== null ? (
                    <Notice
                        testId="project-closed"
                        icon={<Archive size={15} className="shrink-0" aria-hidden />}
                        action={<Button variant="secondary" pending={isPending('open')} onClick={() => act('open', 'post', open.url(project.id))} className="max-sm:h-11" data-testid="project-open-again">Open again</Button>}
                    >
                        <strong className="font-semibold text-body">{closedWords(project.closed)}</strong>
                        {openCount > 0 && ` ${openCount} open ${openCount === 1 ? 'thread stays' : 'threads stay'} open and in your sidebar.`} New work opens it again.
                    </Notice>
                ) : (
                    <>
                        <ProjectStartBox key={project.id} page={page} isEmpty={isEmpty} />
                        {reopened !== null && (
                            <Notice testId="project-reopened" icon={<RotateCcw size={15} className="shrink-0" aria-hidden />} action={<Button variant="secondary" pending={isPending('undo-open')} onClick={() => act('undo-open', 'post', undoOpen.url(project.id))} className="max-sm:h-11">Undo</Button>}>{reopenedWords(reopened)}</Notice>
                        )}
                        {isFirstVisit && threads.length === 1 && (
                            <Notice testId="project-made" icon={<FolderInput size={15} className="shrink-0 text-ok" aria-hidden />} action={<IconButton label="Dismiss" onClick={() => { setIsFirstVisit(false); router.replace({ url: url.split('?')[0], preserveState: true, preserveScroll: true }); }}><X size={14} aria-hidden /></IconButton>}>
                                <strong className="font-semibold text-body">"{threads[0].title}" is the first thread here.</strong> It goes on as before.{page.files.length > 0 && ` ${page.files.length === 1 ? 'Its file belongs' : 'Its files belong'} to the project now.`}
                            </Notice>
                        )}
                    </>
                )}
            </ProjectHeading>
            <div className={PROJECT_COLUMNS}>
                {isEmpty ? <BringInList projectId={project.id} /> : <ProjectThreads page={page} />}
                <div className="grid min-w-0 content-start gap-9">
                    {isEmpty && <ProjectInstructions key={project.id} project={project} isEmpty />}
                    <ProjectFiles page={page} isEmpty={isEmpty} />
                    {!isEmpty && <ProjectInstructions key={project.id} project={project} isEmpty={false} />}
                    <ProjectDecisions project={project} decisions={page.decisions} />
                </div>
            </div>
            {isRenaming && <RenameDialog project={project} onClose={() => setIsRenaming(false)} />}
        </div>
    );
}

Show.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
