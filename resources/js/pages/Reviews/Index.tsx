import { Head, router, usePage } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useLiveProps } from '@/components/async/useLiveProps';
import { ReviewListEmpty, ReviewListSkeleton, ReviewSections } from '@/components/reviews/ReviewRows';
import { SaveViewDialog } from '@/components/reviews/SaveViewDialog';
import { filterField, type MenuSection, type MenuSubmenu, type Option } from '@/components/viewMenu/menuSpec';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { AppLayout } from '@/layouts/AppLayout';
import { browserStorage } from '@/lib/openInMacApp';
import { DEFAULT_ARRANGEMENT, GROUPS, ORDERS, VIEWS, YAK_REVIEWS, arrange } from '@/lib/reviewList';
import { sync } from '@/routes/reviews';
import { destroy } from '@/routes/reviews/views';
import { connect as githubConnect } from '@/routes/settings/github';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { ReviewArrangement, ReviewFilterKey, ReviewListState, ReviewRow, SavedReviewView } from '@/types/reviewList';
import type { PageProps } from '@/types/shared';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Picked = ReviewArrangement & { savedId: string | null };

/** Nothing tells Yak that somebody changed their pending review on GitHub, so the open list asks. */
const POLL_MS = 60_000;

/** The view that the person had in this tab, so the way back from a review leads to it. */
function lastPicked(key: string): Picked {
    const fallback: Picked = { ...DEFAULT_ARRANGEMENT, savedId: null };

    try {
        return { ...fallback, ...(JSON.parse(browserStorage('sessionStorage')?.getItem(key) ?? '{}') as Partial<Picked>) };
    } catch {
        return fallback;
    }
}

type Props = PageProps<{ reviewList: ReviewListState; savedViews: SavedReviewView[] }>;

function pickSubmenu<T extends string>(key: string, label: string, options: { key: T; label: string }[], picked: T, onPick: (key: T) => void): MenuSubmenu {
    return {
        kind: 'submenu',
        key,
        label,
        value: options.find((option) => option.key === picked)?.label,
        sections: [{ key, picks: 'one', entries: options.map((option) => ({ kind: 'choice', key: option.key, label: option.label, isPicked: option.key === picked, onSelect: () => onPick(option.key), testId: `view-${key}-${option.key}` })) }],
        testId: `view-${key}`,
    };
}

/** The values the rows offer for a filter, with how many rows have each. */
function optionsOf(rows: ReviewRow[], valueOf: (row: ReviewRow) => [string, string], isMono = false): Option[] {
    const options = new Map<string, Option>();
    rows.forEach((row) => {
        const [key, label] = valueOf(row);
        options.set(key, { key, label, isMono, count: (options.get(key)?.count ?? 0) + 1 });
    });

    return [...options.values()].sort((a, b) => a.label.localeCompare(b.label));
}

export default function Index({ reviewList, savedViews }: Props) {
    const userId = usePage<Props>().props.auth.user?.id;
    const storageKey = `yak:reviews:${userId ?? ''}`;
    const [picked, setPicked] = useState<Picked>(() => lastPicked(storageKey));
    const [isSaving, setIsSaving] = useState(false);
    const [isRetrying, setIsRetrying] = useState(false);
    const { view, filters, group, order } = picked;
    const { rows } = reviewList;
    const sections = useMemo(() => arrange(rows, { view, filters, group, order }), [rows, view, filters, group, order]);

    useLiveProps({ channel: userId === undefined ? null : `user.${userId}`, props: ['reviewList', 'reviewCount'], isWaiting: reviewList.state === 'loading', event: 'pull-requests.changed' });

    useEffect(() => {
        try {
            browserStorage('sessionStorage')?.setItem(storageKey, JSON.stringify(picked));
        } catch {
            // A browser without room for it opens the first view next time.
        }
    }, [storageKey, picked]);
    useEffect(() => pollWhileVisible(() => router.reload({ only: ['reviewList', 'reviewCount'] }), { intervalMs: POLL_MS }), []);

    const change = (patch: Partial<ReviewArrangement>) => setPicked({ ...picked, ...patch, savedId: null });
    const saved = savedViews.find((candidate) => candidate.id === picked.savedId);
    const title = saved?.name ?? VIEWS.find((candidate) => candidate.key === view)?.label ?? 'For me';

    const field = (key: ReviewFilterKey, label: string, options: Option[]) =>
        filterField({ key, label, options, picked: filters[key] ?? [], onChange: (next) => change({ filters: { ...filters, [key]: next } }) });
    const fields = [
        field('repo', 'Repository', optionsOf(rows, (row) => [row.repo, row.repo], true)),
        field('author', 'Author', optionsOf(rows, (row) => [row.author.login, row.author.name])),
        field('state', 'State', optionsOf(rows, (row) => (row.isDraft ? ['draft', 'Draft'] : ['open', 'Open']))),
        field('yak', "Yak's findings", optionsOf(rows, (row) => [row.yakReview, YAK_REVIEWS[row.yakReview]])),
    ];
    const filterNames = fields.filter((entry) => entry.value !== 'Any').map((entry) => `${entry.label}: ${entry.value}`);
    const clearFilters = () => change({ filters: {} });

    const menu: MenuSection[] = [
        {
            key: 'views',
            picks: 'one',
            entries: [
                ...VIEWS.map(({ key, label, holds }) => ({ kind: 'choice' as const, key, label, count: rows.filter(holds).length, isPicked: saved === undefined && view === key, onSelect: () => setPicked({ ...DEFAULT_ARRANGEMENT, view: key, savedId: null }), closes: true, testId: `review-view-${key}` })),
                ...savedViews.map(({ id, name, ...stored }) => ({ kind: 'choice' as const, key: id, label: name, isPicked: picked.savedId === id, onSelect: () => setPicked({ ...stored, savedId: id }), closes: true, testId: `review-saved-view-${name}` })),
            ],
        },
        { key: 'filters', entries: fields },
        {
            key: 'arrange',
            entries: [
                pickSubmenu('group', 'Group by', GROUPS, group, (next) => change({ group: next })),
                pickSubmenu('order', 'Order', ORDERS, order, (next) => change({ order: next })),
            ],
        },
        {
            key: 'save',
            entries: [
                { kind: 'action', key: 'save', label: 'Save as a new view', onSelect: () => setIsSaving(true), testId: 'review-save-view' },
                ...(saved === undefined
                    ? []
                    : [{ kind: 'action' as const, key: 'delete', label: 'Delete this view', isDanger: true, onSelect: () => router.delete(destroy.url(saved.id), { preserveState: true, preserveScroll: true, onSuccess: () => setPicked({ ...picked, savedId: null }) }), testId: 'review-delete-view' }]),
            ],
        },
    ];

    const nobody = rows.filter((row) => row.isNobodys).length;
    const entrance = useContentEntrance(reviewList.state === 'loading');
    const body = (): ReactNode => {
        if (reviewList.state === 'loading') {
            return <ReviewListSkeleton />;
        }
        if (reviewList.state === 'not_connected') {
            return (
                <ReviewListEmpty
                    testId="review-not-connected"
                    title="Connect GitHub to start"
                    body="Then you see the pull requests that wait for you, and your reviews are posted under your name."
                    action={<Button variant="primary" onClick={() => window.location.assign(githubConnect.url({ query: { return: window.location.pathname } }))}>Connect GitHub</Button>}
                />
            );
        }
        if (reviewList.state === 'unreachable') {
            return (
                <ReviewListEmpty
                    testId="review-unreachable"
                    title="GitHub did not answer"
                    body="Yak could not load the pull requests. Your drafts are safe."
                    action={<Button variant="secondary" disabled={isRetrying} onClick={() => router.post(sync.url(), {}, { preserveScroll: true, onStart: () => setIsRetrying(true), onFinish: () => setIsRetrying(false) })}>Try again</Button>}
                />
            );
        }
        if (sections.length > 0) {
            return <ReviewSections key={JSON.stringify([view, filters, group, order])} sections={sections} />;
        }
        if (filterNames.length > 0) {
            return <ReviewListEmpty testId="review-no-match" title="No pull request matches these filters" action={<Button variant="secondary" onClick={clearFilters}>Clear filters</Button>} />;
        }
        if (view === 'for-me') {
            return (
                <ReviewListEmpty
                    testId="review-empty"
                    title="Nothing waits for you"
                    body={nobody === 0 ? 'No open pull request is without a reviewer.' : nobody === 1 ? '1 open pull request has nobody assigned.' : `${nobody} open pull requests have nobody assigned.`}
                    action={nobody === 0 ? undefined : <Button variant="secondary" onClick={() => change({ view: 'nobody' })} data-testid="review-show-nobody">Show them</Button>}
                />
            );
        }

        return <ReviewListEmpty testId="review-empty" title="No pull requests here" body="Pick another view to see more." />;
    };

    return (
        <>
            <Head title="Reviews" />
            <header className="flex h-14 shrink-0 items-center gap-2 border-b border-hair px-2 sm:px-3">
                <h1 className="sr-only">Reviews</h1>
                <ViewMenu title={title} sections={menu} filters={filterNames} onClearFilters={clearFilters} testId="reviews-view" />
            </header>
            <div className={cn('@container min-h-0 flex-1 overflow-auto', entrance)}>{body()}</div>
            {isSaving && <SaveViewDialog arrangement={{ view, filters, group, order }} onSaved={(made) => setPicked({ view, filters, group, order, savedId: made.id })} onClose={() => setIsSaving(false)} />}
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
