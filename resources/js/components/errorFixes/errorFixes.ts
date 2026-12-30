import type { ErrorFixesData, ErrorKind, QuietError } from '@/types/errorFixes';
import type { ErrorFixRow, ErrorFixSection } from '@/types/shell';

/** The sections of the page in their order: what needs a person comes first. */
export const SECTIONS: { key: ErrorFixSection; title: string }[] = [
    { key: 'asks', title: 'Asks a question' },
    { key: 'look', title: 'Needs a look' },
    { key: 'ready', title: 'Has a fix' },
    { key: 'working', title: 'Yak works on it' },
    { key: 'done', title: 'Fixed today' },
];

export const KIND_TITLES: Record<ErrorKind, string> = { preview: 'A preview did not start', check: 'A check failed', alert: 'An alert from Sentry' };

const rank = ({ section }: Pick<ErrorFixRow, 'section'>): number => SECTIONS.findIndex(({ key }) => key === section);

/** In the order of the sections. Rows of one section keep the order they came in, which is the newest first. */
export function sortErrors<Row extends Pick<ErrorFixRow, 'section'>>(rows: Row[]): Row[] {
    return [...rows].sort((a, b) => rank(a) - rank(b));
}

/** "Yours" or "Sam has it"; null while nobody owns it. */
export function ownerWords(owner: { name: string; isYou: boolean } | null): string | null {
    return owner === null ? null : owner.isYou ? 'Yours' : `${owner.name.split(' ')[0]} has it`;
}

/** What the person picked beside the list; `nothing` stands for the threads with nothing to merge. */
export type ErrorFilters = { section: ErrorFixSection | 'nothing' | null; repo: string | null; kind: ErrorKind | null };

export const NO_ERROR_FILTERS: ErrorFilters = { section: null, repo: null, kind: null };

/** The errors that nobody has and that a person must act on: Yak asks something, it needs a look, or it has a fix to review. A snoozed one waits for later. */
export function unclaimed<Row extends Pick<ErrorFixRow, 'section' | 'errorOwner' | 'snoozedUntil'>>(rows: Row[]): Row[] {
    return rows.filter(({ section, errorOwner, snoozedUntil }) => errorOwner === null && snoozedUntil === undefined && (section === 'asks' || section === 'look' || section === 'ready'));
}

export function filterErrors({ rows, quiet, quietCount }: ErrorFixesData, { section, repo, kind }: ErrorFilters): ErrorFixesData {
    const fits = (error: { repo: string }, errorKind: ErrorKind) => (repo === null || error.repo === repo) && (kind === null || errorKind === kind);
    const quietLeft = section === null || section === 'nothing' ? quiet.filter((error) => fits(error, error.kind)) : [];

    return {
        rows: rows.filter((row) => (section === null || row.section === section) && fits(row, row.errorKind)),
        quiet: quietLeft,
        quietCount: quietLeft.length === quiet.length ? quietCount : quietLeft.length,
    };
}

/** How many errors a pick shows. Without a section that is the open work: a merged fix and a thread with nothing to merge are no work any more. */
export function countErrors(errors: ErrorFixesData, filters: ErrorFilters): number {
    const { rows, quietCount } = filterErrors(errors, filters);

    return filters.section === null ? rows.filter(({ section }) => section !== 'done').length : rows.length + (filters.section === 'nothing' ? quietCount : 0);
}

/** The repositories to pick from, the one with the most open work first. A repository that has only merged fixes is left out. */
export function reposOf(errors: ErrorFixesData): string[] {
    const repos = [...new Set([...errors.rows.filter(({ section }) => section !== 'done'), ...errors.quiet].map(({ repo }) => repo))];
    const count = (repo: string) => countErrors(errors, { ...NO_ERROR_FILTERS, repo });

    return repos.sort((a, b) => count(b) - count(a) || a.localeCompare(b));
}

export function quietKinds(quiet: QuietError[]): { kind: ErrorKind; errors: QuietError[] }[] {
    return (Object.keys(KIND_TITLES) as ErrorKind[]).map((kind) => ({ kind, errors: quiet.filter((error) => error.kind === kind) })).filter(({ errors }) => errors.length > 0);
}

/** A thread that a teammate claimed is theirs to close. */
export const closable = (quiet: QuietError[]): QuietError[] => quiet.filter(({ owner }) => owner === null || owner.isYou);
