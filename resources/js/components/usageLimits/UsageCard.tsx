import { Link, router } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Ban, HandHelping, Info, PowerOff, TrendingUp, TriangleAlert } from 'lucide-react';
import { useState } from 'react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { CoverDialog } from '@/components/usageLimits/CoverDialog';
import { cardPace, cardState, coverUntilText, meterViews, severityColor, type MeterView } from '@/pages/UsageLimits/usageLimits';
import { destroy as stopCover } from '@/routes/usage/cover';
import { claudeAccounts } from '@/routes/settings';
import { log as threadLog } from '@/routes/threads';
import type { UsageAccount } from '@/types/usageLimits';

const CHIP_ICONS = { stopped: PowerOff, limit: Ban, near: TriangleAlert } as const;

/** A note inside a card: a red callout for something that needs attention, a grey one for context. */
function Callout({ tone, icon, children, testId }: { tone: 'fail' | 'muted' | 'accent'; icon: React.ReactNode; children: React.ReactNode; testId?: string }) {
    return (
        <div className={cn('flex gap-2 rounded-control px-3 py-2.5 text-[12px] leading-normal', { fail: 'bg-fail-soft text-body', muted: 'bg-panel-2 text-muted', accent: 'bg-accent-soft text-body' }[tone])} data-testid={testId}>
            <span className={cn('mt-0.5 shrink-0', tone === 'fail' && 'text-fail')}>{icon}</span>
            <span>{children}</span>
        </div>
    );
}

function Meter({ view, hasReading, pace }: { view: MeterView | null; hasReading: boolean; pace: ReturnType<typeof cardPace> }) {
    if (view === null) {
        return null;
    }

    const fill = severityColor(view.percent);

    return (
        <div data-testid={`meter-${view.key}`}>
            <div className="flex items-baseline justify-between gap-2">
                <span className="text-[12px] font-medium text-muted">{view.label}</span>
                {hasReading && (
                    <span className="text-[22px] font-semibold leading-none tracking-[-0.01em] tabular-nums">
                        {view.percent}
                        <span className="ml-px text-[13px] font-medium text-muted">%</span>
                    </span>
                )}
            </div>
            <div role="img" aria-label={hasReading ? `${view.label}: ${view.percent}% used` : `${view.label}: no reading yet`} className="mt-[9px] h-2 rounded-pill" style={{ background: `color-mix(in oklab, ${fill} 16%, var(--panel))` }}>
                <div className="h-full rounded-pill" style={{ width: `${view.percent}%`, background: fill }} />
            </div>
            <div className="mt-[9px] text-[12px] text-muted">{hasReading ? view.resetText : 'No reading yet'}</div>
            {pace !== null && view.key === 'seven_day' && (pace.kind === 'warn' ? (
                <div className="mt-2 flex gap-[7px] rounded-control bg-fail-soft px-2.5 py-2 text-[12px] leading-normal" data-testid="pace-warning">
                    <TriangleAlert size={14} strokeWidth={2.25} className="mt-0.5 shrink-0 text-fail" aria-hidden="true" />
                    <span>{pace.text}</span>
                </div>
            ) : (
                <div className="mt-1.5 flex gap-[7px] text-[12px] leading-normal text-muted">
                    <TrendingUp size={14} className="mt-0.5 shrink-0" aria-hidden="true" />
                    <span>{pace.text}</span>
                </div>
            ))}
        </div>
    );
}

export function UsageCard({ account, now, coverOptions = [] }: { account: UsageAccount; now: number; coverOptions?: UsageAccount[] }) {
    const [isCovering, setIsCovering] = useState(false);
    const state = cardState(account, now);
    const views = meterViews(account, now);
    const five = views.find((view) => view.key === 'five_hour') ?? null;
    const weekly = views.find((view) => view.key === 'seven_day') ?? null;
    const fable = views.find((view) => view.key === 'fable') ?? null;
    const canCover = account.coverUntil !== null && account.cover === null && coverOptions.length > 0;
    // An account without a reading yet shows both limits as empty tracks.
    const shown = state.hasReading ? [five, weekly, fable] : [{ key: 'five_hour', label: '5-hour limit', percent: 0, isReset: false, resetText: '', atLimit: false } as MeterView, { key: 'seven_day', label: 'Weekly limit', percent: 0, isReset: false, resetText: '', atLimit: false } as MeterView];
    const pace = state.isStopped ? null : cardPace(account, now);
    const Chip = state.chip === null ? null : CHIP_ICONS[state.chip.icon];

    return (
        <article className="flex flex-col gap-[18px] rounded-card border border-hair bg-panel px-4 pb-[18px] pt-4 shadow-card" data-testid="usage-card" data-account={account.name}>
            <div className="flex items-center gap-2.5">
                <AccountMark appearance={account} size={28} />
                <div className="min-w-0 flex-1">
                    <div className="flex items-center gap-1.5">
                        <h3 className="truncate text-[13.5px] font-semibold">{account.name}</h3>
                        {account.isShared && <span className="rounded-chip bg-panel-2 px-1.5 py-px text-[11px] font-medium text-muted">Shared</span>}
                    </div>
                    <div className="mt-[3px] flex items-center gap-1.5 text-[11.5px] text-muted">
                        <span className={cn('size-1.5 shrink-0 rounded-full', state.isFresh && !state.isStopped ? 'bg-ok' : 'bg-idle')} aria-hidden="true" />
                        <span className="truncate">{state.readText}</span>
                    </div>
                </div>
                {account.cover !== null ? (
                    <span className="inline-flex h-[22px] shrink-0 items-center gap-[5px] rounded-pill bg-accent-soft px-2 text-[11.5px] font-medium" data-testid="usage-chip">
                        <HandHelping size={12} strokeWidth={2.25} className="text-accent-text" aria-hidden="true" />
                        Covered by {account.cover.accountName}
                    </span>
                ) : account.covering.length > 0 ? (
                    <span className="inline-flex h-[22px] shrink-0 items-center gap-[5px] rounded-pill bg-accent-soft px-2 text-[11.5px] font-medium" data-testid="usage-chip">
                        <HandHelping size={12} strokeWidth={2.25} className="text-accent-text" aria-hidden="true" />
                        Covering {account.covering[0].sharedName}
                    </span>
                ) : state.chip !== null && Chip !== null && (
                    <span className="inline-flex h-[22px] shrink-0 items-center gap-[5px] rounded-pill bg-fail-soft px-2 text-[11.5px] font-medium" data-testid="usage-chip">
                        <Chip size={12} strokeWidth={2.25} className="text-fail" aria-hidden="true" />
                        {state.chip.label}
                    </span>
                )}
            </div>

            <div className={cn('flex flex-col gap-[18px]', state.isStopped && 'opacity-50')}>
                {shown.map((view) => view !== null && <Meter key={view.key} view={view} hasReading={state.hasReading} pace={pace} />)}
            </div>

            {state.hasReading && !account.hasFiveHour && (
                <Callout tone="muted" icon={<Info size={14} aria-hidden="true" />}>This plan has a weekly limit only, no 5-hour limit.</Callout>
            )}
            {(state.atLimit || canCover) && account.isShared && account.cover === null && (
                <Callout tone="fail" icon={<Ban size={14} strokeWidth={2.25} aria-hidden="true" />} testId="limit-callout">
                    <span className="flex flex-col items-start gap-2.5">
                        <span>
                            Work on this account waits for the reset.
                            {(account.blockedThreads ?? 0) > 0 && ` ${account.blockedThreads} ${account.blockedThreads === 1 ? 'thread is' : 'threads are'} waiting now.`}{' '}
                            {(account.blockedThreads ?? 0) > 0 && <Link href={threadLog.url()} className="text-accent-text hover:underline">See waiting threads</Link>}
                        </span>
                        {canCover && (
                            <Button variant="primary" onClick={() => setIsCovering(true)} data-testid="cover-open">
                                Cover with my account
                            </Button>
                        )}
                    </span>
                </Callout>
            )}
            {account.cover !== null && (
                <Callout tone="accent" icon={<HandHelping size={14} strokeWidth={2.25} className="text-accent-text" aria-hidden="true" />} testId="cover-callout">
                    <span className="flex flex-col items-start gap-2.5">
                        <span>
                            Yak checks run on {account.cover.accountName} until {coverUntilText(account.cover.until, now)}. {account.cover.isMine ? 'Covered by you.' : account.cover.ownerName !== '' && `Covered by ${account.cover.ownerName}.`}
                        </span>
                        {account.cover.canStop && (
                            <Button variant="secondary" onClick={() => router.delete(stopCover.url(account.id), { preserveScroll: true })} data-testid="cover-stop">
                                Stop covering
                            </Button>
                        )}
                    </span>
                </Callout>
            )}
            {account.covering.map((covering) => (
                <Callout key={covering.sharedName} tone="muted" icon={<HandHelping size={14} aria-hidden="true" />} testId="covering-callout">
                    Covering {covering.sharedName}'s checks until {coverUntilText(covering.until, now)}.
                </Callout>
            ))}
            {canCover && account.coverUntil !== null && <CoverDialog shared={account} until={account.coverUntil} options={coverOptions} now={now} open={isCovering} onOpenChange={setIsCovering} />}
            {state.isStopped && (
                <Callout tone="fail" icon={<PowerOff size={14} strokeWidth={2.25} aria-hidden="true" />} testId="stopped-callout">
                    This account stopped working, so no tasks run on it. <Link href={claudeAccounts.url()} className="text-accent-text hover:underline">Open account settings</Link>
                </Callout>
            )}
            {!state.hasReading && !state.isStopped && (
                <Callout tone="muted" icon={<Info size={14} aria-hidden="true" />} testId="no-reading-callout">
                    Start a task on this account, or wait for one that uses it. The numbers appear within a minute of it starting.
                </Callout>
            )}
        </article>
    );
}
