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

/** The repositories with how many errors each has, most first. A merged fix is no error any more. */
export function repoCounts({ rows, quiet }: ErrorFixesData): { repo: string; count: number }[] {
    const counts = new Map<string, number>();
    for (const { repo } of [...rows.filter(({ section }) => section !== 'done'), ...quiet]) {
        counts.set(repo, (counts.get(repo) ?? 0) + 1);
    }

    return [...counts].map(([repo, count]) => ({ repo, count })).sort((a, b) => b.count - a.count || a.repo.localeCompare(b.repo));
}

export function quietKinds(quiet: QuietError[]): { kind: ErrorKind; errors: QuietError[] }[] {
    return (Object.keys(KIND_TITLES) as ErrorKind[]).map((kind) => ({ kind, errors: quiet.filter((error) => error.kind === kind) })).filter(({ errors }) => errors.length > 0);
}

/** A thread that a teammate claimed is theirs to close. */
export const closable = (quiet: QuietError[]): QuietError[] => quiet.filter(({ owner }) => owner === null || owner.isYou);
