import { router, usePoll } from '@inertiajs/react';
import { Badge, Button, Menu, Spinner, cn, toast, type MenuItemSpec } from '@geocodio/console-ui';
import { ChevronDown, ChevronRight, Plus } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Meter } from '@/components/accounts/AccountCard';
import { AccountMark } from '@/components/accounts/AccountMark';
import { Card } from '@/components/accounts/AccountsSection';
import { update } from '@/routes/settings/claude-accounts/fallback';
import type { RoutedAccount, Routing } from '@/types/claudeAccounts';
import { fallbackChoices, fallbackOf, fallbackStatus, formatMoment, timeLeft, windowPassed, type FallbackChoice } from './routes';

type Props = {
    routing: Routing;
    only: string[];
    /** Set for a person who may add a shared account. */
    onAddShared?: () => void;
};

const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
const PICKER = `flex h-9 w-full items-center gap-2 rounded-control border border-hair-strong bg-panel pl-2 pr-2.5 text-left text-[13px] font-medium sm:w-[240px]`;

const SWITCHING_POLL_MS = 15_000;

/** The time now, again twice a minute, for the countdown to a reset. */
function useNow(): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        const timer = window.setInterval(() => setNow(Date.now()), 30_000);

        return () => window.clearInterval(timer);
    }, []);

    return now;
}

function hintOf({ account, runsAll, hasMostRoom }: FallbackChoice): string {
    if (!account.usable) {
        return 'needs a new secret';
    }

    if (account.stop !== null) {
        return 'at its limit';
    }

    if (runsAll) {
        return 'runs all team work';
    }

    return [account.weekly ? `${account.weekly.percent}% of week used` : 'no readings yet', hasMostRoom ? 'most room' : null].filter(Boolean).join(', ');
}

/** A person's own accounts and the shared ones are in one menu, so a shared one says so. */
const nameOf = (account: RoutedAccount): string => (account.isShared ? `${account.name} (shared)` : account.name);

/** The empty place where an account's mark would be. */
function NoAccount({ size }: { size: number }) {
    return <span className="inline-block shrink-0 rounded-[5px] border border-dashed border-hair-strong" style={{ width: size, height: size }} aria-hidden="true" />;
}

function Picker({ routing, pending, onPick }: { routing: Routing; pending: number | null | undefined; onPick: (accountId: number | null) => void }) {
    const isSaving = pending !== undefined;
    const chosenId = isSaving ? pending : routing.fallbackAccountId;
    const chosen = routing.accounts.find((account) => account.id === chosenId);
    const face = (
        <>
            {chosen ? <AccountMark appearance={chosen} size={22} /> : <NoAccount size={22} />}
            <span className={cn('min-w-0 flex-1 truncate', !chosen && 'text-muted')}>{chosen?.name ?? 'Off'}</span>
        </>
    );

    if (!routing.canRouteTeamWork) {
        return <div className={cn(PICKER, 'border-hair bg-panel-2')} data-testid="fallback-readonly">{face}</div>;
    }

    const choices = fallbackChoices(routing);
    const items: MenuItemSpec[] = [
        { key: 'off', label: 'Off', icon: <NoAccount size={18} />, checked: chosenId === null, onSelect: () => onPick(null), testId: 'fallback-off' },
        ...choices.map((choice, index) => {
            const hint = hintOf(choice);

            return {
                key: String(choice.account.id),
                label: hint ? `${nameOf(choice.account)}  ·  ${hint}` : nameOf(choice.account),
                icon: <AccountMark appearance={choice.account} size={18} />,
                checked: chosenId === choice.account.id,
                disabled: !choice.account.usable,
                dividerAbove: index === 0 || (choice.account.isShared && !choices[index - 1].account.isShared),
                onSelect: () => onPick(choice.account.id),
                testId: `fallback-choice-${choice.account.id}`,
            };
        }),
    ];

    return (
        <Menu
            align="end"
            className={cn(PICKER, 'hover:bg-panel-2', FOCUS)}
            aria-label={`Fallback account: ${chosen?.name ?? 'Off'}`}
            data-testid="fallback-picker"
            items={items}
            trigger={<>{face}{isSaving ? <Spinner /> : <ChevronDown size={14} className="shrink-0 text-muted" aria-hidden="true" />}</>}
        />
    );
}

function Dot({ tone }: { tone: 'ok' | 'warn' | 'fail' | 'idle' }) {
    return <span className={cn('inline-block size-2 shrink-0 rounded-pill', { ok: 'bg-ok', warn: 'bg-warn', fail: 'bg-fail', idle: 'bg-hair-strong' }[tone])} aria-hidden="true" />;
}

function End({ account, text }: { account: RoutedAccount; text: string }) {
    return (
        <span className="flex min-w-0 items-center gap-2.5">
            <AccountMark appearance={account} size={28} />
            <span className="min-w-0">
                <span className="block truncate text-[13px] font-medium">{account.name}</span>
                <span className="block truncate text-[12px] text-muted">{text}</span>
            </span>
        </span>
    );
}

/** One account that waits, the fallback that runs its team work, and how far the wait is. */
function Cover({ from, to, now }: { from: RoutedAccount; to: RoutedAccount; now: number }) {
    const until = from.standIn?.until ?? '';
    const passed = Math.round(windowPassed(from.stop?.window ?? null, until, now) * 100);

    return (
        <div className="flex flex-col gap-2.5" data-testid={`fallback-cover-${from.id}`}>
            <div className="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-x-4">
                <End account={from} text={`at its ${from.stop?.window === 'five_hour' ? '5-hour' : 'weekly'} limit`} />
                <span className="ml-3.5 flex w-3.5 rotate-90 items-center justify-center gap-1 text-muted sm:ml-0 sm:w-auto sm:rotate-0" aria-label="hands team work to" role="img">
                    {['', '[animation-delay:200ms]', '[animation-delay:400ms]'].map((delay) => <span key={delay} className={cn('size-1 animate-pulse rounded-pill bg-current motion-reduce:animate-none', delay)} />)}
                    <ChevronRight size={14} aria-hidden="true" />
                </span>
                <End account={to} text="runs new team work" />
                <span className="sm:ml-auto sm:text-right">
                    <span className="block text-[13px] font-medium tabular-nums">Back in {timeLeft(until, now)}</span>
                    <span className="block text-[12px] text-muted">{formatMoment(until)}</span>
                </span>
            </div>
            <div role="progressbar" aria-label={`Wait for the limit of ${from.name}`} aria-valuenow={passed} aria-valuemin={0} aria-valuemax={100} className="h-1 overflow-hidden rounded-pill bg-panel-2">
                <div className="h-full rounded-pill bg-warn transition-[width] duration-500 motion-reduce:transition-none" style={{ width: `${passed}%` }} />
            </div>
        </div>
    );
}

function Status({ routing }: { routing: Routing }) {
    const now = useNow();
    const fallback = fallbackOf(routing);
    const { status, covered } = fallbackStatus(routing);

    if (!fallback) {
        return null;
    }

    const lines = {
        standingBy: ['ok', 'Standing by', fallback.isMine ? 'Reviews, observations and setup of every repository can run on your account. New threads of teammates never do: they wait for the reset.' : null],
        covering: ['warn', 'Covering', null],
        idle: ['idle', 'Nothing to take over', `${fallback.name} already runs all team work. Route some work to another account, or pick another fallback.`],
        limited: ['fail', 'At its limit', `${fallback.name} can't take work until it resets${fallback.stop?.resetsAt ? `, ${formatMoment(fallback.stop.resetsAt)}` : ''}.`],
        broken: ['fail', 'Cannot take work', `${fallback.name} needs a new secret.`],
    } as const;
    const [tone, title, detail] = lines[status as keyof typeof lines];

    return (
        <div className="flex flex-col gap-3 border-t border-hair px-4 py-3.5" role="status" data-testid="fallback-status" data-status={status}>
            <div className="flex flex-wrap items-center gap-x-6 gap-y-2">
                <span className="flex items-center gap-2 text-[13px] font-medium"><Dot tone={tone} />{title}</span>
                {detail && <span className="min-w-0 flex-[1_1_260px] text-[12.5px] text-muted">{detail}</span>}
                {status === 'standingBy' && (fallback.weekly || fallback.fiveHour) && (
                    <span className="ml-auto flex w-full gap-4 sm:w-[300px]">
                        {fallback.fiveHour && <Meter label="5-hour" meter={fallback.fiveHour} />}
                        {fallback.weekly && <Meter label="Weekly" meter={fallback.weekly} />}
                    </span>
                )}
            </div>
            {status === 'covering' && covered.map((account) => <Cover key={account.id} from={account} to={fallback} now={now} />)}
        </div>
    );
}

function Rules({ isShared }: { isShared: boolean }) {
    const rules = [
        ['ok', 'Moves to the fallback until the reset', isShared
            ? 'Reviews, repository setup, threads that Yak opens by itself, new threads of people without their own account, and threads that Yak opened and that still wait for their first turn.'
            : 'Reviews, repository setup, and threads that Yak opens by itself, such as Sentry alerts, also when they still wait for their first turn.'],
        ['warn', 'Waits for the reset', 'Every thread that already ran a turn. Its conversation can\'t safely continue on another account, so it stays where it is.' + (isShared ? '' : ' New threads of people without their own account and automations of the team wait too, because the fallback is a person\'s own account.')],
        ['fail', 'Never moves', 'A thread on a person\'s own account or on an account they picked. The fallback has no fallback of its own.'],
    ] as const;

    return (
        <details className="group border-t border-hair" data-testid="fallback-rules">
            <summary className={cn('flex cursor-pointer list-none items-center gap-1.5 px-4 py-2.5 text-[12.5px] text-muted hover:text-body', FOCUS)}>
                <ChevronRight size={13} className="transition-transform group-open:rotate-90 motion-reduce:transition-none" aria-hidden="true" />
                What moves, and what waits
            </summary>
            <ul className="flex flex-col gap-2.5 px-4 pb-3.5">
                {rules.map(([tone, title, text]) => (
                    <li key={title} className="flex gap-2.5 text-[12.5px] leading-relaxed">
                        <span className="pt-[7px]"><Dot tone={tone} /></span>
                        <span><span className="font-medium">{title}.</span> <span className="text-muted">{text}</span></span>
                    </li>
                ))}
            </ul>
        </details>
    );
}

/** The account, shared or an admin's own, that takes new team work while another waits for its usage limit. */
export function FallbackCard({ routing, only, onAddShared }: Props) {
    const [pending, setPending] = useState<number | null | undefined>(undefined);
    const [error, setError] = useState<string | null>(null);
    const choices = routing.accounts.filter((account) => account.isShared || (account.isMine && routing.canRouteTeamWork));
    const hasEnough = choices.length > 1 || routing.fallbackAccountId !== null;
    const isPersonal = fallbackOf(routing)?.isShared === false;
    const { status } = fallbackStatus(routing);
    // Reviews start again and threads move shortly after a switch, so the page follows while a cover runs.
    const { start, stop } = usePoll(SWITCHING_POLL_MS, { only, showProgress: false }, { autoStart: false });

    useEffect(() => {
        if (status !== 'covering') {
            return;
        }

        start();

        return stop;
    }, [status, start, stop]);

    if (!hasEnough && !routing.canRouteTeamWork) {
        return null;
    }

    const save = (accountId: number | null, previous: number | null, isUndo = false) => {
        // Only its owner can choose a person's own account, so another admin cannot put it back.
        const canUndo = previous === null || choices.some((account) => account.id === previous && account.usable);
        setPending(accountId);
        setError(null);
        router.put(update.url(), { account_id: accountId }, {
            only: [...only, 'errors'],
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                const name = routing.accounts.find((account) => account.id === accountId)?.name;

                if (!isUndo) {
                    toast.success(name ? `${name} is the fallback` : 'The fallback is off', canUndo ? { action: { label: 'Undo', onClick: () => save(previous, accountId, true) } } : undefined);
                }
            },
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Could not save the fallback account.'),
            onHttpException: () => {
                setError('Could not save the fallback account. Try again.');

                return false;
            },
            onNetworkError: () => {
                setError('Could not reach Yak. Check your connection and try again.');

                return false;
            },
            onFinish: () => setPending(undefined),
        });
    };

    return (
        <section className="flex flex-col gap-2.5" aria-labelledby="fallback-heading" data-testid="fallback">
            <h3 id="fallback-heading" className="flex min-h-8 items-center gap-2.5 text-[14px] font-semibold">
                Fallback for team work
                {routing.fallbackAccountId === null && <Badge tone="neutral">Off</Badge>}
            </h3>
            <Card className="overflow-hidden">
                <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-4 py-3.5">
                    <p className="min-w-0 flex-[1_1_300px] text-[13px] leading-relaxed text-muted">
                        {hasEnough ? 'When an account that runs team work reaches its limit, new team work moves to the fallback until the reset.' : choices.length === 0 ? 'Add a Claude account to use it as a fallback.' : 'Add another account, your own or a shared one, to use it as a fallback. Team work then goes on when the first reaches its limit.'}
                    </p>
                    {hasEnough
                        ? <Picker routing={routing} pending={pending} onPick={(accountId) => accountId !== routing.fallbackAccountId && save(accountId, routing.fallbackAccountId)} />
                        : onAddShared && <Button variant="secondary" icon={<Plus size={14} />} onClick={onAddShared} data-testid="fallback-add-account">Add shared account</Button>}
                </div>
                {error && <p role="alert" className="border-t border-hair bg-fail-soft px-4 py-2.5 text-[12.5px]" data-testid="fallback-error">{error}</p>}
                {hasEnough && <Status routing={routing} />}
                {hasEnough && <Rules isShared={!isPersonal} />}
            </Card>
        </section>
    );
}
