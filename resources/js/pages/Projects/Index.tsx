import { Head, router, usePage } from '@inertiajs/react';
import { Badge, Button, Skeleton, cn } from '@geocodio/console-ui';
import { ChevronDown, Pin, Plus, Search, SquareCheck } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { NewProjectDialog, ProjectNameForm } from '@/components/projects/ProjectNameForm';
import { ProjectLink } from '@/components/projects/ProjectLink';
import { ProjectMark, ProjectTerrain } from '@/components/projects/ProjectMark';
import { groupProjects } from '@/components/projects/projectSearch';
import { AppLayout } from '@/layouts/AppLayout';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { pin, unpin } from '@/routes/projects';
import { use as useInYak } from '@/routes/projects/linear';
import type { LinearProjectRow, ProjectList, ProjectRow } from '@/types/projects';
import type { PageProps } from '@/types/shared';
import { shownThreadList } from '@/components/shell/useThreadList';

/** The rows of a group before "N more". A search shows all it finds. */
const SHOWN = { yours: 20, team: 20, onlyInLinear: 4, closed: 0 };

const STATUS_WORDS: Record<string, string> = { backlog: 'Backlog', planned: 'Planned', started: 'In progress', paused: 'Paused' };

function Group({ title, count, shown, isSearching, testId, children }: { title: string; count: number; shown: number; isSearching: boolean; testId: string; children: (limit: number) => ReactNode }) {
    const [isOpen, setIsOpen] = useState(false);
    const rest = isSearching || isOpen ? 0 : Math.max(0, count - shown);

    return count === 0 ? null : (
        <section aria-label={title} data-testid={testId}>
            <h2 className="mt-9 mb-1.5 flex items-baseline gap-2 text-[14.5px] font-semibold text-body">{title}<span className="tnum text-[13px] font-normal text-muted">{count}</span></h2>
            <ul className="m-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-hair">{children(count - rest)}</ul>
            {rest > 0 && (
                <button type="button" onClick={() => setIsOpen(true)} className="mt-1 inline-flex min-h-9 cursor-pointer items-center gap-1.5 rounded-control px-1 text-[13px] text-muted hover:text-body max-sm:min-h-11" data-testid={`${testId}-more`}>
                    <ChevronDown size={14} aria-hidden />{rest} more
                </button>
            )}
        </section>
    );
}

function Row({ project, waitingCount }: { project: ProjectRow; waitingCount: number }) {
    const { run, isPending } = useRouterAction();
    const count = project.openThreadCount;
    const togglePin = () => run('pin', project.isPinned ? 'delete' : 'put', (project.isPinned ? unpin : pin).url(project.id), {}, { preserveState: true, onSuccess: refreshThreadList });

    return (
        <li className="relative flex items-center gap-3 rounded-control px-1 hover:bg-panel-2" data-testid={`project-row-${project.id}`}>
            <ProjectLink project={project} className="flex min-h-14 min-w-0 flex-1 items-center gap-3.5 rounded-control py-2 text-body">
                <ProjectMark tone={project.tone} size={20} />
                <span className="min-w-0 flex-1">
                    <span className="flex items-center gap-2"><span className="truncate text-[14px] font-medium">{project.name}</span>{project.isClosed && <Badge tone="neutral">Closed</Badge>}</span>
                    <span className="block text-[12.5px] text-muted">{count === 0 ? (project.isClosed ? 'No open threads' : 'No threads yet') : `${count} open ${count === 1 ? 'thread' : 'threads'}`}</span>
                </span>
                {waitingCount > 0 && <span className="tnum shrink-0 rounded-pill bg-accent-soft px-2.5 py-0.5 text-[12px] font-medium text-accent-text">{waitingCount} for you</span>}
                {project.linearNumber !== null && <span className="shrink-0 font-mono text-[12px] text-muted max-sm:hidden">{project.linearNumber}</span>}
            </ProjectLink>
            {!project.isClosed && (
                <Button variant="tertiary" icon={<Pin size={13} className={cn(project.isPinned && 'fill-current')} aria-hidden />} onClick={togglePin} pending={isPending('pin')} aria-pressed={project.isPinned} aria-label={`${project.isPinned ? 'Unpin' : 'Pin'} ${project.name}`} title={project.isPinned ? 'Take it out of your sidebar' : 'Keep it in your sidebar'} className="shrink-0 max-sm:h-11" data-testid="project-pin">
                    {project.isPinned ? 'Pinned' : 'Pin'}
                </Button>
            )}
        </li>
    );
}

function LinearRow({ project }: { project: LinearProjectRow }) {
    const { run, isPending } = useRouterAction();

    return (
        <li className="flex min-h-14 items-center gap-3.5 px-1 py-2" data-testid={`linear-project-${project.id}`}>
            <SquareCheck size={18} className="shrink-0 text-muted" aria-hidden />
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[14px] font-medium text-body">{project.name}</span>
                {STATUS_WORDS[project.statusType ?? ''] !== undefined && <span className="block text-[12.5px] text-muted">{STATUS_WORDS[project.statusType ?? '']}</span>}
            </span>
            <Button variant="secondary" pending={isPending('use')} onClick={() => run('use', 'post', useInYak.url(), { linear_project: project.id }, { onSuccess: refreshThreadList })} aria-label={`Use ${project.name} in Yak`} className="shrink-0 max-sm:h-11" data-testid="use-in-yak">Use in Yak</Button>
        </li>
    );
}

export default function Index({ projects, linear }: PageProps<ProjectList>) {
    const { auth, threadList } = usePage<PageProps<ProjectList>>().props;
    const [search, setSearch] = useState('');
    const [isCreating, setIsCreating] = useState(false);
    const isLinearLoading = linear !== null && linear.data === null && linear.state !== 'unreachable';
    useLiveProps({ channel: linear !== null && auth.user ? `user.${auth.user.id}` : null, props: ['linear', 'projects'], isWaiting: isLinearLoading || linear?.state === 'refreshing' });

    const sidebar = (threadList ?? shownThreadList())?.projects?.yours ?? [];
    const waiting = new Map(sidebar.map((project) => [project.id, project.waitingCount]));
    const name = search.trim();
    const isSearching = name !== '';
    const groups = groupProjects(projects, linear?.data ?? [], sidebar.map((project) => project.id), search);
    const hasOpenMatch = groups.yours.length + groups.team.length + groups.onlyInLinear.length > 0;
    const retry = () => router.reload({ only: ['linear'], data: { retry: 1 }, preserveUrl: true });
    const rows = (list: ProjectRow[]) => (limit: number) => list.slice(0, limit).map((project) => <Row key={project.id} project={project} waitingCount={waiting.get(project.id) ?? 0} />);

    if (projects.length === 0 && (linear === null || linear.data?.length === 0)) {
        return (
            <div className="relative flex min-h-0 flex-1 items-center justify-center overflow-y-auto px-4 py-10" data-testid="projects-first">
                <Head title="Projects" />
                <ProjectTerrain tone={0} className="inset-0 size-full opacity-60" />
                <div className="relative w-full max-w-[420px] text-center">
                    <h1 className="m-0 text-[28px] font-semibold tracking-[-0.02em] text-balance text-body max-sm:text-[24px]">Start your first project</h1>
                    <p className="mt-2 mb-7 text-[14px] text-muted">Its threads share files, instructions and decisions.</p>
                    <ProjectNameForm submitLabel="Create" hasLabel />
                </div>
            </div>
        );
    }

    return (
        <div className="min-h-0 flex-1 overflow-y-auto" data-testid="projects-page">
            <Head title="Projects" />
            <div className="mx-auto w-full max-w-[804px] px-4 pt-9 pb-16 sm:px-6">
                <div className="flex items-center justify-between gap-3">
                    <h1 className="m-0 text-[26px] font-semibold tracking-[-0.02em] text-body">Projects</h1>
                    <Button variant="secondary" icon={<Plus size={14} aria-hidden />} onClick={() => setIsCreating(true)} className="max-sm:h-11" data-testid="projects-new">New project</Button>
                </div>
                <label className="mt-5 flex h-11 items-center gap-3 rounded-card border border-hair bg-panel px-3.5 text-muted focus-within:border-hair-strong">
                    <Search size={16} className="shrink-0" aria-hidden />
                    <input type="search" value={search} onChange={(event) => setSearch(event.target.value)} aria-label="Find a project by name or number" placeholder="Find a project by name or number" maxLength={100} autoComplete="off" className="min-w-0 flex-1 border-0 bg-transparent text-[14px] text-body outline-none placeholder:text-muted max-sm:text-[16px]" data-testid="projects-search" />
                </label>

                <Group title="Yours" count={groups.yours.length} shown={SHOWN.yours} isSearching={isSearching} testId="projects-yours">{rows(groups.yours)}</Group>
                <Group title={groups.yours.length > 0 ? 'Other projects of the team' : 'Projects of the team'} count={groups.team.length} shown={SHOWN.team} isSearching={isSearching} testId="projects-team">{rows(groups.team)}</Group>
                <Group title="Only in Linear" count={groups.onlyInLinear.length} shown={SHOWN.onlyInLinear} isSearching={isSearching} testId="projects-linear">{(limit) => groups.onlyInLinear.slice(0, limit).map((project) => <LinearRow key={project.id} project={project} />)}</Group>

                {isSearching && !hasOpenMatch && !isLinearLoading && (
                    <div className="mt-14 mb-6 flex flex-col items-center gap-3.5 text-center" role="status" data-testid="projects-no-match">
                        <p className="m-0 max-w-full text-[14.5px] font-semibold break-words text-body">No open project matches "{name}"</p>
                        <Button variant="secondary" icon={<Plus size={14} aria-hidden />} onClick={() => setIsCreating(true)} className="max-w-full max-sm:h-11" data-testid="projects-new-named">New project "{name}"</Button>
                    </div>
                )}

                {isLinearLoading && (
                    <section aria-label="Only in Linear" className="mt-9" data-testid="projects-linear-loading">
                        <p role="status" className="m-0 text-[13px] text-muted">Asking Linear for its projects…</p>
                        {[0, 1, 2].map((index) => <Skeleton key={index} className="mt-3 h-10 w-full" />)}
                    </section>
                )}
                {linear?.state === 'unreachable' && (
                    <div role="status" className="mt-8 flex items-center gap-3 rounded-card border border-hair bg-panel px-4 py-3 text-[13px] text-muted max-sm:flex-wrap" data-testid="projects-linear-down">
                        <span className="min-w-0 flex-1"><strong className="font-semibold text-body">Linear does not answer.</strong> {linear.data === null ? 'Projects that are only in Linear are missing here.' : 'Its newest projects can be missing here.'}</span>
                        <Button variant="secondary" onClick={retry} className="max-sm:h-11" data-testid="projects-linear-retry">Try again</Button>
                    </div>
                )}

                <Group title="Closed" count={groups.closed.length} shown={SHOWN.closed} isSearching={isSearching} testId="projects-closed">{rows(groups.closed)}</Group>
            </div>
            {isCreating && <NewProjectDialog open onOpenChange={setIsCreating} initialName={isSearching && !groups.hasExactName ? name : ''} />}
        </div>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
