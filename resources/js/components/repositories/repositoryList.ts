import type { RepositorySummary } from '@/types/repositories';

const ucfirst = (value: string): string => value.charAt(0).toUpperCase() + value.slice(1);

/** What a repository can be grouped by and filtered on: the page has every row, so it does both by itself. */
export const REPOSITORY_FIELDS = [
    { key: 'status', label: 'Status', titleOf: (repo: RepositorySummary) => (repo.isActive ? 'Active' : 'Inactive') },
    { key: 'setup', label: 'Setup', titleOf: (repo: RepositorySummary) => ucfirst(repo.setupStatus) },
    { key: 'review', label: 'Yak checks', titleOf: (repo: RepositorySummary) => (repo.prReviewEnabled ? 'Yak checks on' : 'Yak checks off') },
    { key: 'ci', label: 'CI system', titleOf: (repo: RepositorySummary) => repo.ciLabel },
];

type Field = (typeof REPOSITORY_FIELDS)[number];

/** The picked titles of each field, by the field's key. */
export type RepositoryPicks = Record<string, string[]>;

/** The server sends the active repositories first, then the default one, then by name. */
export const REPOSITORY_SORTS = { active: 'Active first', name: 'A to Z', tasks_7d: 'Most tasks this week', tasks_total: 'Most tasks' };
export type RepositorySort = keyof typeof REPOSITORY_SORTS;

const COMPARE: Record<RepositorySort, (a: RepositorySummary, b: RepositorySummary) => number> = {
    active: () => 0,
    name: (a, b) => a.slug.localeCompare(b.slug),
    tasks_7d: (a, b) => b.tasks7d - a.tasks7d,
    tasks_total: (a, b) => b.tasksTotal - a.tasksTotal,
};

/** Values of one field add up, and every field has to fit. `except` leaves one out, for the counts beside its own values. */
function fits(repo: RepositorySummary, picks: RepositoryPicks, except?: string): boolean {
    return REPOSITORY_FIELDS.every(({ key, titleOf }) => key === except || (picks[key] ?? []).length === 0 || picks[key].includes(titleOf(repo)));
}

/** The rows that fit, sorted by the groups first and then by the picked order. */
export function arrangeRepositories(repositories: RepositorySummary[], { picks, levels, sort }: { picks: RepositoryPicks; levels: Pick<Field, 'titleOf'>[]; sort: RepositorySort }): RepositorySummary[] {
    return repositories
        .filter((repo) => fits(repo, picks))
        .sort((a, b) => levels.reduce((order, { titleOf }) => order || titleOf(a).localeCompare(titleOf(b)), 0) || COMPARE[sort](a, b));
}

/** Every value of a field, with how many rows it would show given the other filters. */
export function repositoryOptions(repositories: RepositorySummary[], picks: RepositoryPicks, { key, titleOf }: Field): { key: string; label: string; count: number }[] {
    return [...new Set(repositories.map(titleOf))].sort().map((title) => ({ key: title, label: title, count: repositories.filter((repo) => titleOf(repo) === title && fits(repo, picks, key)).length }));
}
