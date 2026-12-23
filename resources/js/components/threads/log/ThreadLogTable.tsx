import { Link } from '@inertiajs/react';
import { Badge, StackedTable, StackedTbody, StackedTd, StackedThead, StackedTr, Th, Tr, cn } from '@geocodio/console-ui';
import { ChevronDown } from 'lucide-react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { SourceLink } from '@/components/threads/header/SourceLink';
import { withHeadings, type GroupLevel } from '@/components/viewMenu/groupedRows';
import { GroupHeadingRow } from '@/components/viewMenu/GroupHeadingRow';
import { formatUsd, formatWhen } from '@/lib/format';
import { rowLinkHandlers } from '@/lib/visitRow';
import type { ThreadLogRow, ThreadLogSort, ThreadLogTone } from '@/types/threadLog';

const DOT: Record<ThreadLogTone, string> = { ok: 'bg-ok', warn: 'bg-warn', bad: 'bg-fail', info: 'bg-info', neutral: 'bg-idle' };
const PULL_REQUEST_TONE = { open: 'ok', merged: 'info', closed: 'fail', held: 'warn' } as const;
const PULL_REQUEST_LABEL = { open: 'Open', merged: 'Merged', closed: 'Closed', held: 'Held' } as const;

function PullRequestBadge({ state }: { state: string }) {
    const known = state in PULL_REQUEST_TONE;

    return <Badge tone={known ? PULL_REQUEST_TONE[state as keyof typeof PULL_REQUEST_TONE] : 'neutral'}>{known ? PULL_REQUEST_LABEL[state as keyof typeof PULL_REQUEST_LABEL] : state}</Badge>;
}

function PullRequestCell({ row }: { row: ThreadLogRow }) {
    const pullRequest = row.pullRequest;

    if (pullRequest === null) {
        return <span className="text-muted">{row.status.key === 'closed' ? 'None' : 'Not opened'}</span>;
    }

    return (
        <span className="flex items-center gap-1.5">
            {pullRequest.url !== null && pullRequest.number !== null && (
                <a href={pullRequest.url} target="_blank" rel="noreferrer" className="text-accent-text hover:underline" data-testid="thread-log-pull-request">
                    #{pullRequest.number}
                </a>
            )}
            <PullRequestBadge state={pullRequest.state} />
        </span>
    );
}

function SortHeader({ column, label, sort, direction, onSort, className }: { column: ThreadLogSort; label: string; sort: ThreadLogSort; direction: 'asc' | 'desc'; onSort: (column: ThreadLogSort) => void; className?: string }) {
    return (
        <Th className={className} aria-sort={sort === column ? (direction === 'asc' ? 'ascending' : 'descending') : undefined}>
            <button type="button" onClick={() => onSort(column)} className="inline-flex items-center gap-1 uppercase hover:text-body" data-testid={`sort-${column}`}>
                {label}
                {sort === column && <ChevronDown size={11} className={direction === 'asc' ? 'rotate-180' : ''} />}
            </button>
        </Th>
    );
}

/** The thread log as a table from `md` up and as stacked rows on a phone. Rows are links. */
export function ThreadLogTable({ rows, sort, direction, onSort, levels, isShown, columns }: { rows: ThreadLogRow[]; sort: ThreadLogSort; direction: 'asc' | 'desc'; onSort: (column: ThreadLogSort) => void; levels: GroupLevel<ThreadLogRow>[]; isShown: (column: string) => boolean; columns: number }) {
    return (
        <StackedTable className="w-full max-md:px-4" data-testid="thread-log-table">
            <StackedThead>
                <Tr>
                    <Th className="w-6" />
                    <Th>Thread</Th>
                    {isShown('source') && (
                        <SortHeader column="source" label="Source" sort={sort} direction={direction} onSort={onSort} />
                    )}
                    {isShown('starter') && (
                        <SortHeader column="starter" label="Started by" sort={sort} direction={direction} onSort={onSort} />
                    )}
                    {isShown('repo') && (
                        <SortHeader column="repo" label="Repository" sort={sort} direction={direction} onSort={onSort} />
                    )}
                    {isShown('pull_request') && (
                        <Th>Pull request</Th>
                    )}
                    {isShown('cost') && (
                        <Th className="text-right">Cost</Th>
                    )}
                    {isShown('last_activity') && (
                        <SortHeader column="last_activity" label="Last activity" sort={sort} direction={direction} onSort={onSort} className="text-right" />
                    )}
                </Tr>
            </StackedThead>
            <StackedTbody id="thread-log-body">
                {withHeadings(rows, levels).map((entry) => {
                    if (entry.kind === 'heading') {
                        return <GroupHeadingRow key={entry.key} heading={entry} columns={columns} />;
                    }
                    const { row } = entry;

                    return (
                    <StackedTr key={row.id} className="cursor-pointer hover:bg-panel-2" data-testid={`thread-log-row-${row.id}`} data-status={row.status.key} {...rowLinkHandlers(row.url)}>
                        <StackedTd label="Status" className="w-6">
                            <span className={cn('inline-block size-2 rounded-full', DOT[row.status.tone])} role="img" aria-label={row.status.label} />
                        </StackedTd>
                        <StackedTd label="Thread" className="min-w-0 md:w-full md:max-w-0">
                            <Link href={row.url} className="block min-w-0" data-testid="thread-log-link">
                                <span className="block truncate text-[13px] font-semibold text-body">{row.title}</span>
                                <span className="block truncate text-[12px] text-muted" data-testid="thread-log-status-line">
                                    {row.statusLine}
                                </span>
                            </Link>
                        </StackedTd>
                        {isShown('source') && (
                            <StackedTd label="Source" className="[overflow-wrap:anywhere] text-[12px] md:whitespace-nowrap">
                                <SourceLink source={row.source} testId="thread-log-source" />
                            </StackedTd>
                        )}
                        {isShown('starter') && (
                            <StackedTd label="Started by" className="[overflow-wrap:anywhere] text-[12px] text-muted md:whitespace-nowrap">
                                {row.starter.name}
                            </StackedTd>
                        )}
                        {isShown('repo') && (
                            <StackedTd label="Repository" className="[overflow-wrap:anywhere] font-mono text-[12px] text-muted md:whitespace-nowrap">
                                {row.repo ?? '–'}
                                {row.isPublic && <PublicRepoBadge iconOnly className="ml-1.5 align-middle" />}
                            </StackedTd>
                        )}
                        {isShown('pull_request') && (
                            <StackedTd label="Pull request" className="whitespace-nowrap text-[12px]">
                                <PullRequestCell row={row} />
                            </StackedTd>
                        )}
                        {isShown('cost') && (
                            <StackedTd label="Cost" className="tnum whitespace-nowrap text-[12px] text-muted md:text-right">
                                {row.costUsd > 0 ? formatUsd(row.costUsd) : '–'}
                            </StackedTd>
                        )}
                        {isShown('last_activity') && (
                            <StackedTd label="Last activity" className="whitespace-nowrap text-[12px] text-muted md:text-right">
                                {formatWhen(row.lastActivityAt)}
                            </StackedTd>
                        )}
                    </StackedTr>
                    );
                })}
            </StackedTbody>
        </StackedTable>
    );
}
