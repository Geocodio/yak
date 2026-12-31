import { Head, InfiniteScroll, Link, router } from '@inertiajs/react';
import { Badge, Button, cn, Spinner, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, Th, Tr } from '@geocodio/console-ui';
import { ChevronDown, MessageCircle } from 'lucide-react';
import type { ReactNode } from 'react';
import { withHeadings } from '@/components/viewMenu/groupedRows';
import { GroupHeadingRow } from '@/components/viewMenu/GroupHeadingRow';
import { filterField, filterSubmenu, sortSubmenu, type MenuSection } from '@/components/viewMenu/menuSpec';
import { useListArrangement } from '@/components/viewMenu/useListArrangement';
import { ViewMenu } from '@/components/viewMenu/ViewMenu';
import { useEmbed } from '@/embed/useEmbed';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout, TABLE_CARD } from '@/layouts/SettingsLayout';
import { useRowEntrance } from '@/lib/useRowEntrance';
import { InProgressStrip } from '@/components/prReviews/InProgressStrip';
import { TuningSuggestions } from '@/components/prReviews/TuningSuggestions';
import { StatTile } from '@/components/costs/StatTile';
import { formatCount } from '@/lib/format';
import { forPr } from '@/routes/pr-reviews';
import { repos, prReviews as prReviewsIndex } from '@/routes';
import embedPrReviews from '@/routes/app/embed/pr-reviews';
import type { ListArrangement } from '@/types/lists';
import type { PageProps } from '@/types/shared';
import type { PrReviewCommentPage, PrReviewCommentRow, PrReviewFilters, PrReviewInProgressRow, PrReviewStats, PrReviewerStat, ReviewTuning } from '@/types/prReviews';

type Props = PageProps<{
    comments: PrReviewCommentPage;
    inProgress: PrReviewInProgressRow[];
    stats: PrReviewStats;
    reviewerStats: PrReviewerStat[];
    /** Only an admin gets the suggestions of the weekly check. */
    tuning: ReviewTuning | null;
    filters: PrReviewFilters;
    arrangement: ListArrangement | null;
}>;

const SEVERITY_TONE = { must_fix: 'fail', should_fix: 'warn', consider: 'neutral' } as const;

const SEVERITY_LABEL: Record<string, string> = { must_fix: 'Must fix', should_fix: 'Should fix', consider: 'Consider' };
const SCOPE_LABEL: Record<string, string> = { full: 'Full check', incremental: 'Incremental check' };

const pullRequestOf = (row: PrReviewCommentRow) => (row.repoSlug && row.prNumber ? `${row.repoSlug}#${row.prNumber}` : 'No pull request');

const GROUPINGS = [
    { key: 'pull_request', label: 'Pull request', titleOf: pullRequestOf },
    { key: 'severity', label: 'Severity', titleOf: (row: PrReviewCommentRow) => SEVERITY_LABEL[row.severity] ?? row.severity },
    { key: 'category', label: 'Category', titleOf: (row: PrReviewCommentRow) => row.category },
    { key: 'repo', label: 'Repository', titleOf: (row: PrReviewCommentRow) => row.repoSlug ?? 'No repository' },
];

const COLUMNS = [
    { key: 'file', label: 'File' },
    { key: 'severity', label: 'Severity' },
    { key: 'category', label: 'Category' },
    { key: 'reactions', label: 'Reactions' },
];

const SORTS = [
    { key: 'submitted_at-desc', label: 'Newest first' },
    { key: 'submitted_at-asc', label: 'Oldest first' },
    { key: 'severity-asc', label: 'Severity' },
    { key: 'category-asc', label: 'Category' },
    { key: 'file_path-asc', label: 'File' },
    { key: 'thumbs_down-desc', label: 'Most 👎' },
    { key: 'thumbs_up-desc', label: 'Most 👍' },
];

const CLEARED = { severity: [], scope: [], repo: [], category: [], reviewer: [], reactions: false };

const labelled = (labels: Record<string, string>) => Object.entries(labels).map(([key, label]) => ({ key, label }));
const named = (values: string[]) => values.map((value) => ({ key: value, label: value }));

export default function Index({ comments, inProgress, stats, reviewerStats, tuning, filters, arrangement }: Props) {
    const isEmbed = useEmbed() !== null;
    const { isShown, shownColumns, groupKey, levels, groupEntries, columnEntries } = useListArrangement({ list: 'pr-reviews', saved: arrangement, groupings: GROUPINGS, columns: COLUMNS });
    const entranceClass = useRowEntrance(comments.data.map((row) => row.id));
    const navigate = (next: Partial<Pick<PrReviewFilters, 'repo' | 'severity' | 'category' | 'scope' | 'reviewer' | 'reactions' | 'sort' | 'dir' | 'tab'>>) => {
        const reactions = next.reactions !== undefined ? next.reactions : filters.reactions;

        router.get(
            isEmbed ? embedPrReviews.index.url() : prReviewsIndex.url(),
            {
                repo: filters.repo,
                severity: filters.severity,
                category: filters.category,
                scope: filters.scope,
                reviewer: filters.reviewer,
                sort: filters.sort,
                dir: filters.dir,
                tab: filters.tab,
                ...next,
                reactions: reactions ? '1' : '',
            },
            { preserveState: true, replace: true },
        );
    };

    const onSort = (column: string) => {
        const dir = filters.sort === column && filters.dir === 'asc' ? 'desc' : 'asc';
        navigate({ sort: column, dir });
    };

    const SortHeader = ({ column, label }: { column: string; label: string }) => {
        const active = filters.sort === column;
        return (
            <Th>
                <button type="button" onClick={() => onSort(column)} className="inline-flex items-center gap-1 hover:text-body">
                    {label}
                    {active && <ChevronDown size={11} className={filters.dir === 'asc' ? 'rotate-180' : ''} />}
                </button>
            </Th>
        );
    };

    const names = [
        ...filters.severity.map((key) => SEVERITY_LABEL[key] ?? key),
        ...filters.category,
        ...filters.repo,
        ...filters.reviewer,
        ...filters.scope.map((key) => SCOPE_LABEL[key] ?? key),
        ...(filters.reactions ? ['With reactions'] : []),
    ];
    const clearFilters = () => navigate(CLEARED);
    const sections: MenuSection[] = [
        {
            key: 'arrange',
            entries: [
                filterSubmenu({
                    fields: [
                        filterField({ key: 'severity', label: 'Severity', options: labelled(SEVERITY_LABEL), picked: filters.severity, onChange: (severity) => navigate({ severity }) }),
                        filterField({ key: 'category', label: 'Category', options: named(filters.options.categories), picked: filters.category, onChange: (category) => navigate({ category }) }),
                        filterField({ key: 'repo', label: 'Repository', options: named(filters.options.repos), picked: filters.repo, onChange: (repo) => navigate({ repo }) }),
                        filterField({ key: 'reviewer', label: 'Reviewer', options: named(filters.options.reviewers), picked: filters.reviewer, onChange: (reviewer) => navigate({ reviewer }) }),
                        filterField({ key: 'scope', label: 'Scope', options: labelled(SCOPE_LABEL), picked: filters.scope, onChange: (scope) => navigate({ scope }) }),
                    ],
                    switches: [{ kind: 'choice', key: 'reactions', label: 'With reactions', isPicked: filters.reactions, onSelect: () => navigate({ reactions: !filters.reactions }), testId: 'filter-reactions' }],
                    active: names,
                    onClear: clearFilters,
                }),
                ...groupEntries,
                sortSubmenu({
                    options: SORTS,
                    picked: `${filters.sort}-${filters.dir}`,
                    onChange: (key) => {
                        const [sort, dir] = key.split('-');
                        navigate({ sort, dir: dir === 'asc' ? 'asc' : 'desc' });
                    },
                }),
                ...columnEntries,
            ],
        },
    ];

    if (stats.reviews === 0) {
        return (
            <>
                <Head title="Yak's comments" />
                <SettingsLayout slug="pr-reviews">
                    <InProgressStrip rows={inProgress} />
                    <div className="flex flex-col items-center gap-3 px-5 py-16 text-center text-[13px] text-muted">
                        <MessageCircle size={32} className="text-faint" />
                        <p>No Yak checks yet. Turn on Yak checks for a repository to get started.</p>
                        <Link href={repos.url()} className="text-accent-text hover:underline">
                            Manage repositories
                        </Link>
                    </div>
                </SettingsLayout>
            </>
        );
    }

    const tabs = (
                <div className="flex shrink-0 items-center gap-0.5 rounded-control bg-panel-2 p-0.5" role="tablist" aria-label="View" data-testid="pr-review-tabs">
                    {(
                        [
                            { key: 'all', label: 'All comments' },
                            { key: 'by_reviewer', label: 'By reviewer' },
                            ...(tuning !== null && !isEmbed ? [{ key: 'suggestions', label: tuning.suggestions.length > 0 ? `Suggestions (${tuning.suggestions.length})` : 'Suggestions' }] : []),
                        ] as { key: PrReviewFilters['tab']; label: string }[]
                    ).map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={filters.tab === tab.key}
                            data-testid={`tab-${tab.key}`}
                            onClick={() => navigate({ tab: tab.key })}
                            className={cn(
                                'flex h-6 items-center gap-1.5 rounded-chip px-2.5 text-[12px] text-muted hover:text-body',
                                filters.tab === tab.key && 'bg-panel text-body shadow-card',
                            )}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>
    );

    return (
        <>
            <Head title="Yak's comments" />
            <SettingsLayout slug="pr-reviews" action={tabs}>
                {isEmbed && <div className="mb-3" data-testid="embed-toolbar">{tabs}</div>}

                <InProgressStrip rows={inProgress} />

                <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4">
                    <StatTile label="Yak checks" value={formatCount(stats.reviews)} sub="total" />
                    <StatTile label="Suggestions" value={formatCount(stats.suggestions)} sub="total" />
                    <StatTile label="👍 rate" value={`${stats.thumbsUpRate}%`} sub="of reacted comments" />
                    <StatTile label="Most 👎 category" value={stats.mostDownvotedCategory ?? '—'} sub="by downvotes" />
                </div>

                {filters.tab === 'all' && (
                    <div className="-mx-2 mb-2" data-testid="pr-review-filters">
                        <ViewMenu title="All comments" sections={sections} filters={names} onClearFilters={clearFilters} testId="pr-review-view" />
                    </div>
                )}

                    {filters.tab === 'suggestions' && tuning !== null ? (
                        <TuningSuggestions tuning={tuning} />
                    ) : filters.tab === 'all' ? (
                        comments.data.length > 0 ? (
                            <InfiniteScroll
                                preserveUrl
                                key={JSON.stringify([filters.repo, filters.severity, filters.category, filters.scope, filters.reviewer, filters.reactions, filters.sort, filters.dir, groupKey])}
                                data="comments"
                                itemsElement="#pr-review-comments-body"
                                loading={() => (
                                    <div className="flex items-center justify-center gap-2 py-4 text-[12px] text-muted">
                                        <Spinner size="sm" />
                                        Loading more comments…
                                    </div>
                                )}
                            >
                                <div className={TABLE_CARD}>
                                    <StackedTable className="w-full">
                                        <StackedThead>
                                            <Tr>
                                                <Th>PR</Th>
                                                {isShown('file') && (
                                                    <SortHeader column="file_path" label="File" />
                                                )}
                                                {isShown('severity') && (
                                                    <SortHeader column="severity" label="Severity" />
                                                )}
                                                {isShown('category') && (
                                                    <SortHeader column="category" label="Category" />
                                                )}
                                                {isShown('reactions') && (
                                                    <Th>Reactions</Th>
                                                )}
                                            </Tr>
                                        </StackedThead>
                                        <StackedTbody id="pr-review-comments-body">
                                            {withHeadings(comments.data, levels).map((entry) => {
                                                if (entry.kind === 'heading') {
                                                    return <GroupHeadingRow key={entry.key} heading={entry} columns={1 + shownColumns.length} />;
                                                }
                                                const comment = entry.row;

                                                return (
                                                <StackedTr key={comment.id} data-testid={`pr-review-comment-${comment.id}`} className={entranceClass(comment.id)}>
                                                    <StackedTd label="PR">
                                                        {comment.repoSlug && comment.prNumber ? (
                                                            <Link
                                                                href={isEmbed ? embedPrReviews.show.url({ repoSlug: comment.repoSlug, prNumber: comment.prNumber }) : forPr.url({ repoSlug: comment.repoSlug, prNumber: comment.prNumber })}
                                                                className="text-accent-text hover:underline"
                                                            >
                                                                {comment.repoSlug}#{comment.prNumber}
                                                            </Link>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </StackedTd>
                                                    {isShown('file') && (
                                                        <StackedTd label="File" className="break-all font-mono text-[12px] text-muted">
                                                            {comment.filePath}:{comment.lineNumber}
                                                        </StackedTd>
                                                    )}
                                                    {isShown('severity') && (
                                                        <StackedTd label="Severity">
                                                            <Badge tone={SEVERITY_TONE[comment.severity as keyof typeof SEVERITY_TONE] ?? 'neutral'}>{comment.severity}</Badge>
                                                        </StackedTd>
                                                    )}
                                                    {isShown('category') && (
                                                        <StackedTd label="Category" className="text-muted">
                                                            {comment.category}
                                                        </StackedTd>
                                                    )}
                                                    {isShown('reactions') && (
                                                        <StackedTd label="Reactions" className="text-muted">
                                                            {comment.thumbsUp > 0 || comment.thumbsDown > 0 ? (
                                                                <>
                                                                    {comment.thumbsUp > 0 && <span className="mr-2">👍 {comment.thumbsUp}</span>}
                                                                    {comment.thumbsDown > 0 && <span>👎 {comment.thumbsDown}</span>}
                                                                    {comment.downReasons.length > 0 && (
                                                                        <span className="ml-2 text-[11.5px] text-faint" data-testid={`pr-review-reasons-${comment.id}`}>
                                                                            {comment.downReasons.map((reason) => (reason.count > 1 ? `${reason.label} ×${reason.count}` : reason.label)).join(', ')}
                                                                        </span>
                                                                    )}
                                                                </>
                                                            ) : (
                                                                '—'
                                                            )}
                                                        </StackedTd>
                                                    )}
                                                </StackedTr>
                                                );
                                            })}
                                        </StackedTbody>
                                    </StackedTable>
                                </div>
                            </InfiniteScroll>
                        ) : (
                            <div className="flex flex-col items-center gap-3 px-5 py-16 text-center text-[13px] text-muted">
                                <p className="text-body">No matching comments.</p>
                                {names.length > 0 && <Button variant="secondary" onClick={clearFilters}>Clear filters</Button>}
                            </div>
                        )
                    ) : (
                        <div className={TABLE_CARD}>
                            <StackedTable className="w-full">
                                <StackedThead>
                                    <Tr>
                                        <Th>Reviewer</Th>
                                        <Th>Reactions</Th>
                                        <Th>👍</Th>
                                        <Th>👎</Th>
                                    </Tr>
                                </StackedThead>
                                <StackedTbody>
                                    {reviewerStats.length > 0 ? (
                                        reviewerStats.map((r) => (
                                            <StackedTr key={r.login}>
                                                <StackedTd label="Reviewer">{r.login}</StackedTd>
                                                <StackedTd label="Reactions" className="tnum">
                                                    {formatCount(r.total)}
                                                </StackedTd>
                                                <StackedTd label="👍" className="tnum">
                                                    {formatCount(r.up)}
                                                </StackedTd>
                                                <StackedTd label="👎" className="tnum">
                                                    {formatCount(r.down)}
                                                </StackedTd>
                                            </StackedTr>
                                        ))
                                    ) : (
                                        <StackedTr>
                                            <StackedTd colSpan={4} className="py-8 text-center text-muted">
                                                No reactions yet.
                                            </StackedTd>
                                        </StackedTr>
                                    )}
                                </StackedTbody>
                            </StackedTable>
                        </div>
                    )}
            </SettingsLayout>
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
