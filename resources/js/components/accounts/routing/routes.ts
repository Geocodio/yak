import type { RouteCells, RoutedAccount, RoutedRepository, RoutedWork, Routing, TeamWork } from '@/types/claudeAccounts';

export const ALL_REPOSITORIES = '*';

export const TEAM_WORK: TeamWork[] = ['reviews', 'observations', 'setup'];

export const WORK_LABEL: Record<RoutedWork, string> = { reviews: 'Yak checks', observations: 'Observations', setup: 'Setup', threads: 'Your threads' };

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

/** The account that runs this work while the routed one waits for its limit. A person's own account takes no threads, and observations only as the fallback. */
export function standInOf(routing: Pick<Routing, 'accounts' | 'fallbackAccountId'>, work: RoutedWork, routed: RoutedAccount | undefined): RoutedAccount | undefined {
    const standIn = routing.accounts.find((account) => account.id === routed?.standIn?.accountId);

    return work === 'threads' || (work === 'observations' && standIn?.isShared === false && standIn.id !== routing.fallbackAccountId) ? undefined : standIn;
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
    /** The last three are about the fallback account: it runs the work, it is at its limit too, or it needs a new secret. */
    kind: 'limit' | 'secret' | 'standIn' | 'reviews' | 'fallback' | 'bothLimited' | 'fallbackBroken';
    repos: string[];
    /** True once a new run of the stopped reviews would not stop at once again. */
    canRunReviews: boolean;
};

/** One banner per account of this person, or shared one they manage, whose team work stopped. */
export function stopBanners(routing: Routing): StopBanner[] {
    return routing.accounts.filter((account) => account.canManage).flatMap((account) => {
        const routes = teamRoutesOn(routing, account.id);
        const kind = routes.length > 0 ? fallbackKind(routing, account) ?? (account.standIn !== null ? 'standIn' : account.stop?.reason) : undefined;
        const shown = kind ?? (account.stoppedReviews.length > 0 ? 'reviews' : null);

        return shown === null ? [] : [{ account, kind: shown, repos: [...new Set(routes.map((route) => repoLabel(route.repo)))], canRunReviews: shown === 'standIn' || shown === 'reviews' }];
    });
}

export function fallbackOf(routing: Pick<Routing, 'accounts' | 'fallbackAccountId'>): RoutedAccount | undefined {
    return routing.accounts.find((account) => account.id === routing.fallbackAccountId);
}

/** What the fallback account means for an account that waits for its limit, if anything. */
function fallbackKind(routing: Routing, account: RoutedAccount): 'fallback' | 'bothLimited' | 'fallbackBroken' | undefined {
    const fallback = fallbackOf(routing);
    const isCovered = account.standIn !== null && account.standIn.accountId === fallback?.id;
    const isWaiting = account.standIn === null && account.stop?.reason === 'limit';

    if (!fallback || fallback.id === account.id || !(isCovered || isWaiting)) {
        return undefined;
    }

    if (fallback.stop?.reason === 'limit') {
        return 'bothLimited';
    }

    if (!fallback.usable) {
        return 'fallbackBroken';
    }

    return isCovered ? 'fallback' : undefined;
}

/** Whether every piece of team work runs on the account, so as a fallback it would have nothing to take over. */
export function runsAllTeamWork(routing: Routing, accountId: number): boolean {
    return rowsOf(routing).every((row) => TEAM_WORK.every((work) => row.cells[work].accountId === accountId));
}

export type FallbackChoice = { account: RoutedAccount; runsAll: boolean; hasMostRoom: boolean };

/** The accounts to pick a fallback from, a person's own first, with the one that has most of its week left marked. */
export function fallbackChoices(routing: Routing): FallbackChoice[] {
    const choices = routing.accounts.filter((account) => account.isMine || account.isShared).sort((a, b) => Number(a.isShared) - Number(b.isShared)).map((account) => ({ account, runsAll: runsAllTeamWork(routing, account.id) }));
    const candidates = choices.filter(({ account, runsAll }) => account.usable && account.stop === null && !runsAll && account.weekly !== null);
    const least = candidates.length > 1 ? Math.min(...candidates.map(({ account }) => account.weekly?.percent ?? 100)) : null;

    return choices.map(({ account, runsAll }) => ({ account, runsAll, hasMostRoom: least !== null && account.weekly?.percent === least && candidates.some((candidate) => candidate.account.id === account.id) }));
}

export type FallbackStatus = 'off' | 'standingBy' | 'covering' | 'limited' | 'broken' | 'idle';

/** Where the fallback account stands, and which accounts it covers. */
export function fallbackStatus(routing: Routing): { status: FallbackStatus; covered: RoutedAccount[] } {
    const fallback = fallbackOf(routing);
    const covered = fallback ? routing.accounts.filter((account) => account.standIn?.accountId === fallback.id) : [];

    if (!fallback) {
        return { status: 'off', covered };
    }

    if (!fallback.usable) {
        return { status: 'broken', covered };
    }

    if (fallback.stop !== null) {
        return { status: 'limited', covered };
    }

    return { status: covered.length > 0 ? 'covering' : runsAllTeamWork(routing, fallback.id) ? 'idle' : 'standingBy', covered };
}

/** How long until a moment, in the two largest units: "2 d 4 h", "3 h 10 min", "12 min". */
export function timeLeft(iso: string, now: number): string {
    const minutes = Math.max(0, Math.ceil((new Date(iso).getTime() - now) / 60_000));
    const days = Math.floor(minutes / 1440);
    const hours = Math.floor((minutes % 1440) / 60);

    if (days > 0) {
        return hours > 0 ? `${days} d ${hours} h` : `${days} d`;
    }

    if (hours > 0) {
        return minutes % 60 > 0 ? `${hours} h ${minutes % 60} min` : `${hours} h`;
    }

    return minutes > 0 ? `${minutes} min` : 'a moment';
}

/** The share of a limit window that has passed, from 0 to 1. */
export function windowPassed(window: 'five_hour' | 'seven_day' | null, resetsAt: string, now: number): number {
    const length = (window === 'five_hour' ? 5 : 7 * 24) * 3_600_000;

    return Math.min(1, Math.max(0, 1 - (new Date(resetsAt).getTime() - now) / length));
}

export function plural(count: number, noun: string): string {
    return `${count} ${noun}${count === 1 ? '' : 's'}`;
}

export function formatMoment(iso: string): string {
    return new Date(iso).toLocaleString('en-US', { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/** A reset in the little room of a grid cell: the time within a day, else the date. */
export function formatUntil(iso: string, now: number): string {
    const moment = new Date(iso);

    return moment.getTime() - now < 86_400_000
        ? moment.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' })
        : moment.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
}

export function formatCost(usd: number): string {
    return usd === 0 ? '' : usd < 1 ? '<$1' : `$${Math.round(usd)}`;
}
