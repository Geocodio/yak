import { router } from '@inertiajs/react';
import { JobFailure } from '@/components/async/JobFailure';
import { Badge, Button, Menu } from '@geocodio/console-ui';
import { useRef } from 'react';
import { Loader2, Lock, MoreHorizontal, Pencil, RefreshCw, Star, Trash2, Users } from 'lucide-react';
import { destroy, update } from '@/routes/settings/claude-accounts';
import type { ActionRun } from '@/types/async';
import type { ClaudeAccount, ModelFamily, RouteMeter, RoutedAccount } from '@/types/claudeAccounts';
import { severityColor } from '@/pages/UsageLimits/usageLimits';
import { ACCOUNT_COLORS, daysUntil, formatDate, KIND_LABEL, modelWithEffortLabel } from './accountAppearance';
import { ModelPicker } from './ModelPicker';
import { AccountMark } from './AccountMark';
import { formatMoment } from './routing/routes';
import { StatusBadge } from './StatusBadge';

export function Meter({ label, meter }: { label: string; meter: RouteMeter }) {
    const fill = severityColor(meter.percent);

    return (
        <div className="flex flex-1 flex-col gap-1.5">
            <div className="flex justify-between text-[12px] text-muted"><span>{label}</span><span className="tabular-nums text-body">{meter.percent}%</span></div>
            <div role="img" aria-label={`${label}: ${meter.percent}% used`} className="h-1 overflow-hidden rounded-pill bg-panel-2"><div className="h-full rounded-pill" style={{ width: `${Math.min(100, meter.percent)}%`, background: fill }} /></div>
        </div>
    );
}

type Props = {
    account: ClaudeAccount;
    models: ModelFamily[];
    /** Usage and limits; undefined while the account is still being checked. */
    routed?: RoutedAccount;
    routeCount: number;
    isArmed: boolean;
    onArm: (account: RoutedAccount) => void;
    readOnly?: boolean;
    /** Whether an admin chose this account to take team work while another waits for its limit. */
    isFallback?: boolean;
    /** The account that runs the team work of this one until its limit resets. */
    cover?: { name: string; until: string };
    runs?: Record<string, ActionRun>;
    onRotate: (account: ClaudeAccount) => void;
    onEdit: (account: ClaudeAccount) => void;
    onRemove: (account: ClaudeAccount) => void;
};

/** One Claude account: its limits, its model and its actions. A click on the head places work on it in the grid below. */
export function AccountCard({ account, routed, routeCount, isArmed, onArm, models, readOnly, isFallback, cover, runs, onRotate, onEdit, onRemove }: Props) {
    const isUsable = account.status === 'active';
    const validateRun = runs?.[`claude-account.validate:${account.id}`];
    const deleteRun = runs?.[`claude-account.delete:${account.id}`];
    const isRemoving = deleteRun?.status === 'pending';
    const isReplacing = validateRun?.status === 'pending' && account.status !== 'checking';
    const retryRemove = () => router.delete(destroy.url(account.id), { preserveScroll: true });
    const needsAttention = !isUsable || account.expiresSoon;
    // A model change can clamp the effort in the same tick; both fields go together so the second request does not drop the first.
    const pending = useRef({ default_model: account.defaultModel, default_effort: account.defaultEffort });
    pending.current = { default_model: account.defaultModel, default_effort: account.defaultEffort };
    const save = (change: Partial<typeof pending.current>) => {
        pending.current = { ...pending.current, ...change };
        patch(pending.current);
    };
    const patch = (data: Record<string, unknown>) => router.patch(update.url(account.id), data as never, { preserveScroll: true });

    const color = ACCOUNT_COLORS[account.color];
    const canArm = routed !== undefined && routed.usable && !isRemoving;

    return (
        <div
            className="relative flex flex-col gap-3 rounded-card border border-hair bg-panel p-3.5 shadow-card"
            style={isArmed ? { borderColor: color.base, boxShadow: `0 0 0 1px ${color.base}`, background: `color-mix(in oklab, ${color.base} 7%, var(--panel))` } : undefined}
            data-testid={`account-${account.id}`}
        >
            <div className="flex items-start gap-2.5">
                <AccountMark appearance={account} size={32} dimmed={!isUsable || isRemoving} />
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-x-1.5 gap-y-1">
                        {canArm ? (
                            <button type="button" aria-pressed={isArmed} aria-label={`Route work to ${account.name}`} onClick={() => onArm(routed)} className="min-w-0 truncate rounded-[3px] text-left text-[13.5px] font-semibold after:absolute after:inset-0 after:rounded-card focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:outline-offset-2 focus-visible:after:outline-accent" data-testid={`arm-${account.id}`}>{account.name}</button>
                        ) : <span className="min-w-0 truncate text-[13.5px] font-semibold">{account.name}</span>}
                        {account.isDefault && <Badge tone="accent">Default</Badge>}
                        {isFallback && <Badge tone="neutral">Fallback</Badge>}
                    </div>
                    <p className="mt-0.5 flex flex-wrap items-center gap-x-1.5 text-[12px] text-muted">
                        {account.isSystem ? <Users size={11} aria-hidden="true" /> : <Lock size={11} aria-hidden="true" />}{account.isSystem ? 'Shared' : 'Only you'}
                        <span aria-hidden="true">·</span>{routeCount === 1 ? '1 route' : `${routeCount} routes`}
                    </p>
                </div>
                {!readOnly && !isRemoving && (
                    <Menu
                        trigger={<MoreHorizontal size={15} />}
                        aria-label={`More actions for ${account.name}`}
                        className="relative z-[1] -mr-1.5 -mt-1 grid size-8 shrink-0 place-items-center rounded-control p-0 hover:bg-panel-2"
                        align="end"
                        items={[
                            { key: 'edit', label: 'Edit name and appearance', icon: <Pencil size={13} />, onSelect: () => onEdit(account) },
                            { key: 'rotate', label: 'Replace secret', icon: <RefreshCw size={13} />, onSelect: () => onRotate(account) },
                            ...(isUsable && !account.isDefault ? [{ key: 'default', label: 'Make default', icon: <Star size={13} />, onSelect: () => patch({ is_default: true }) }] : []),
                            { key: 'remove', label: 'Remove account', icon: <Trash2 size={13} />, danger: true, dividerAbove: true, onSelect: () => onRemove(account) },
                        ]}
                    />
                )}
            </div>

            {(account.status !== 'active' || isReplacing || isRemoving) && (
                <div className="flex flex-wrap gap-1.5">
                    <StatusBadge status={account.status} />
                    {isReplacing && <span className="inline-flex items-center gap-1.5 rounded-pill bg-panel-2 px-2 py-0.5 text-[11.5px] font-medium text-muted" data-testid="account-replacing"><Loader2 size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />Checking the new key…</span>}
                    {isRemoving && <span className="inline-flex items-center gap-1.5 rounded-pill bg-panel-2 px-2 py-0.5 text-[11.5px] font-medium text-muted" data-testid="account-removing"><Loader2 size={12} className="animate-spin motion-reduce:animate-none" aria-hidden="true" />Removing…</span>}
                </div>
            )}

            {(routed?.fiveHour || routed?.weekly) && (
                <div className="flex gap-3.5">
                    {routed.fiveHour && <Meter label="5-hour" meter={routed.fiveHour} />}
                    {routed.weekly && <Meter label="Weekly" meter={routed.weekly} />}
                </div>
            )}

            {cover && (
                <p className="flex items-center gap-2 text-[12px] text-muted" data-testid={`account-${account.id}-cover`}>
                    <span className="size-1.5 shrink-0 rounded-pill bg-warn" aria-hidden="true" />Team work on {cover.name} until {formatMoment(cover.until)}
                </p>
            )}

            <div className="mt-auto flex flex-wrap items-center justify-between gap-2 text-[12px] text-muted">
                {readOnly ? <span>{modelWithEffortLabel(account.defaultModel, account.defaultEffort, models)}</span> : (
                    <span className="relative z-[1]"><ModelPicker ariaLabel={`Default model for ${account.name}`} variant="inline" className="text-[12px] text-body" models={models} value={account.defaultModel} onChange={(value) => save({ default_model: value })} effort={account.defaultEffort} onEffortChange={(effort) => save({ default_effort: effort })} testId={`account-row-model-${account.id}`} /></span>
                )}
                <span>{KIND_LABEL[account.kind]}</span>
                {isUsable && account.expiresSoon ? <Badge tone="warn">Expires in {daysUntil(account.expiresAt)} days</Badge> : account.expiresAt !== null && <span>Expires {formatDate(account.expiresAt)}</span>}
            </div>

            {needsAttention && !readOnly && !isRemoving && account.status !== 'checking' && (
                <Button variant="primary" className="relative z-[1] self-start" icon={<RefreshCw size={13} />} onClick={() => onRotate(account)}>Replace secret</Button>
            )}
            {deleteRun?.status === 'failed' && <div className="relative z-[1]"><JobFailure title={`Could not remove ${account.name}`} message={deleteRun.message} onRetry={retryRemove} /></div>}
            {validateRun?.status === 'failed' && account.status !== 'invalid' && (
                <div className="relative z-[1]"><JobFailure title="The new secret did not work" message={validateRun.message}>{!readOnly && <Button variant="secondary" icon={<RefreshCw size={13} />} onClick={() => onRotate(account)}>Replace key</Button>}</JobFailure></div>
            )}
            {account.lastError && <p className="rounded-control bg-fail-soft px-3 py-2 text-[12px] leading-snug text-body" data-testid={`account-${account.id}-notice`}>{account.lastError}</p>}
        </div>
    );
}
