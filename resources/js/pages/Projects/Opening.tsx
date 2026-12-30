import { Head, router, usePage } from '@inertiajs/react';
import { Skeleton } from '@geocodio/console-ui';
import { useEffect, useState, type ReactNode } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { PROJECT_COLUMNS, ProjectHeading } from '@/components/projects/ProjectHeading';
import { AppLayout } from '@/layouts/AppLayout';
import type { ProjectRef } from '@/types/projects';
import type { PageProps } from '@/types/shared';

/** What shows from the click on a project until the server has answered: its name, and room for its parts. */
export default function Opening() {
    const { project } = usePage<PageProps<{ project: ProjectRef }>>().props;
    const [hasFailed, setHasFailed] = useState(false);

    useEffect(() => {
        const stops = [router.on('networkError', () => setHasFailed(true)), router.on('httpException', () => setHasFailed(true))];

        // Back and forward show this page without a load of its own.
        const timer = window.setTimeout(() => setHasFailed(true), 15_000);

        return () => {
            stops.forEach((stop) => stop());
            window.clearTimeout(timer);
        };
    }, []);

    const retry = () => {
        setHasFailed(false);
        router.visit(window.location.href, { replace: true });
    };

    return (
        <div className="min-h-0 flex-1 overflow-y-auto" data-testid="project-opening" aria-busy={!hasFailed}>
            <Head title={project.name} />
            <ProjectHeading project={project}>
                <Skeleton className="mt-5 h-13 w-full rounded-card" />
            </ProjectHeading>
            {hasFailed ? (
                <div className="mx-auto max-w-[1120px] px-4 pt-6 sm:px-6"><JobFailure title="Could not open this project" message="Check your connection and try again." onRetry={retry} /></div>
            ) : (
                <div className={PROJECT_COLUMNS}>
                    <span role="status" className="sr-only">Opening the project…</span>
                    <div className="grid content-start gap-3">
                        <Skeleton className="h-4 w-40" />
                        {[0, 1, 2].map((index) => <Skeleton key={index} className="h-14 w-full" />)}
                    </div>
                    <div className="grid content-start gap-3">
                        <Skeleton className="h-4 w-20" />
                        <div className="grid grid-cols-2 gap-3">{[0, 1, 2, 3].map((index) => <Skeleton key={index} className="h-20 w-full" />)}</div>
                        <Skeleton className="mt-6 h-3 w-full" />
                        <Skeleton className="h-3 w-3/4" />
                    </div>
                </div>
            )}
        </div>
    );
}

Opening.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
