import type { ReviewArrangement, ReviewFilters, ReviewGroup, ReviewOrder, ReviewRow, ReviewStep, ReviewViewKey } from '../types/reviewList';

export const VIEWS: { key: ReviewViewKey; label: string; holds: (row: ReviewRow) => boolean }[] = [
    { key: 'for-me', label: 'For me', holds: (row) => row.isAsked || row.isMine },
    { key: 'self', label: 'Self-review', holds: (row) => row.isMine },
    { key: 'nobody', label: 'Nobody assigned', holds: (row) => row.isNobodys },
    { key: 'others', label: 'Assigned to others', holds: (row) => row.isOthers },
    { key: 'reviewed', label: 'Reviewed by me', holds: (row) => row.isReviewed },
    { key: 'all', label: 'All open', holds: () => true },
];

export const GROUPS: { key: ReviewGroup; label: string }[] = [
    { key: 'step', label: 'Next step' },
    { key: 'repo', label: 'Repository' },
    { key: 'author', label: 'Author' },
    { key: 'issue', label: 'Linear issue' },
    { key: 'none', label: 'Nothing' },
];

export const ORDERS: { key: ReviewOrder; label: string }[] = [
    { key: 'oldest', label: 'Waiting longest' },
    { key: 'newest', label: 'Newest' },
    { key: 'updated', label: 'Recently updated' },
];

export const YAK_REVIEWS: Record<ReviewRow['yakReview'], string> = { ok: 'No problems found', notes: 'Yak has notes', none: 'Not reviewed by Yak' };

export const DEFAULT_ARRANGEMENT: ReviewArrangement = { view: 'for-me', filters: {}, group: 'step', order: 'oldest' };

/** The steps in the order the list shows them. */
const STEPS: [ReviewStep, string][] = [
    ['asked', 'Asked for your review'],
    ['new-commits', 'New commits since your self-review'],
    ['ask-reviewer', 'Ask a reviewer'],
    ['ready', 'Ready to merge'],
    ['to-self-review', 'To self-review'],
    ['changes-requested', 'Changes requested'],
    ['waiting', 'Waiting for a reviewer'],
    ['reviewed', 'Reviewed by you'],
    ['nobody', 'Nobody assigned'],
    ['others', 'Assigned to others'],
];

const VALUES: Record<keyof ReviewFilters, (row: ReviewRow) => string> = {
    repo: (row) => row.repo,
    author: (row) => row.author.login,
    state: (row) => (row.isDraft ? 'draft' : 'open'),
    yak: (row) => row.yakReview,
};

export function matches(row: ReviewRow, filters: ReviewFilters): boolean {
    return (Object.entries(filters) as [keyof ReviewFilters, string[]][]).every(([key, picked]) => picked.length === 0 || picked.includes(VALUES[key](row)));
}

const BY_ORDER: Record<ReviewOrder, (a: ReviewRow, b: ReviewRow) => number> = {
    oldest: (a, b) => (a.openedAt ?? '').localeCompare(b.openedAt ?? ''),
    newest: (a, b) => (b.openedAt ?? '').localeCompare(a.openedAt ?? ''),
    updated: (a, b) => (b.updatedAt ?? '').localeCompare(a.updatedAt ?? ''),
};

export type ReviewBlock = { key: string; title: string | null; rows: ReviewRow[] };
/** A part of the list with its own heading. Only "For me" by next step has headings above its groups. */
export type ReviewSection = { key: string; title: string | null; note: string | null; count: number | null; blocks: ReviewBlock[] };

function blocksBy(rows: ReviewRow[], keyOf: (row: ReviewRow) => string): ReviewBlock[] {
    const blocks = new Map<string, ReviewRow[]>();
    rows.forEach((row) => blocks.set(keyOf(row), [...(blocks.get(keyOf(row)) ?? []), row]));

    return [...blocks].sort(([a], [b]) => a.localeCompare(b)).map(([key, grouped]) => ({ key, title: key, rows: grouped }));
}

function byStep(rows: ReviewRow[]): ReviewBlock[] {
    return STEPS.map(([step, title]) => ({ key: step, title, rows: rows.filter((row) => row.step === step) })).filter((block) => block.rows.length > 0);
}

export function arrange(rows: ReviewRow[], { view, filters, group, order }: ReviewArrangement): ReviewSection[] {
    const holds = VIEWS.find((candidate) => candidate.key === view)?.holds ?? (() => true);
    const shown = rows.filter((row) => holds(row) && matches(row, filters)).sort(BY_ORDER[order]);
    const plain = (blocks: ReviewBlock[]): ReviewSection[] => (shown.length === 0 ? [] : [{ key: 'all', title: null, note: null, count: null, blocks }]);

    if (group === 'repo') {
        return plain(blocksBy(shown, (row) => row.repo));
    }
    if (group === 'author') {
        return plain(blocksBy(shown, (row) => (row.author.isYou ? 'You' : row.author.name)));
    }
    if (group === 'issue') {
        return plain(blocksBy(shown, (row) => row.issues[0] ?? 'No issue'));
    }
    if (group === 'none') {
        return plain([{ key: 'all', title: null, rows: shown }]);
    }
    if (view !== 'for-me') {
        return plain(byStep(shown));
    }

    const asked = shown.filter((row) => !row.isMine);
    const own = shown.filter((row) => row.isMine);
    const sections: ReviewSection[] = [
        { key: 'asked', title: 'Asked for your review', note: null, count: asked.length, blocks: asked.length === 0 ? [] : [{ key: 'asked', title: null, rows: asked }] },
        { key: 'self', title: 'Self-review', note: 'Pull requests that you opened on GitHub', count: null, blocks: byStep(own) },
    ];

    return sections.filter((section) => section.blocks.length > 0);
}
