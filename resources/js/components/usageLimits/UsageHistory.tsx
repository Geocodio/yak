import { cn } from '@geocodio/console-ui';
import { AccountMark } from '@/components/accounts/AccountMark';
import { UsageChart } from '@/components/usageLimits/UsageChart';
import { chartSub, highColor, LOW_COLOR, miniPeaks, severityColor, summarise, THRESHOLDS, thresholdText, times, waitText, weekRows } from '@/pages/UsageLimits/usageLimits';
import type { Threshold, UsageAccount } from '@/types/usageLimits';

const head = 'px-4 py-[9px] text-left text-[11.5px] font-medium text-muted';
const cell = 'border-b border-hair px-4 py-[11px] align-middle';
const sub = 'mt-px block text-[11.5px] text-muted';

function SharedChip() {
    return <span className="rounded-chip bg-panel-2 px-1.5 py-px text-[11px] font-medium text-muted">Shared</span>;
}

function rowStats(account: UsageAccount, threshold: Threshold) {
    const summary = summarise(account, threshold);

    return {
        hasHistory: account.weeks.length > 0,
        windows: summary.hasFiveHour ? { main: `${summary.windowsAbove} of ${summary.windowCount}`, sub: `${summary.windowsPercent}% of windows` } : { main: 'No 5-hour limit', sub: 'Weekly limit only' },
        weeks: `${summary.weeksAbove} of ${summary.weekCount}`,
        limit: { main: times(summary.limitCount), sub: summary.limitCount > 0 ? `${waitText(summary.waitMinutes)} waiting` : 'No waiting' },
    };
}

/** The 56 x 24 sketch of an account's weekly peaks. */
function MiniPeaks({ account, threshold }: { account: UsageAccount; threshold: Threshold }) {
    const peaks = miniPeaks(account.weeks, threshold);

    return (
        <div className="flex items-center gap-2.5">
            <svg width="56" height="24" viewBox="0 0 56 24" role="img" aria-label={peaks.label} className="shrink-0">
                <line x1="0" x2="56" y1={peaks.thresholdY} y2={peaks.thresholdY} stroke="var(--text-2)" strokeWidth="1" strokeDasharray="2 2" />
                {peaks.bars.map((bar) => <rect key={bar.x} x={bar.x} y={bar.y} width="8" height={bar.height} rx="1.5" fill={bar.isHigh ? highColor(threshold) : LOW_COLOR} opacity={bar.isCurrent ? 0.55 : 1} />)}
            </svg>
            {account.weeks.length > 0 && <span className="whitespace-nowrap text-[11.5px] tabular-nums text-muted">Top {peaks.top}%</span>}
        </div>
    );
}

export function ThresholdPicker({ threshold, onChange }: { threshold: Threshold; onChange: (next: Threshold) => void }) {
    return (
        <div className="flex items-center gap-2">
            <span id="threshold-label" className="text-[12px] text-muted">Threshold</span>
            <div role="group" aria-labelledby="threshold-label" className="flex gap-0.5 rounded-control bg-panel-2 p-0.5">
                {THRESHOLDS.map((value) => (
                    <button key={value} type="button" aria-pressed={value === threshold} onClick={() => onChange(value)} className={cn('h-6 rounded-chip px-2.5 text-[12px] text-muted hover:text-body', value === threshold && 'bg-panel font-medium text-body shadow-card')}>
                        {value}%
                    </button>
                ))}
            </div>
        </div>
    );
}

/** One row per account; picking a row picks the chart below. A list of buttons on a phone. */
export function ComparisonTable({ accounts, selectedId, onSelect, threshold, isDesktop }: { accounts: UsageAccount[]; selectedId: number; onSelect: (id: number) => void; threshold: Threshold; isDesktop: boolean }) {
    const text = thresholdText(threshold);

    if (!isDesktop) {
        return (
            <ul className="flex flex-col gap-2" data-testid="comparison-list">
                {accounts.map((account) => {
                    const stats = rowStats(account, threshold);
                    const isSelected = account.id === selectedId;

                    return (
                        <li key={account.id}>
                            <button type="button" aria-pressed={isSelected} onClick={() => onSelect(account.id)} className={cn('flex w-full flex-col gap-3 rounded-card border border-hair p-3 text-left shadow-card', isSelected ? 'bg-brand-soft' : 'bg-panel')} data-testid="comparison-row">
                                <span className="flex items-center gap-2.5">
                                    <Radio isOn={isSelected} />
                                    <AccountMark appearance={account} size={24} />
                                    <span className="text-[13px] font-medium">{account.name}</span>
                                    {account.isShared && <SharedChip />}
                                    <span className="ml-auto"><MiniPeaks account={account} threshold={threshold} /></span>
                                </span>
                                {stats.hasHistory ? (
                                    <span className="grid grid-cols-3 gap-2 text-[12px] tabular-nums">
                                        <span><span className="block text-[11px] text-muted">5-hour {text}</span><span className="font-medium">{stats.windows.main}</span></span>
                                        <span><span className="block text-[11px] text-muted">Weeks {text}</span><span className="font-medium">{stats.weeks}</span></span>
                                        <span><span className="block text-[11px] text-muted">Limit reached</span><span className="font-medium">{stats.limit.main}</span></span>
                                    </span>
                                ) : <span className="text-[12px] text-muted">No readings yet</span>}
                            </button>
                        </li>
                    );
                })}
            </ul>
        );
    }

    return (
        <div className="overflow-x-auto rounded-card border border-hair bg-panel shadow-card">
            <table className="w-full min-w-[720px] border-separate border-spacing-0 text-[12.5px]" data-testid="comparison-table">
                <thead>
                    <tr className="border-b border-hair">
                        <th scope="col" className={cn(head, 'w-[30%] border-b border-hair')}>Account</th>
                        <th scope="col" className={cn(head, 'w-[21%] border-b border-hair')}>5-hour windows {text}</th>
                        <th scope="col" className={cn(head, 'w-[14%] border-b border-hair')}>Weeks {text}</th>
                        <th scope="col" className={cn(head, 'w-[17%] border-b border-hair')}>Limit reached</th>
                        <th scope="col" className={cn(head, 'w-[18%] border-b border-hair')}>Weekly peaks</th>
                    </tr>
                </thead>
                <tbody>
                    {accounts.map((account, index) => {
                        const stats = rowStats(account, threshold);
                        const isSelected = account.id === selectedId;
                        const rowCell = cn(cell, isSelected && 'bg-brand-soft', index === accounts.length - 1 && 'border-b-0');

                        return (
                            <tr key={account.id} data-testid="comparison-row" data-selected={isSelected}>
                                <th scope="row" className={cn(rowCell, 'text-left font-normal')}>
                                    <button type="button" aria-pressed={isSelected} onClick={() => onSelect(account.id)} className="flex w-full items-center gap-2.5 text-left">
                                        <Radio isOn={isSelected} />
                                        <AccountMark appearance={account} size={24} />
                                        <span className="text-[13px] font-medium">{account.name}</span>
                                        {account.isShared && <SharedChip />}
                                    </button>
                                </th>
                                {stats.hasHistory ? (
                                    <>
                                        <td className={cn(rowCell, 'tabular-nums')} data-testid="windows-above"><span className="font-medium">{stats.windows.main}</span><span className={sub}>{stats.windows.sub}</span></td>
                                        <td className={cn(rowCell, 'font-medium tabular-nums')} data-testid="weeks-above">{stats.weeks}</td>
                                        <td className={cn(rowCell, 'tabular-nums')}><span className="font-medium">{stats.limit.main}</span><span className={sub}>{stats.limit.sub}</span></td>
                                        <td className={rowCell}><MiniPeaks account={account} threshold={threshold} /></td>
                                    </>
                                ) : <td colSpan={4} className={cn(rowCell, 'text-muted')}>No readings yet</td>}
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

function Radio({ isOn }: { isOn: boolean }) {
    return (
        <span aria-hidden="true" className={cn('grid size-3.5 shrink-0 place-items-center rounded-full border-[1.5px] bg-panel', isOn ? 'border-brand' : 'border-hair-strong')}>
            <span className={cn('size-1.5 rounded-full', isOn ? 'bg-brand' : 'bg-transparent')} />
        </span>
    );
}

function Legend({ account, threshold }: { account: UsageAccount; threshold: Threshold }) {
    return (
        <ul className="m-0 mt-1 flex list-none flex-wrap gap-x-4 gap-y-1.5 p-0 text-[11.5px] text-muted">
            <li className="flex items-center gap-1.5"><svg width="16" height="8" aria-hidden="true"><line x1="1" x2="15" y1="4" y2="4" stroke="var(--info)" strokeWidth="2" strokeLinecap="round" /></svg>Weekly use</li>
            <li className="flex items-center gap-1.5"><svg width="16" height="8" aria-hidden="true"><line x1="1" x2="15" y1="4" y2="4" stroke="var(--info)" strokeWidth="2" strokeDasharray="3 3" strokeLinecap="round" /></svg>At this pace</li>
            {account.hasFiveHour && <li className="flex items-center gap-1.5"><svg width="8" height="10" aria-hidden="true"><rect width="8" height="10" rx="1.5" fill={highColor(threshold)} /></svg>5-hour peak {thresholdText(threshold)}</li>}
            {account.hasFiveHour && <li className="flex items-center gap-1.5"><svg width="8" height="10" aria-hidden="true"><rect width="8" height="10" rx="1.5" fill={LOW_COLOR} /></svg>Below</li>}
            <li className="flex items-center gap-1.5"><svg width="16" height="8" aria-hidden="true"><line x1="0" x2="16" y1="4" y2="4" stroke="var(--text-2)" strokeWidth="1.5" strokeDasharray="4 3" /></svg>Threshold</li>
        </ul>
    );
}

export function ChartCard({ account, threshold, now, isDesktop }: { account: UsageAccount; threshold: Threshold; now: number; isDesktop: boolean }) {
    return (
        <section className="rounded-card border border-hair bg-panel px-4 pb-3 pt-4 shadow-card" aria-label={`${account.name} chart`} data-testid="chart-card">
            <div className="mb-2.5 flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
                <div className="flex min-w-0 items-center gap-2.5">
                    <AccountMark appearance={account} size={28} />
                    <div className="min-w-0">
                        <h3 className="text-[13.5px] font-semibold" data-testid="chart-title">{account.name}, last 5 weeks</h3>
                        <div className="mt-0.5 text-[12px] text-muted">{chartSub(account, now)}</div>
                    </div>
                </div>
                <Legend account={account} threshold={threshold} />
            </div>
            {account.weeks.length > 0 ? <UsageChart account={account} threshold={threshold} now={now} isNarrow={!isDesktop} /> : <p className="py-10 text-center text-[12.5px] text-muted">No readings for this account yet. The chart appears after its first task.</p>}
        </section>
    );
}

export function WeeksTable({ account, threshold, isDesktop }: { account: UsageAccount; threshold: Threshold; isDesktop: boolean }) {
    const rows = weekRows(account, threshold);
    const text = thresholdText(threshold);

    if (rows.length === 0) {
        return null;
    }

    const thisWeek = <span className="rounded-chip bg-brand-soft px-1.5 py-px text-[11px] font-medium text-brand">This week</span>;
    const peak = (row: (typeof rows)[number]) => (
        <div className="flex items-center gap-2.5">
            <span className="min-w-9 font-medium">{row.week.peak}%</span>
            <span aria-hidden="true" className="h-1 w-[72px] overflow-hidden rounded-pill bg-panel-2"><span className="block h-full rounded-pill" style={{ width: `${Math.min(100, row.week.peak)}%`, background: severityColor(row.week.peak) }} /></span>
            {row.week.isCurrent && <span className="text-[11.5px] text-muted">so far</span>}
        </div>
    );
    const windows = (row: (typeof rows)[number]) => (account.hasFiveHour ? `${row.windowsAbove} of ${row.windowCount}` : 'No 5-hour limit');
    const limit = (row: (typeof rows)[number]) => (row.limitCount === 0 ? 'None' : times(row.limitCount));

    return (
        <section className="rounded-card border border-hair bg-panel shadow-card" aria-label={`${account.name} by week`} data-testid="weeks-table">
            <h3 className="px-4 pb-0.5 pt-[13px] text-[13px] font-semibold">{account.name} by week</h3>
            {isDesktop ? (
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[680px] border-separate border-spacing-0 text-[12.5px]">
                        <thead>
                            <tr>
                                <th scope="col" className={cn(head, 'w-[26%] border-b border-hair')}>Week</th>
                                <th scope="col" className={cn(head, 'w-[22%] border-b border-hair')}>Weekly peak</th>
                                <th scope="col" className={cn(head, 'w-[20%] border-b border-hair')}>5-hour windows {text}</th>
                                <th scope="col" className={cn(head, 'w-[16%] border-b border-hair')}>Limit reached</th>
                                <th scope="col" className={cn(head, 'w-[16%] border-b border-hair')}>Time waiting</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((row, index) => {
                                const rowCell = cn(cell, 'tabular-nums', index === rows.length - 1 && 'border-b-0');

                                return (
                                    <tr key={row.week.startsAt}>
                                        <th scope="row" className={cn(rowCell, 'text-left font-normal')}><span className="inline-flex items-center gap-2 font-medium">{row.range}{row.week.isCurrent && thisWeek}</span></th>
                                        <td className={rowCell}>{peak(row)}</td>
                                        <td className={rowCell}>{windows(row)}</td>
                                        <td className={rowCell}>{limit(row)}</td>
                                        <td className={rowCell}>{waitText(row.waitMinutes)}</td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            ) : (
                <ul className="m-0 list-none p-0">
                    {rows.map((row) => (
                        <li key={row.week.startsAt} className="flex flex-col gap-2.5 border-t border-hair px-4 py-3 first:mt-2 text-[12px] tabular-nums">
                            <span className="inline-flex flex-wrap items-center gap-2 text-[12.5px] font-medium">{row.range}{row.week.isCurrent && thisWeek}</span>
                            <div><span className="mb-1 block text-[11px] text-muted">Weekly peak</span>{peak(row)}</div>
                            <div className="grid grid-cols-3 gap-2">
                                <span><span className="block text-[11px] text-muted">5-hour {text}</span>{windows(row)}</span>
                                <span><span className="block text-[11px] text-muted">Limit reached</span>{limit(row)}</span>
                                <span><span className="block text-[11px] text-muted">Time waiting</span>{waitText(row.waitMinutes)}</span>
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}
