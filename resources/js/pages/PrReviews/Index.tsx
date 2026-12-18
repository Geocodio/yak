import { Head, InfiniteScroll, Link, router } from '@inertiajs/react';
import { Badge, Button, cn, Menu, PageHeader, Spinner, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, Th, Toggle, Tr } from '@geocodio/console-ui';
import { ChevronDown, MessageCircle } from 'lucide-react';
import type { ReactNode } from 'react';
import { useEmbed } from '@/embed/useEmbed';
import { AppLayout } from '@/layouts/AppLayout';
import { useRowEntrance } from '@/lib/useRowEntrance';
import { InProgressStrip } from '@/components/prReviews/InProgressStrip';
import { TuningSuggestions } from '@/components/prReviews/TuningSuggestions';
import { StatTile } from '@/components/costs/StatTile';
import { formatCount } from '@/lib/format';
import { forPr } from '@/routes/pr-reviews';
import { repos, prReviews as prReviewsIndex } from '@/routes';
import embedPrReviews from '@/routes/app/embed/pr-reviews';
import type { PageProps } from '@/types/shared';
import type { PrReviewCommentPage, PrReviewFilters, PrReviewInProgressRow, PrReviewStats, PrReviewerStat, ReviewTuning } from '@/types/prReviews';

type Props = PageProps<{
    comments: PrReviewCommentPage;
    inProgress: PrReviewInProgressRow[];
    stats: PrReviewStats;
    reviewerStats: PrReviewerStat[];
    /** Only an admin gets the suggestions of the weekly check. */
    tuning: ReviewTuning | null;
    filters: PrReviewFilters;
}>;

const SEVERITY_TONE = { must_fix: 'fail', should_fix: 'warn', consider: 'neutral' } as const;

function FilterMenu({
    label,
    value,
    options,
    onChange,
}: {
    label: string;
    value: string;
    options: { value: string; label: string }[];
    onChange: (value: string) => void;
}) {
    const selected = options.find((o) => o.value === value);
    return (
        <Menu
            trigger={
                <span className="flex items-center gap-1.5 text-[12px]">
                    <span className={value ? 'text-body' : 'text-muted'}>{selected ? selected.label : label}</span>
                    <ChevronDown size={12} className="text-faint" />
                </span>
            }
            className={cn('h-7 rounded-pill px-2.5', value && 'border-accent/40 bg-accent-soft')}
            items={options.map((option) => ({
                key: option.value || '__all__',
                label: option.label,
                checked: option.value === value,
                onSelect: () => onChange(option.value),
            }))}
        />
    );
}

export default function Index({ comments, inProgress, stats, reviewerStats, tuning, filters }: Props) {
    const isEmbed = useEmbed() !== null;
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

    if (stats.reviews === 0) {
        return (
            <>
                <Head title="PR Reviews" />
                {!isEmbed && <PageHeader crumbs={['PR Reviews']} />}
                <InProgressStrip rows={inProgress} />
                <div className="flex flex-col items-center gap-3 px-5 py-16 text-center text-[13px] text-muted">
                    <MessageCircle size={32} className="text-faint" />
                    <p>No Yak reviews yet. Enable PR review on a repository to get started.</p>
                    <Link href={repos.url()} className="text-accent-text hover:underline">
                        Manage repositories
                    </Link>
                </div>
            </>
        );
    }

    const tabs = (
                <div className={cn(isEmbed ? '' : 'ml-4', 'flex shrink-0 items-center gap-0.5 rounded-control bg-panel-2 p-0.5')} role="tablist" aria-label="View" data-testid="pr-review-tabs">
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
            <Head title="PR Reviews" />
            {isEmbed ? <div className="border-b border-hair px-4 py-2" data-testid="embed-toolbar">{tabs}</div> : <PageHeader crumbs={['PR Reviews']}>{tabs}</PageHeader>}

            <InProgressStrip rows={inProgress} />

            <div className="grid grid-cols-2 gap-3 px-4 sm:px-5 py-3 md:grid-cols-4">
                <StatTile label="Reviews" value={formatCount(stats.reviews)} sub="total" />
                <StatTile label="Suggestions" value={formatCount(stats.suggestions)} sub="total" />
                <StatTile label="👍 rate" value={`${stats.thumbsUpRate}%`} sub="of reacted comments" />
                <StatTile label="Most 👎 category" value={stats.mostDownvotedCategory ?? '—'} sub="by downvotes" />
            </div>

            {filters.tab !== 'suggestions' && (
            <div className="flex flex-wrap items-center gap-2 border-b border-hair px-4 sm:px-5 py-2" data-testid="pr-review-filters">
                <FilterMenu
                    label="Severity"
                    value={filters.severity}
                    onChange={(severity) => navigate({ severity })}
                    options={[
                        { value: '', label: 'All severities' },
                        { value: 'must_fix', label: 'Must fix' },
                        { value: 'should_fix', label: 'Should fix' },
                        { value: 'consider', label: 'Consider' },
                    ]}
                />
                <FilterMenu
                    label="Scope"
                    value={filters.scope}
                    onChange={(scope) => navigate({ scope })}
                    options={[
                        { value: '', label: 'All scopes' },
                        { value: 'full', label: 'Full' },
                        { value: 'incremental', label: 'Incremental' },
                    ]}
                />
                <FilterMenu
                    label="Repo"
                    value={filters.repo}
                    onChange={(repo) => navigate({ repo })}
                    options={[{ value: '', label: 'All repos' }, ...filters.options.repos.map((r) => ({ value: r, label: r }))]}
                />
                <FilterMenu
                    label="Category"
                    value={filters.category}
                    onChange={(category) => navigate({ category })}
                    options={[{ value: '', label: 'All categories' }, ...filters.options.categories.map((c) => ({ value: c, label: c }))]}
                />
                <FilterMenu
                    label="Reviewer"
                    value={filters.reviewer}
                    onChange={(reviewer) => navigate({ reviewer })}
                    options={[{ value: '', label: 'All reviewers' }, ...filters.options.reviewers.map((r) => ({ value: r, label: r }))]}
                />
                <div className="ml-1 flex items-center gap-2">
                    <Toggle checked={filters.reactions} onCheckedChange={(reactions) => navigate({ reactions })} label="With reactions only" />
                    <span className="text-[12px] text-muted">With reactions only</span>
                </div>
                {(filters.severity !== '' || filters.scope !== '' || filters.repo !== '' || filters.category !== '' || filters.reviewer !== '' || filters.reactions) && (
                    <Button
                        variant="link"
                        className="ml-1 text-[12px] text-muted"
                        data-testid="clear-filters"
                        onClick={() => navigate({ severity: '', scope: '', repo: '', category: '', reviewer: '', reactions: false })}
                    >
                        Clear
                    </Button>
                )}
            </div>
            )}

            <div className="min-h-0 flex-1 overflow-auto">
                {filters.tab === 'suggestions' && tuning !== null ? (
                    <TuningSuggestions tuning={tuning} />
                ) : filters.tab === 'all' ? (
                    comments.data.length > 0 ? (
                        <InfiniteScroll
                            preserveUrl
                            key={`${filters.repo}-${filters.severity}-${filters.category}-${filters.scope}-${filters.reviewer}-${filters.reactions}-${filters.sort}-${filters.dir}`}
                            data="comments"
                            itemsElement="#pr-review-comments-body"
                            loading={() => (
                                <div className="flex items-center justify-center gap-2 py-4 text-[12px] text-muted">
                                    <Spinner size="sm" />
                                    Loading more comments…
                                </div>
                            )}
                        >
                            <StackedTable className="w-full">
                                <StackedThead>
                                    <Tr>
                                        <Th>PR</Th>
                                        <SortHeader column="file_path" label="File" />
                                        <SortHeader column="severity" label="Severity" />
                                        <SortHeader column="category" label="Category" />
                                        <Th>Reactions</Th>
                                    </Tr>
                                </StackedThead>
                                <StackedTbody id="pr-review-comments-body">
                                    {comments.data.map((comment) => (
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
                                            <StackedTd label="File" className="max-md:break-all font-mono text-[12px] text-muted">
                                                {comment.filePath}:{comment.lineNumber}
                                            </StackedTd>
                                            <StackedTd label="Severity">
                                                <Badge tone={SEVERITY_TONE[comment.severity as keyof typeof SEVERITY_TONE] ?? 'neutral'}>{comment.severity}</Badge>
                                            </StackedTd>
                                            <StackedTd label="Category" className="text-muted">
                                                {comment.category}
                                            </StackedTd>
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
                                        </StackedTr>
                                    ))}
                                </StackedTbody>
                            </StackedTable>
                        </InfiniteScroll>
                    ) : (
                        <div className="flex flex-col items-center gap-3 px-5 py-16 text-center text-[13px] text-muted">
                            <p>No matching comments.</p>
                        </div>
                    )
                ) : (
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
                )}
            </div>
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
