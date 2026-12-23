import { Menu, cn } from '@geocodio/console-ui';
import { CornerUpLeft } from 'lucide-react';
import { ACCOUNT_COLORS } from '@/components/accounts/accountAppearance';
import { AccountMark } from '@/components/accounts/AccountMark';
import type { RouteCell, RoutedAccount, RoutedWork, Routing } from '@/types/claudeAccounts';
import { ALL_REPOSITORIES, canRoute, formatCost, formatMoment, formatUntil, repoLabel, standInOf, WORK_LABEL } from './routes';

type Props = {
    routing: Routing;
    slug: string;
    work: RoutedWork;
    cell: RouteCell;
    cost?: number;
    /** The account being placed: a click puts this work on it instead of opening the menu. */
    armed?: RoutedAccount | null;
    /** Keeps the work's name above the account, for a place without column heads. */
    isLabelled?: boolean;
    onPick: (accountId: number | null) => void;
};

/** One kind of work in one repository: the account that runs it, and the menu that changes it. */
export function RouteCellButton({ routing, slug, work, cell, cost = 0, armed = null, isLabelled, onPick }: Props) {
    const routed = routing.accounts.find((account) => account.id === cell.accountId);
    const standIn = standInOf(routing, work, routed);
    const shown = standIn ?? routed;
    const isOwn = cell.routeId !== null && slug !== ALL_REPOSITORIES;
    const isStopped = !standIn && routed !== undefined && routed.stop !== null;
    const note = standIn && routed?.standIn ? `Until ${formatMoment(routed.standIn.until)}` : isStopped ? (routed?.stop?.reason === 'limit' ? 'Stopped at limit' : 'Needs a new secret') : null;
    const options = routing.accounts.filter((account) => canRoute(routing, slug, work, account));
    const isLocked = armed ? !canRoute(routing, slug, work, armed) : options.length === 0;
    const base = shown ? ACCOUNT_COLORS[shown.color].base : 'transparent';
    const label = `${repoLabel(slug)}, ${WORK_LABEL[work]}: ${shown?.name ?? 'No account'}${note ? `, ${note}` : ''}`;

    const face = (
        <>
            {shown && <AccountMark appearance={shown} size={24} />}
            <span className="min-w-0 flex-1 text-left">
                <span className={cn('block truncate text-[12px] text-muted', !isLabelled && 'md:hidden')}>{WORK_LABEL[work]}</span>
                <span className="flex items-baseline gap-2">
                    <span className={cn('min-w-0 flex-1 truncate text-[13px]', isOwn || slug === ALL_REPOSITORIES ? 'font-medium text-body' : 'font-normal text-muted')}>{shown?.name ?? 'No account'}</span>
                    {cost > 0 && <span className="text-[12px] font-normal tabular-nums text-muted">{formatCost(cost)}</span>}
                </span>
                {note && <span title={note} className={cn('block truncate text-[11.5px]', isStopped ? 'text-fail' : 'text-muted')}>{standIn && routed?.standIn ? `Until ${formatUntil(routed.standIn.until, Date.now())}` : note}</span>}
            </span>
        </>
    );
    const shared = {
        className: cn('flex min-h-[46px] w-full items-center justify-start gap-2 rounded-control border px-2 py-1 transition-[opacity,background-color] duration-150 motion-reduce:transition-none', !isLocked && 'hover:bg-panel-2', armed && armed.id !== shown?.id && 'opacity-45', armed && !isLocked && 'hover:opacity-100'),
        style: {
            borderColor: isStopped ? 'var(--fail)' : isOwn ? `color-mix(in oklab, ${base} 38%, transparent)` : 'transparent',
            background: isOwn ? `color-mix(in oklab, ${base} 8%, transparent)` : undefined,
        },
        'aria-label': label,
        'data-testid': `route-${slug}-${work}`,
    };

    if (armed || isLocked) {
        return <button type="button" {...shared} disabled={isLocked} onClick={() => armed && onPick(armed.id)}>{face}</button>;
    }

    return (
        <Menu
            {...shared}
            align={work === 'reviews' ? 'start' : 'end'}
            header={`${WORK_LABEL[work]} · ${repoLabel(slug)}`}
            trigger={face}
            items={[
                ...(isOwn ? [{ key: 'inherit', label: 'Same as all repositories', icon: <span className="grid size-[18px] place-items-center text-muted"><CornerUpLeft size={13} /></span>, onSelect: () => onPick(null) }] : []),
                ...options.map((account, index) => ({
                    key: String(account.id),
                    label: account.weekly ? `${account.name} · weekly ${account.weekly.percent}%` : account.name,
                    icon: <AccountMark appearance={account} size={18} />,
                    checked: cell.routeId === account.id,
                    dividerAbove: isOwn && index === 0,
                    onSelect: () => onPick(account.id),
                })),
            ]}
        />
    );
}
