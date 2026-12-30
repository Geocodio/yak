import { router } from '@inertiajs/react';
import { Button, Menu, toast } from '@geocodio/console-ui';
import { useState } from 'react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { destroy as endStandIn, store as startStandIn } from '@/routes/settings/claude-accounts/stand-in';
import { run as runStoppedReviews } from '@/routes/settings/claude-accounts/stopped-reviews';
import type { RoutedAccount, Routing } from '@/types/claudeAccounts';
import { ALL_REPOSITORIES, canRoute, fallbackOf, formatMoment, plural, stopBanners, teamRoutesOn, type RouteChange, type StopBanner } from './routes';

type Props = {
    routing: Routing;
    only: string[];
    onRoute: (changes: RouteChange[], message: string) => void;
    onReplaceSecret: (accountId: number) => void;
};

function textOf({ account, kind, repos }: StopBanner, standIn: RoutedAccount | undefined, fallback: RoutedAccount | undefined): { title: string; details: string[] } {
    const reviews = account.stoppedReviews.length > 0 ? [`${plural(account.stoppedReviews.length, 'Yak check')} stopped`] : [];
    const where = repos.length > 3 ? `${repos.slice(0, 2).join(', ')} and ${repos.length - 2} more` : repos.join(', ');
    const limit = `${account.name} reached its ${account.stop?.window === 'five_hour' ? '5-hour' : 'weekly'} limit`;

    switch (kind) {
        case 'limit':
            return { title: limit, details: [where, ...reviews, ...(account.stop?.resetsAt ? [`resets ${formatMoment(account.stop.resetsAt)}`] : [])] };
        case 'fallback':
            return {
                title: `${limit}. New team work runs on ${fallback?.name}.`,
                details: [
                    `Until ${formatMoment(account.standIn?.until ?? '')}`,
                    ...(account.waitingThreads > 0 ? [`${plural(account.waitingThreads, 'thread')} that already started ${account.waitingThreads === 1 ? 'waits' : 'wait'} for that time`] : []),
                    ...(account.stoppedReviews.length > 0 ? [`${plural(account.stoppedReviews.length, 'stopped Yak check')} ${account.stoppedReviews.length === 1 ? 'runs' : 'run'} again on it`] : []),
                ],
            };
        case 'bothLimited': {
            const resets = [account, fallback].flatMap((one) => (one?.stop?.resetsAt ? [{ name: one.name, at: one.stop.resetsAt }] : [])).sort((a, b) => a.at.localeCompare(b.at))[0];

            return { title: `${account.name} and ${fallback?.name} reached their limits. Team work waits.`, details: [...(resets ? [`${resets.name} resets first, ${formatMoment(resets.at)}`] : []), ...reviews] };
        }
        case 'fallbackBroken':
            return { title: `${limit} and the fallback ${fallback?.name} needs a new secret. Team work waits.`, details: [where, ...reviews] };
        case 'secret':
            return { title: `${account.name} needs a new secret`, details: [where, ...reviews] };
        case 'standIn':
            return { title: `${standIn?.name ?? 'The shared account'} runs the ${standIn?.isShared === false ? 'checks and setup' : 'team work'} of ${account.name} until ${formatMoment(account.standIn?.until ?? '')}`, details: [where, ...reviews] };
        case 'reviews':
            return { title: `${plural(account.stoppedReviews.length, 'Yak check')} stopped on ${account.name}`, details: [[...new Set(account.stoppedReviews.map((review) => review.repo))].join(', ')] };
    }
}

/** What stopped, and the decision it waits for. Only a fallback account that an admin chose takes work by itself. */
export function StopBanners({ routing, only, onRoute, onReplaceSecret }: Props) {
    const [busy, setBusy] = useState<string | null>(null);
    const [started, setStarted] = useState<number[]>([]);
    const shared = routing.accounts.find((account) => account.id === routing.sharedAccountId);
    const fallback = fallbackOf(routing);

    const options = (key: string, onSuccess?: () => void) => ({
        only,
        preserveScroll: true,
        preserveState: true,
        onStart: () => setBusy(key),
        onFinish: () => setBusy(null),
        onSuccess,
    });

    const runReviews = (account: RoutedAccount) => router.post(runStoppedReviews.url(account.id), {}, options(`run-${account.id}`, () => {
        setStarted((current) => [...current, account.id]);
        toast.success(`${plural(account.stoppedReviews.length, 'Yak check')} started`);
    }));

    return stopBanners(routing).map((banner) => {
        const { account, kind } = banner;
        const hasReviews = banner.canRunReviews && account.stoppedReviews.length > 0 && !started.includes(account.id);

        if (kind === 'reviews' && !hasReviews) {
            return null;
        }

        const { title, details } = textOf(banner, routing.accounts.find((candidate) => candidate.id === account.standIn?.accountId), fallback);
        const isStopped = kind === 'limit' || kind === 'secret' || kind === 'bothLimited' || kind === 'fallbackBroken';
        const isReady = (cover: RoutedAccount | undefined): cover is RoutedAccount => cover !== undefined && cover.id !== account.id && cover.usable && cover.stop === null;
        // The fallback account can cover a shared account too; the default shared one only a person's own.
        const cover = kind !== 'limit' ? undefined : isReady(fallback) ? fallback : !account.isShared && isReady(shared) ? shared : undefined;
        const targets = routing.accounts.filter((candidate) => candidate.id !== account.id && candidate.stop === null && canRoute(routing, ALL_REPOSITORIES, 'reviews', candidate));
        const move = (target: RoutedAccount) => onRoute(teamRoutesOn(routing, account.id).map((route) => ({ ...route, claude_account_id: target.id })), `The team work of ${account.name} runs on ${target.name}`);

        return (
            <div key={account.id} role={isStopped ? 'alert' : 'status'} className={`flex flex-wrap items-center gap-x-5 gap-y-3 rounded-card px-4 py-3.5 ${isStopped ? 'bg-fail-soft' : kind === 'fallback' ? 'bg-warn-soft' : 'bg-panel-2'}`} data-testid={`stop-banner-${account.id}`}>
                <div className="min-w-0 flex-[1_1_300px]">
                    <div className="text-[13.5px] font-semibold">{title}</div>
                    <div className="text-[13px] text-muted">{details.filter((detail) => detail !== '').join(' · ')}</div>
                </div>
                <div className="flex flex-wrap gap-2">
                    {cover && <Button variant="primary" pending={busy === `stand-in-${account.id}`} onClick={() => router.post(startStandIn.url(account.id), {}, options(`stand-in-${account.id}`))}>Use {cover.name} until the reset</Button>}
                    {kind === 'fallbackBroken' && fallback?.canManage && <Button variant="primary" onClick={() => onReplaceSecret(fallback.id)}>Replace secret</Button>}
                    {kind === 'secret' && <Button variant="primary" onClick={() => onReplaceSecret(account.id)}>Replace secret</Button>}
                    {isStopped && targets.length > 0 && (
                        <Menu
                            align="end"
                            className="h-8 rounded-control border border-hair-strong bg-panel px-3 text-[13px] font-medium hover:bg-panel-2"
                            trigger="Change account"
                            items={targets.map((target) => ({ key: String(target.id), label: target.name, icon: <AccountMark appearance={target} size={18} />, onSelect: () => move(target) }))}
                        />
                    )}
                    {hasReviews && <Button variant="primary" pending={busy === `run-${account.id}`} onClick={() => runReviews(account)}>Run {plural(account.stoppedReviews.length, 'Yak check')}</Button>}
                    {(kind === 'standIn' || kind === 'fallback') && <Button variant="secondary" pending={busy === `undo-${account.id}`} onClick={() => router.delete(endStandIn.url(account.id), options(`undo-${account.id}`))}>{kind === 'fallback' ? `Stop using ${fallback?.name}` : 'Undo'}</Button>}
                </div>
            </div>
        );
    });
}
