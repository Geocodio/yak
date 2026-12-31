import { Link } from '@inertiajs/react';
import type { ComponentProps } from 'react';
import { show } from '@/routes/projects';
import type { ProjectRef } from '@/types/projects';

/** The page that shows from the click on a project until the server has answered. */
export const OPENING_PROJECT = 'Projects/Opening';

/** A link to a project that opens at once, with its name, and fills in when the server answers. */
export function ProjectLink({ project, ...props }: { project: ProjectRef } & Omit<ComponentProps<typeof Link>, 'href'>) {
    return (
        <Link
            {...props}
            href={show.url(project.id)}
            onBefore={(visit) => {
                if (visit.url.pathname !== window.location.pathname) {
                    visit.component = OPENING_PROJECT;
                    // The sidebar has its own live list, and Inertia asks for a part that is left out.
                    visit.pageProps = (_, { threadList, nav, ...shared }) => ({ ...shared, project });
                }
            }}
        />
    );
}
