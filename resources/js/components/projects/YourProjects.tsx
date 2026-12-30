import { IconButton, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { ChevronRight, Plus, Search } from 'lucide-react';
import { useState } from 'react';
import { ProjectLink } from '@/components/projects/ProjectLink';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { NewProjectDialog } from '@/components/projects/ProjectNameForm';
import { index, show } from '@/routes/projects';
import type { SidebarProjects } from '@/types/projects';

const ROW = 'flex h-[30px] min-w-0 items-center gap-2.5 rounded-control px-2.5 text-[13px] focus-visible:-outline-offset-2 max-md:h-11';
const activeRow = (isActive: boolean) => (isActive ? 'bg-brand-soft' : 'hover:bg-panel-2');

/** The key that a folded "Your projects" is stored under, beside those of the thread groups. */
export const YOUR_PROJECTS_KEY = 'projects:yours';

/**
 * The projects of the person above their threads, with how many threads wait for them, and the way to all the others.
 * While the threads are grouped by project the groups name them, so only that last row stays.
 */
export function YourProjects({ projects, activePath, isFolded, onToggle, isGroupedByProject }: { projects: SidebarProjects; activePath: string; isFolded: boolean; onToggle: () => void; isGroupedByProject: boolean }) {
    const [isCreating, setIsCreating] = useState(false);
    const isActive = (id: string) => activePath === show.url(id);
    const rows = isFolded ? projects.yours.filter((project) => isActive(project.id)) : projects.yours;

    return (
        <section aria-label="Your projects" className="mb-1 flex flex-col gap-0.5 border-b border-hair pb-2" data-testid="your-projects">
            <div className="group/projects flex items-center pr-1">
                <h3 className="m-0 min-w-0 flex-1">
                    {isGroupedByProject ? (
                        <span className="block px-2.5 pt-3 pb-[5px] text-[12px] font-medium text-muted">Projects</span>
                    ) : (
                        <button type="button" aria-expanded={!isFolded} onClick={onToggle} className="group/title flex w-full items-baseline gap-1.5 rounded-control px-2.5 pt-3 pb-[5px] text-left text-[12px] font-medium text-muted hover:text-body focus-visible:text-body focus-visible:outline-none" data-testid="your-projects-toggle">
                            <span>Your projects</span>
                            <ChevronRight size={14} aria-hidden className={cn('shrink-0 self-center transition-[rotate,opacity] duration-150 motion-reduce:transition-none', !isFolded && 'rotate-90 opacity-0 group-hover/title:opacity-100 group-focus-visible/title:opacity-100 pointer-coarse:opacity-100')} />
                        </button>
                    )}
                </h3>
                <IconButton label="New project" onClick={() => setIsCreating(true)} className="mt-1 size-7 text-muted hover:text-body max-md:size-10" data-testid="new-project"><Plus size={14} aria-hidden /></IconButton>
            </div>
            {!isGroupedByProject && rows.map((project) => (
                <ProjectLink key={project.id} project={project} aria-current={isActive(project.id) ? 'page' : undefined} className={cn(ROW, 'text-body', activeRow(isActive(project.id)))} data-testid={`sidebar-project-${project.id}`}>
                    <ProjectMark tone={project.tone} size={15} />
                    <span className="min-w-0 flex-1 truncate font-medium">{project.name}</span>
                    {project.waitingCount > 0 && (
                        <span className="tnum inline-flex h-[18px] min-w-[18px] shrink-0 items-center justify-center rounded-pill bg-accent-soft px-1.5 text-[11px] font-medium text-accent-text">
                            {project.waitingCount}<span className="sr-only"> {project.waitingCount === 1 ? 'thread waits' : 'threads wait'} for you</span>
                        </span>
                    )}
                </ProjectLink>
            ))}
            {!isGroupedByProject && !isFolded && projects.openCount === 0 && (
                <button type="button" onClick={() => setIsCreating(true)} className={cn(ROW, 'cursor-pointer text-left text-muted hover:bg-panel-2 hover:text-body')} data-testid="start-first-project">Start your first project</button>
            )}
            <Link href={index.url()} aria-current={activePath === index.url() ? 'page' : undefined} className={cn(ROW, 'text-muted hover:text-body', activeRow(activePath === index.url()))} data-testid="all-projects">
                <Search size={14} className="mx-px shrink-0" aria-hidden />
                <span className="min-w-0 flex-1 truncate">All projects</span>
                {projects.openCount > 0 && <span className="tnum text-[12px]">{projects.openCount}<span className="sr-only"> open</span></span>}
            </Link>
            {isCreating && <NewProjectDialog open onOpenChange={setIsCreating} />}
        </section>
    );
}
