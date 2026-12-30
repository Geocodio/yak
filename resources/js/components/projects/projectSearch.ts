import type { LinearProjectRow, ProjectRow } from '@/types/projects';

const plain = (text: string): string => text.trim().toLocaleLowerCase();

/** Whether every word of the search is in the name, the Linear name, the number or an issue of an open thread. */
function matches(words: string[], texts: (string | null)[]): boolean {
    const haystack = plain(texts.filter((text) => text !== null).join(' '));

    return words.every((word) => haystack.includes(word));
}

export type ProjectGroups = {
    yours: ProjectRow[];
    team: ProjectRow[];
    closed: ProjectRow[];
    onlyInLinear: LinearProjectRow[];
    /** An open project has exactly the name that was typed, so there is no second one to make. */
    hasExactName: boolean;
};

/** The projects that match a search: those of the person first, then the other ones of the team, then those only in Linear. */
export function groupProjects(projects: ProjectRow[], linear: LinearProjectRow[], yourIds: string[], search: string): ProjectGroups {
    const words = plain(search).split(/\s+/).filter((word) => word !== '');
    const found = projects.filter((project) => matches(words, [project.name, project.linearName, project.linearNumber, ...project.issueKeys]));
    const open = found.filter((project) => !project.isClosed);
    const isYours = (project: ProjectRow) => project.isPinned || yourIds.includes(project.id);

    return {
        yours: open.filter(isYours),
        team: open.filter((project) => !isYours(project)),
        closed: found.filter((project) => project.isClosed),
        onlyInLinear: linear.filter((project) => matches(words, [project.name])),
        hasExactName: projects.some((project) => !project.isClosed && plain(project.name) === plain(search)),
    };
}
