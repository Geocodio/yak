import type { ReactNode } from 'react';
import { ProjectMark, ProjectTerrain } from '@/components/projects/ProjectMark';
import type { ProjectRef } from '@/types/projects';

/** The top of the page of a project: its mark, its name and its terrain. */
export function ProjectHeading({ project, meta, menu, children }: { project: ProjectRef; meta?: ReactNode; menu?: ReactNode; children?: ReactNode }) {
    return (
        <header className="relative overflow-hidden" data-testid="project-header">
            <ProjectTerrain tone={project.tone} className="top-0 right-0 h-[136px] w-[620px] max-w-full [mask-composite:intersect] [mask-image:linear-gradient(to_right,transparent,#000_45%),linear-gradient(to_top,transparent,#000_30px)] max-sm:opacity-60" />
            <div className="relative mx-auto w-full max-w-[1120px] px-4 pt-6 sm:px-6">
                <div className="flex items-start gap-3.5">
                    <ProjectMark tone={project.tone} size={36} className="mt-0.5 max-sm:size-7" />
                    <div className="min-w-0 flex-1">
                        <h1 className="m-0 text-[26px] leading-9 font-semibold tracking-[-0.02em] break-words text-body max-sm:text-[21px] max-sm:leading-7" data-testid="project-name-title">{project.name}</h1>
                        <div className="mt-0.5 flex min-h-5 flex-wrap items-center gap-x-4 gap-y-1 text-[13px] text-muted">{meta}</div>
                    </div>
                    {menu}
                </div>
                {children}
            </div>
        </header>
    );
}

/** What the page of a project looks like while its parts are on their way. */
export const PROJECT_COLUMNS = 'mx-auto grid w-full max-w-[1120px] grid-cols-[minmax(0,1fr)] gap-x-13 gap-y-9 px-4 pt-6 pb-16 sm:px-6 lg:grid-cols-[minmax(0,1fr)_276px]';
