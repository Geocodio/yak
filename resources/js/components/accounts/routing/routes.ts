import type { RouteCells, RoutedAccount, RoutedRepository, RoutedWork, Routing, TeamWork } from '@/types/claudeAccounts';

export const ALL_REPOSITORIES = '*';

export const TEAM_WORK: TeamWork[] = ['reviews', 'observations', 'setup'];

export const WORK_LABEL: Record<RoutedWork, string> = { reviews: 'Reviews', observations: 'Observations', setup: 'Setup', threads: 'Your threads' };

export const ROWS_SHOWN = 8;

/** One choice in the grid, as the server stores it: null follows "All repositories". */
export type RouteChange = { repo: string; work: RoutedWork; claude_account_id: number | null };

export type RouteRow = { slug: string; cells: RouteCells; costs: RoutedRepository['costs'] | null };

export const repoLabel = (slug: string): string => (slug === ALL_REPOSITORIES ? 'All repositories' : slug);

export function rowsOf(routing: Pick<Routing, 'defaults' | 'repositories'>): RouteRow[] {
    return [{ slug: ALL_REPOSITORIES, cells: routing.defaults, costs: null }, ...routing.repositories];
}

/** Whether this person may put this work on this account. */
export function canRoute(routing: Pick<Routing, 'sharedAccountId' | 'canRouteTeamWork'>, slug: string, work: RoutedWork, account: RoutedAccount): boolean {
    if (!account.usable || !(account.isMine || account.isShared)) {
        return false;
    }

    if (work !== 'threads') {
        return routing.canRouteTeamWork;
    }

    // A person without a default account gets the shared default, so that is the only shared one to choose there.
    return slug !== ALL_REPOSITORIES || account.isMine || account.id === routing.sharedAccountId;
}

/** The account that runs this work while the routed one waits for its limit. A person who covers a shared account lends theirs to reviews and setup only. */
export function standInOf(routing: Pick<Routing, 'accounts'>, work: RoutedWork, routed: RoutedAccount | undefined): RoutedAccount | undefined {
    const standIn = routing.accounts.find((account) => account.id === routed?.standIn?.accountId);

    return work === 'threads' || (work === 'observations' && standIn?.isShared === false) ? undefined : standIn;
}

/** The grid as it looks once the server has stored the changes. */
export function withChanges(routing: Routing, changes: RouteChange[]): Routing {
    const choiceOf = (slug: string, work: RoutedWork) => changes.find((change) => change.repo === slug && change.work === work);
    const apply = (slug: string, cells: RouteCells): RouteCells => {
        const next = { ...cells };

        for (const work of Object.keys(cells) as RoutedWork[]) {
            const own = choiceOf(slug, work);
            const routeId = own ? own.claude_account_id : cells[work].routeId;
            const above = slug === ALL_REPOSITORIES ? undefined : choiceOf(ALL_REPOSITORIES, work);

            if (own || (above && routeId === null)) {
                const fallback = slug === ALL_REPOSITORIES ? routing.sharedAccountId : (above?.claude_account_id ?? (above ? routing.sharedAccountId : routing.defaults[work].accountId));
                next[work] = { routeId, accountId: routeId ?? fallback };
            }
        }

        return next;
    };

    return { ...routing, defaults: apply(ALL_REPOSITORIES, routing.defaults), repositories: routing.repositories.map((repository) => ({ ...repository, cells: apply(repository.slug, repository.cells) })) };
}

/** The changes that take these ones back; null when this person may not set the old route, such as one to another admin's account. */
export function undoOf(routing: Routing, changes: RouteChange[]): RouteChange[] | null {
    const rows = rowsOf(routing);

    const undo = changes.map(({ repo, work }) => ({ repo, work, claude_account_id: rows.find((row) => row.slug === repo)?.cells[work].routeId ?? null }));
    const isAllowed = undo.every(({ repo, work, claude_account_id: accountId }) => {
        const account = routing.accounts.find((candidate) => candidate.id === accountId);

        return accountId === null || (account !== undefined && canRoute(routing, repo, work, account));
    });

    return isAllowed ? undo : null;
}

/** The rows to show: "All repositories", then the ones that match the search, or the busiest and the ones with a route of their own. */
export function visibleRows(routing: Routing, query: string, showsAll: boolean): RouteRow[] {
    const [all, ...rest] = rowsOf(routing);
    const needle = query.trim().toLowerCase();
    const shown = needle !== ''
        ? rest.filter((row) => row.slug.toLowerCase().includes(needle))
        : rest.filter((row, index) => showsAll || index < ROWS_SHOWN || Object.values(row.cells).some((cell) => cell.routeId !== null));

    return [all, ...shown];
}

/** How many choices point at the account: each cell of all repositories, and each route of one repository. */
export function routeCount(routing: Routing, accountId: number): number {
    return rowsOf(routing).reduce((total, row) => total + Object.values(row.cells).filter((cell) => (row.slug === ALL_REPOSITORIES ? cell.accountId : cell.routeId) === accountId).length, 0);
}

/** Every team route that has to move for the account to be free of team work. */
export function teamRoutesOn(routing: Routing, accountId: number): { repo: string; work: TeamWork }[] {
    return rowsOf(routing).flatMap((row) => TEAM_WORK
        .filter((work) => row.cells[work].accountId === accountId && (row.slug === ALL_REPOSITORIES || row.cells[work].routeId === accountId))
        .map((work) => ({ repo: row.slug, work })));
}

export type StopBanner = {
    account: RoutedAccount;
    kind: 'limit' | 'secret' | 'standIn' | 'reviews';
    repos: string[];
    /** True once a new run of the stopped reviews would not stop at once again. */
    canRunReviews: boolean;
};

/** One banner per account of this person, or shared one they manage, whose team work stopped. */
export function stopBanners(routing: Routing): StopBanner[] {
    return routing.accounts.filter((account) => account.canManage).flatMap((account) => {
        const routes = teamRoutesOn(routing, account.id);
        const kind = account.standIn !== null && routes.length > 0 ? 'standIn' : account.stop !== null && routes.length > 0 ? account.stop.reason : account.stoppedReviews.length > 0 ? 'reviews' : null;

        return kind === null ? [] : [{ account, kind, repos: [...new Set(routes.map((route) => repoLabel(route.repo)))], canRunReviews: kind === 'standIn' || kind === 'reviews' }];
    });
}

export function plural(count: number, noun: string): string {
    return `${count} ${noun}${count === 1 ? '' : 's'}`;
}

export function formatMoment(iso: string): string {
    return new Date(iso).toLocaleString('en-US', { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

export function formatCost(usd: number): string {
    return usd === 0 ? '' : usd < 1 ? '<$1' : `$${Math.round(usd)}`;
}
