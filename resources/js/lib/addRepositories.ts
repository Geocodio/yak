import type { AddableRepository, SetupProgressRow } from '@/types/repositories';

/** The most repositories one batch can add; the server rejects a larger batch. */
export const MAX_BATCH_SIZE = 100;

export type RepositoryFilter = 'active' | 'all' | 'selected';

const ACTIVE_WINDOW_MS = 365 * 24 * 60 * 60 * 1000;

/** A repository counts as active when it is not archived and was pushed to within the last 365 days. */
export function isActiveRepository(repository: AddableRepository, now: number): boolean {
    if (repository.archived || repository.pushedAt === null) {
        return false;
    }

    return now - Date.parse(repository.pushedAt) <= ACTIVE_WINDOW_MS;
}

function matchesSearch(repository: AddableRepository, search: string): boolean {
    const needle = search.trim().toLowerCase();

    return needle === '' || repository.name.toLowerCase().includes(needle) || (repository.description ?? '').toLowerCase().includes(needle);
}

/** The rows a filter and a search leave. The Selected filter ignores the search so a chosen row never hides. */
export function filterRepositories(repositories: AddableRepository[], filter: RepositoryFilter, search: string, selected: ReadonlySet<string>, now: number): AddableRepository[] {
    if (filter === 'selected') {
        return repositories.filter((repository) => selected.has(repository.fullName));
    }

    return repositories.filter((repository) => matchesSearch(repository, search) && (filter === 'all' || isActiveRepository(repository, now)));
}

export function filterCounts(repositories: AddableRepository[], search: string, selected: ReadonlySet<string>, now: number): Record<RepositoryFilter, number> {
    return {
        active: filterRepositories(repositories, 'active', search, selected, now).length,
        all: filterRepositories(repositories, 'all', search, selected, now).length,
        selected: filterRepositories(repositories, 'selected', search, selected, now).length,
    };
}

export function toggleSelection(selected: ReadonlySet<string>, fullName: string): Set<string> {
    const next = new Set(selected);

    if (!next.delete(fullName)) {
        next.add(fullName);
    }

    return next;
}

/** Selects every shown row, or clears them when all of them were already selected. */
export function toggleAll(selected: ReadonlySet<string>, shown: AddableRepository[]): Set<string> {
    const next = new Set(selected);
    const isAllSelected = shown.length > 0 && shown.every((repository) => next.has(repository.fullName));

    for (const repository of shown) {
        if (isAllSelected) {
            next.delete(repository.fullName);
        } else {
            next.add(repository.fullName);
        }
    }

    return next;
}

export function addButtonLabel(count: number): string {
    return count === 1 ? 'Add 1 repository' : `Add ${count} repositories`;
}

export function selectionSummary(selectedCount: number, reviewOnCount: number): string {
    if (selectedCount >= MAX_BATCH_SIZE) {
        return `${selectedCount} selected, the most one batch can add. Add these first, then pick the rest.`;
    }

    const noun = selectedCount === 1 ? 'repository' : 'repositories';

    return `${selectedCount} ${noun} selected · Yak checks on ${reviewOnCount} of ${selectedCount}`;
}

/** "1 ready · 2 running · 2 waiting", leaving out the states nobody is in. */
export function progressSummary(rows: Pick<SetupProgressRow, 'state'>[]): string {
    return (['ready', 'running', 'waiting', 'failed'] as const)
        .map((state) => [state, rows.filter((row) => row.state === state).length] as const)
        .filter(([, count]) => count > 0)
        .map(([state, count]) => `${count} ${state}`)
        .join(' · ');
}

export function addedTitle(count: number): string {
    return count === 1 ? '1 repository added' : `${count} repositories added`;
}
