import { Link, router } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { Fragment, useState } from 'react';
import { breakdownFor, DEFAULT_DAYS, firstBusyAccount, GROUPS, nextLimit, PAGE_SIZE, PERIODS, periodLabel, shareBars, usd } from '@/pages/UsageLimits/usageBreakdown';
import { shortDate } from '@/pages/UsageLimits/usageLimits';
import type { UsageAccount, UsageDetail, UsageGroup, UsagePeriod, UsageShare } from '@/types/usageLimits';

const head = 'border-b border-hair px-4 py-[9px] text-right text-[11.5px] font-medium text-muted first:text-left';
const cell = 'border-b border-hair px-4 py-[11px] text-right tabular-nums';

type Fetch = { group: UsageGroup; limit: number; state: 'loading' | 'failed' | 'done' };

function Picker<T extends string | number>({ label, options, value, onChange, text }: { label: string; options: readonly T[]; value: T; onChange: (next: T) => void; text: (option: T) => string }) {
    return (
        <div role="group" aria-label={label} className="flex gap-0.5 rounded-control bg-panel-2 p-0.5">
            {options.map((option) => (
                <button key={option} type="button" aria-pressed={option === value} onClick={() => onChange(option)} className={cn('h-6 rounded-chip px-2.5 text-[12px] text-muted hover:text-body', option === value && 'bg-panel font-medium text-body shadow-card')}>
                    {text(option)}
                </button>
            ))}
        </div>
    );
}

function Shares({ title, shares, color }: { title: string; shares: UsageShare[]; color: string }) {
    return (
        <div>
            <h4 className="mb-2 text-[12px] font-semibold text-muted">{title}</h4>
            {shares.length === 0 ? <p className="text-[12px] text-muted">None</p> : shareBars(shares).map((bar) => (
                <div key={bar.name} className="grid grid-cols-[minmax(0,9.5em)_minmax(0,1fr)_4.5em_3em] items-center gap-2.5 py-[3px] text-[12.5px] tabular-nums">
                    <span className="truncate">{bar.name}</span>
                    <span className="h-1.5 overflow-hidden rounded-pill bg-panel-2"><span className="block h-full rounded-pill" style={{ width: `${bar.width}%`, background: color }} /></span>
                    <span className="text-right">{usd(bar.costUsd)}</span>
                    <span className="text-right text-muted">{bar.percent}%</span>
                </div>
            ))}
        </div>
    );
}

function Detail({ detail, group, fetch, onMore, onRetry }: { detail: UsageDetail | null; group: (typeof GROUPS)[number]; fetch: Fetch; onMore: (limit: number) => void; onRetry: () => void }) {
    if (detail === null) {
        return fetch.state === 'failed'
            ? <p className="text-[12.5px] text-muted">Could not load the detail. <button type="button" onClick={onRetry} className="text-accent-text hover:underline">Try again</button></p>
            : <p className="text-[12.5px] text-muted" aria-busy="true">Loading…</p>;
    }

    const more = nextLimit(fetch.limit, detail.itemCount);

    return (
        <div className="flex flex-col gap-4" data-testid="usage-detail">
            <div className="grid gap-x-8 gap-y-5 [grid-template-columns:repeat(auto-fit,minmax(min(300px,100%),1fr))]">
                {detail.byPart !== null && <Shares title="By part" shares={detail.byPart} color={group.color} />}
                <Shares title="By model" shares={detail.byModel} color={group.color} />
            </div>
            {detail.items.length > 0 && (
                <div>
                    <table className="w-full border-separate border-spacing-0 text-[12.5px]">
                        <thead>
                            <tr><th scope="col" className={cn(head, 'pl-0')}>{group.item}</th><th scope="col" className={cn(head, 'hidden sm:table-cell')}>Last run</th><th scope="col" className={cn(head, 'pr-0')}>API value</th></tr>
                        </thead>
                        <tbody>
                            {detail.items.map((item, index) => (
                                <tr key={`${item.url ?? item.title}-${index}`} data-testid="usage-item">
                                    <td className={cn(cell, 'pl-0 text-left')}>
                                        {item.url === null ? item.title : <Link href={item.url} className="hover:text-accent-text hover:underline">{item.title}</Link>}
                                        {item.detail !== '' && <span className="mt-px block text-[11.5px] text-muted">{item.detail}</span>}
                                    </td>
                                    <td className={cn(cell, 'hidden sm:table-cell')}>{shortDate(Date.parse(item.lastAt))}</td>
                                    <td className={cn(cell, 'pr-0')}>{usd(item.costUsd)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                    <div className="mt-2.5 flex items-center justify-between gap-3 text-[12px] text-muted">
                        <span>Showing {detail.items.length} of {detail.itemCount.toLocaleString('en-US')}, most usage first</span>
                        {more !== null && <button type="button" disabled={fetch.state === 'loading'} onClick={() => onMore(more)} className="h-7 rounded-control border border-hair bg-panel px-2.5 text-body shadow-card hover:bg-panel-2 disabled:opacity-60" data-testid="usage-more">Show {Math.min(PAGE_SIZE, more - fetch.limit)} more</button>}
                    </div>
                </div>
            )}
        </div>
    );
}

/** Where an account's usage goes: four kinds of work, each opening in place to its parts, models and biggest items. */
export function UsageBreakdown({ accounts, periods, detail }: { accounts: UsageAccount[]; periods: UsagePeriod[]; detail: UsageDetail | undefined }) {
    const [accountId, setAccountId] = useState(() => firstBusyAccount(periods, accounts.map((account) => account.id)));
    const [days, setDays] = useState<number>(DEFAULT_DAYS);
    const [fetch, setFetch] = useState<Fetch | null>(null);

    if (accountId === null) {
        return null;
    }

    const breakdown = breakdownFor(periods, accountId, days);
    const open = fetch === null ? null : GROUPS.find((group) => group.key === fetch.group) ?? null;
    const current = detail !== undefined && fetch !== null && detail.accountId === accountId && detail.days === days && detail.group === fetch.group ? detail : null;

    const load = (group: UsageGroup, limit: number, account = accountId, period = days) => {
        setFetch({ group, limit, state: 'loading' });
        router.reload({
            only: ['usageDetail'],
            data: { detail: { account, group, days: period, limit } },
            preserveUrl: true,
            onSuccess: () => setFetch((previous) => (previous?.group === group && previous.limit === limit ? { ...previous, state: 'done' } : previous)),
            onError: () => setFetch((previous) => (previous?.group === group && previous.limit === limit ? { ...previous, state: 'failed' } : previous)),
            onCancel: () => setFetch((previous) => (previous?.group === group && previous.limit === limit && previous.state === 'loading' ? { ...previous, state: 'failed' } : previous)),
        });
    };
    const reopen = (account: number, period: number) => {
        if (fetch !== null) {
            load(fetch.group, PAGE_SIZE, account, period);
        }
    };

    return (
        <section aria-labelledby="breakdown-heading" className="flex flex-col gap-3" data-testid="usage-breakdown">
            <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                <h2 id="breakdown-heading" className="text-[14px] font-semibold">Where usage goes</h2>
                <div className="flex flex-wrap gap-2">
                    {accounts.length > 1 && <Picker label="Account" options={accounts.map((account) => account.id)} value={accountId} text={(id) => accounts.find((account) => account.id === id)?.name ?? ''} onChange={(id) => { setAccountId(id); reopen(id, days); }} />}
                    <Picker label="Period" options={PERIODS} value={days as (typeof PERIODS)[number]} text={periodLabel} onChange={(period) => { setDays(period); reopen(accountId, period); }} />
                </div>
            </div>

            <div className="rounded-card border border-hair bg-panel p-4 shadow-card">
                <div className="mb-2.5 flex items-baseline gap-2.5">
                    <strong className="text-[22px] font-semibold tabular-nums" data-testid="breakdown-total">{usd(breakdown.total)}</strong>
                    <span className="text-[12px] text-muted">API value of {breakdown.runs.toLocaleString('en-US')} runs</span>
                </div>
                <div role="img" aria-label={breakdown.rows.map((row) => `${row.label} ${row.percent}%`).join(', ')} className="mb-4 flex h-3.5 gap-0.5 overflow-hidden rounded-[4px] bg-panel-2">
                    {breakdown.rows.filter((row) => row.costUsd > 0).map((row) => <span key={row.key} className="h-full" style={{ width: `${(row.costUsd / breakdown.total) * 100}%`, background: row.color }} />)}
                </div>

                <table className="w-full border-separate border-spacing-0 text-[12.5px]">
                    <thead>
                        <tr>
                            <th scope="col" className={cn(head, 'pl-0')}>Work</th>
                            <th scope="col" className={head}>Runs</th>
                            <th scope="col" className={cn(head, 'hidden sm:table-cell')}>Per run</th>
                            <th scope="col" className={head}>API value</th>
                            <th scope="col" className={cn(head, 'pr-0')}>Share</th>
                        </tr>
                    </thead>
                    <tbody>
                        {breakdown.rows.map((row) => {
                            const isOpen = open?.key === row.key;

                            return (
                                <Fragment key={row.key}>
                                    <tr data-testid="breakdown-row" data-group={row.key}>
                                        <th scope="row" className={cn(cell, 'pl-0 text-left font-normal')}>
                                            <button type="button" aria-expanded={isOpen} disabled={row.runs === 0} onClick={() => (isOpen ? setFetch(null) : load(row.key, PAGE_SIZE))} className="flex items-center gap-2 text-left disabled:cursor-default">
                                                <ChevronRight size={14} aria-hidden="true" className={cn('text-muted transition-transform motion-reduce:transition-none', isOpen && 'rotate-90', row.runs === 0 && 'opacity-0')} />
                                                <span className="size-2.5 rounded-[2px]" style={{ background: row.color }} aria-hidden="true" />
                                                {row.label}
                                            </button>
                                        </th>
                                        <td className={cell}>{row.runs.toLocaleString('en-US')}</td>
                                        <td className={cn(cell, 'hidden sm:table-cell')}>{row.perRun === null ? '–' : usd(row.perRun)}</td>
                                        <td className={cell}>{usd(row.costUsd)}</td>
                                        <td className={cn(cell, 'pr-0')}>
                                            <span className="flex items-center justify-end gap-2">
                                                <span className="hidden h-1.5 w-[90px] overflow-hidden rounded-pill bg-panel-2 sm:block"><span className="block h-full rounded-pill" style={{ width: `${row.percent}%`, background: row.color }} /></span>
                                                {row.percent}%
                                            </span>
                                        </td>
                                    </tr>
                                    {isOpen && open !== null && fetch !== null && (
                                        <tr>
                                            <td colSpan={5} className="border-b border-hair bg-panel-2/40 py-4 pl-6 pr-0 sm:pr-4">
                                                <Detail detail={current} group={open} fetch={fetch} onMore={(limit) => load(open.key, limit)} onRetry={() => load(open.key, fetch.limit)} />
                                            </td>
                                        </tr>
                                    )}
                                </Fragment>
                            );
                        })}
                    </tbody>
                </table>
            </div>
        </section>
    );
}
