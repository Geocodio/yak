import { Button, TextInput, cn } from '@geocodio/console-ui';
import { Lock, Users } from 'lucide-react';
import { useState } from 'react';
import { ACCOUNT_COLORS } from '@/components/accounts/accountAppearance';
import { Card } from '@/components/accounts/AccountsSection';
import type { RoutedAccount, Routing } from '@/types/claudeAccounts';
import { ALL_REPOSITORIES, repoLabel, TEAM_WORK, visibleRows, WORK_LABEL, type RouteChange } from './routes';
import { RouteCellButton } from './RouteCellButton';

const GRID = 'grid grid-cols-2 gap-1 px-2 md:grid-cols-[minmax(150px,1.15fr)_repeat(4,minmax(0,1fr))]';

const WORKS = [...TEAM_WORK, 'threads'] as const;

type Props = {
    routing: Routing;
    armed: RoutedAccount | null;
    onDisarm: () => void;
    onRoute: (changes: RouteChange[], message: string) => void;
};

/** Repositories by kind of work; each cell is the Claude account that runs it. */
export function RoutingGrid({ routing, armed, onDisarm, onRoute }: Props) {
    const [query, setQuery] = useState('');
    const [showsAll, setShowsAll] = useState(false);
    const rows = visibleRows(routing, query, showsAll);
    const total = routing.repositories.length;
    const shown = rows.length - 1;
    const armedColor = armed ? ACCOUNT_COLORS[armed.color] : null;

    return (
        <section className="flex flex-col gap-2.5" aria-labelledby="routing-heading" data-testid="routing">
            <div className="flex min-h-8 flex-wrap items-center gap-3">
                <h3 id="routing-heading" className="text-[14px] font-semibold">Routing</h3>
                {armed && armedColor && (
                    <span role="status" className="inline-flex items-center gap-2.5 rounded-pill py-1 pl-3 pr-1 text-[13px] font-medium" style={{ color: armedColor.fg, background: `color-mix(in oklab, ${armedColor.base} 12%, transparent)` }} data-testid="placing">
                        Click the work to run on {armed.name}
                        <Button variant="secondary" className="h-6 rounded-pill px-2.5 text-[12px]" onClick={onDisarm}>Done</Button>
                    </span>
                )}
                <span className="flex-1" />
                <TextInput type="search" aria-label="Find a repository" placeholder="Find a repository" className="w-[200px]" value={query} onChange={(event) => setQuery(event.target.value)} data-testid="find-repository" />
            </div>

            <Card>
                <div className={cn(GRID, 'hidden pt-2.5 text-[12px] text-muted md:grid')} aria-hidden="true">
                    <span />
                    <span className="col-span-3 mx-1.5 flex items-center gap-1.5 border-b border-hair px-1.5 pb-1.5"><Users size={12} />Whole team</span>
                    <span className="mx-1.5 flex items-center gap-1.5 border-b border-hair px-1.5 pb-1.5"><Lock size={12} />Only you</span>
                </div>
                <div className={cn(GRID, 'hidden border-b border-hair py-2 text-[13px] font-semibold md:grid')} aria-hidden="true">
                    <span className="px-2.5">Repository</span>
                    {WORKS.map((work) => <span key={work} className="px-3">{WORK_LABEL[work]}</span>)}
                </div>
                {rows.map((row) => (
                    <div key={row.slug} role="group" aria-label={repoLabel(row.slug)} className={cn(GRID, 'items-center border-b border-hair py-1.5', row.slug === ALL_REPOSITORIES && 'bg-panel-2/45')} data-testid={`route-row-${row.slug}`}>
                        <div className={cn('col-span-2 truncate px-2.5 pt-1.5 font-medium md:col-span-1 md:pt-0', row.slug === ALL_REPOSITORIES ? 'text-[13px]' : 'font-mono text-[12.5px]')} title={repoLabel(row.slug)}>{repoLabel(row.slug)}</div>
                        {WORKS.map((work) => (
                            <RouteCellButton
                                key={work}
                                routing={routing}
                                slug={row.slug}
                                work={work}
                                cell={row.cells[work]}
                                cost={work === 'threads' ? 0 : (row.costs?.[work] ?? 0)}
                                armed={armed}
                                onPick={(accountId) => {
                                    const target = routing.accounts.find((account) => account.id === (accountId ?? routing.defaults[work].accountId));
                                    onRoute([{ repo: row.slug, work, claude_account_id: accountId }], `${repoLabel(row.slug)}: ${WORK_LABEL[work]} on ${target?.name ?? 'the shared account'}`);
                                }}
                            />
                        ))}
                    </div>
                ))}
                {shown === 0 && query !== '' && <div className="border-b border-hair px-[18px] py-6 text-center text-[13px] text-muted">No repository matches "{query}"</div>}
                <div className="flex flex-wrap justify-between gap-3 px-[18px] py-2.5 text-[12px] text-muted">
                    <span>
                        {query !== '' ? `${shown} found` : `${shown} of ${total} repositories`}
                        {query === '' && shown < total && <> · <button type="button" className="rounded-[3px] text-accent-text hover:underline" onClick={() => setShowsAll(true)}>Show all</button></>}
                    </span>
                    <span>Amounts: last 7 days</span>
                </div>
            </Card>
        </section>
    );
}
