import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Button, EmptyState, PageHeader } from '@geocodio/console-ui';
import { Gauge, Info, Plus, Settings } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { UsageBreakdown } from '@/components/usageLimits/UsageBreakdown';
import { UsageCard } from '@/components/usageLimits/UsageCard';
import { ChartCard, ComparisonTable, ThresholdPicker, WeeksTable } from '@/components/usageLimits/UsageHistory';
import { AppLayout } from '@/layouts/AppLayout';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { claudeAccounts } from '@/routes/settings';
import type { PageProps } from '@/types/shared';
import type { Threshold, UsageLimitsPage } from '@/types/usageLimits';
import { clockTime, DEFAULT_THRESHOLD, historyProgress } from './usageLimits';

type Props = PageProps<UsageLimitsPage>;

const POLL_MS = 60_000;

/** The current time, refreshed between polls so "Resets in 48 min" keeps counting down. */
function useNow(): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 30_000);

        return () => window.clearInterval(timer);
    }, []);

    return now;
}

export default function Index({ now: serverNow, accounts, firstSampleAt, historyDays, hasOwnAccount, coverAccountIds, breakdown, usageDetail }: Props) {
    usePoll(POLL_MS, { only: ['now', 'accounts', 'firstSampleAt', 'hasOwnAccount', 'coverAccountIds', 'breakdown'] });

    const now = useNow();
    const isDesktop = useMediaQuery('(min-width: 1024px)');
    const [threshold, setThreshold] = useState<Threshold>(DEFAULT_THRESHOLD);
    const [pickedId, setPickedId] = useState<number | null>(null);
    const selected = accounts.find((account) => account.id === pickedId) ?? accounts.find((account) => account.weeks.length > 0) ?? accounts[0] ?? null;
    const progress = historyProgress(firstSampleAt, historyDays, now);
    const addAccount = () => router.visit(claudeAccounts.url());
    const coverOptions = accounts.filter((account) => coverAccountIds.includes(account.id));

    return (
        <>
            <Head title="Usage" />
            <PageHeader crumbs={['Usage']} actions={(
                <div className="flex items-center gap-4">
                    <span className="flex items-center gap-1.5 text-[12px] text-muted" data-testid="live-status"><span className="size-1.5 rounded-full bg-ok" aria-hidden="true" />Live, updated {clockTime(Date.parse(serverNow))}</span>
                    <Link href={claudeAccounts.url()} className="flex items-center gap-1.5 rounded-[3px] text-[12px] text-accent-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent" data-testid="manage-accounts"><Settings size={13} aria-hidden="true" />Manage accounts</Link>
                </div>
            )} />

            <div className="min-h-0 flex-1 overflow-auto outline-none" tabIndex={0} role="region" aria-label="Usage">
                <div className="mx-auto flex max-w-[1120px] flex-col gap-9 px-4 pb-14 pt-6 sm:px-8">
                    {accounts.length === 0 ? (
                        <div className="rounded-card border border-hair bg-panel p-4 shadow-card" data-testid="no-accounts">
                            <EmptyState icon={<Gauge size={18} />} title="No accounts to show" body="Limits appear here once an account is connected. Ask an admin to add the shared Yak account, or add your own." action={<Button variant="primary" icon={<Plus size={14} />} onClick={addAccount}>Add an account</Button>} />
                        </div>
                    ) : (
                        <>
                            <section aria-labelledby="now-heading" className="flex flex-col gap-3.5">
                                <div>
                                    <h2 id="now-heading" className="text-[14px] font-semibold">Right now</h2>
                                    <p className="mt-1 max-w-[640px] text-[12.5px] leading-normal text-muted">How close each account is to its 5-hour, weekly and Fable limits. Yak reads the numbers from every task it runs, so an account that has been idle shows its last reading.</p>
                                </div>
                                <div className="grid gap-3 [grid-template-columns:repeat(auto-fit,minmax(min(290px,100%),1fr))]">
                                    {accounts.map((account) => <UsageCard key={account.id} account={account} now={now} coverOptions={coverOptions} />)}
                                </div>
                                {!hasOwnAccount && (
                                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-card border border-hair bg-panel px-4 py-3 shadow-card" data-testid="shared-only">
                                        <div>
                                            <h3 className="text-[13px] font-semibold">Your tasks run on the shared Yak account</h3>
                                            <p className="mt-0.5 text-[12.5px] text-muted">Add your own account to keep your work off the shared limits.</p>
                                        </div>
                                        <Button variant="secondary" icon={<Plus size={14} />} onClick={addAccount}>Add an account</Button>
                                    </div>
                                )}
                            </section>

                            <UsageBreakdown accounts={accounts} periods={breakdown} detail={usageDetail} />

                            <section aria-labelledby="history-heading" className="flex flex-col gap-3">
                                <div className="flex flex-wrap items-end justify-between gap-x-6 gap-y-3">
                                    <div>
                                        <h2 id="history-heading" className="text-[14px] font-semibold">Last 5 weeks</h2>
                                        <p className="mt-1 max-w-[640px] text-[12.5px] leading-normal text-muted">Each account's last five weekly windows. Pick an account to see its chart.</p>
                                    </div>
                                    <ThresholdPicker threshold={threshold} onChange={setThreshold} />
                                </div>

                                {progress?.isFilling && (
                                    <div className="rounded-card border border-hair bg-panel px-4 py-3.5 shadow-card" data-testid="history-filling">
                                        <h3 className="text-[13px] font-semibold">History is filling in</h3>
                                        <p className="mt-1 max-w-[640px] text-[12.5px] leading-normal text-muted">Yak started keeping readings on {progress.startedOn}. The chart and the tables show what it has so far, and reach 5 full weeks on {progress.completeOn}.</p>
                                        <div className="mt-3 flex items-center gap-3 text-[12px] text-muted">
                                            <span>Days recorded</span>
                                            <div role="img" aria-label={`${progress.daysRecorded} of ${historyDays} days recorded`} className="h-1.5 w-48 overflow-hidden rounded-pill bg-panel-2"><div className="h-full rounded-pill bg-brand" style={{ width: `${(progress.daysRecorded / historyDays) * 100}%` }} /></div>
                                            <span className="tabular-nums text-body">{progress.daysRecorded} of {historyDays}</span>
                                        </div>
                                    </div>
                                )}
                                {progress === null && (
                                    <div className="rounded-card border border-hair bg-panel px-4 py-3.5 shadow-card" data-testid="history-empty">
                                        <h3 className="text-[13px] font-semibold">History is filling in</h3>
                                        <p className="mt-1 max-w-[640px] text-[12.5px] leading-normal text-muted">Yak has not read a limit yet. The first reading comes with the next task, and the chart and tables build up from there.</p>
                                    </div>
                                )}

                                <ComparisonTable accounts={accounts} selectedId={selected?.id ?? 0} onSelect={setPickedId} threshold={threshold} isDesktop={isDesktop} />
                                {selected !== null && <ChartCard account={selected} threshold={threshold} now={now} isDesktop={isDesktop} />}
                                {selected !== null && <WeeksTable account={selected} threshold={threshold} isDesktop={isDesktop} />}
                            </section>

                            <p className="-mt-3 flex gap-2 text-[12px] leading-normal text-muted">
                                <Info size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
                                <span>You see your own accounts and the shared ones. API keys have no 5-hour or weekly limit, so they are not listed.</span>
                            </p>
                        </>
                    )}
                </div>
            </div>
        </>
    );
}

Index.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
