import { Menu } from '@base-ui/react/menu';
import { cn } from '@geocodio/console-ui';
import { Check, ChevronDown } from 'lucide-react';
import { Fragment, useId } from 'react';
import { severity } from '@/pages/UsageLimits/usageLimits';
import type { AccountPickerProps, PickerAccount, RouteMeter } from '@/types/claudeAccounts';
import { CHIP_TAG, CHIP_TRIGGER } from '@/components/threads/start/chipStyles';
import { AccountMark } from './AccountMark';

const COLUMN = 'w-[52px] shrink-0 whitespace-nowrap text-right tabular-nums';
const SEVERITY_TEXT = { info: '', warn: 'font-semibold text-warn', fail: 'font-semibold text-fail' } as const;

const isUsable = (account: PickerAccount) => account.usable ?? account.status === 'active';

/** The share of one limit used now. The page can be open past the reset, which leaves nothing used. */
function UsedCell({ label, meter }: { label: string; meter: RouteMeter | null }) {
    if (meter === null) {
        return <span className={cn(COLUMN, 'text-muted')}><span className="sr-only">{label}: </span>No limit</span>;
    }

    const percent = Date.parse(meter.resetsAt) <= Date.now() ? 0 : meter.percent;

    return <span className={cn(COLUMN, SEVERITY_TEXT[severity(percent)])}><span className="sr-only">{label}: </span>{percent}%<span className="sr-only"> used</span></span>;
}

type Row = { key: string; label: string; account?: PickerAccount; checked: boolean; disabled?: boolean; dividerAbove?: boolean; onSelect: () => void };

function PickerRow({ row, showsFiveHour }: { row: Row; showsFiveHour: boolean }) {
    const usageId = useId();
    const { account } = row;
    const hasReading = account !== undefined && (account.fiveHour !== null || account.weekly !== null);

    return (
        <Menu.CheckboxItem
            checked={row.checked}
            closeOnClick
            disabled={row.disabled}
            onClick={row.onSelect}
            aria-label={row.label}
            aria-describedby={account && !row.disabled ? usageId : undefined}
            className="flex h-8 cursor-default select-none items-center gap-2 rounded-control px-2.5 text-[12.5px] text-body outline-none data-[highlighted]:bg-panel-2 data-[disabled]:pointer-events-none data-[disabled]:opacity-40"
        >
            <Menu.CheckboxItemIndicator className="shrink-0 data-[unchecked]:invisible" keepMounted><Check size={12} aria-hidden="true" /></Menu.CheckboxItemIndicator>
            {account && <AccountMark appearance={account} size={18} dimmed={!isUsable(account)} />}
            <span className="min-w-0 flex-1 truncate pr-2">{row.label}</span>
            {account && !row.disabled && (
                <span id={usageId} className="flex shrink-0 gap-2">
                    {hasReading ? (
                        <>
                            {showsFiveHour && <UsedCell label="5-hour" meter={account.fiveHour} />}
                            <UsedCell label="Weekly" meter={account.weekly} />
                        </>
                    ) : (
                        <span className="text-[12px] text-muted">{account.kind === 'api_key' ? 'No limits' : 'No reading yet'}</span>
                    )}
                </span>
            )}
        </Menu.CheckboxItem>
    );
}

/**
 * The menu that picks a Claude account, with how much of its limits each one has used.
 * With `defaultLabel` the first entry means "use the default" and its value is the empty string.
 */
export function AccountPicker({ value, accounts, onChange, disabled, label, className, defaultLabel, defaultAccount, variant = 'plain' }: AccountPickerProps) {
    const current = accounts.find((account) => String(account.id) === value) ?? (defaultLabel ? undefined : accounts[0]);
    const mine = accounts.filter((account) => !account.isSystem);
    const shared = accounts.filter((account) => account.isSystem);

    const row = (account: PickerAccount, dividerAbove: boolean): Row => ({
        key: String(account.id),
        label: isUsable(account) ? `${account.name}${account.isSystem ? ' (shared)' : ''}` : `${account.name} (needs a new secret)`,
        account,
        checked: String(account.id) === value,
        disabled: !isUsable(account),
        dividerAbove,
        onSelect: () => onChange(String(account.id)),
    });
    const rows: Row[] = [
        ...(defaultLabel ? [{ key: 'default', label: defaultLabel, account: defaultAccount, checked: value === '', onSelect: () => onChange('') }] : []),
        ...mine.map((account, index) => row(account, index === 0 && !!defaultLabel)),
        ...shared.map((account, index) => row(account, index === 0 && (mine.length > 0 || !!defaultLabel))),
    ];
    const metered = rows.flatMap((entry) => (entry.account && !entry.disabled ? [entry.account] : []));
    const showsFiveHour = metered.some((account) => account.fiveHour !== null);
    const showsHeads = showsFiveHour || metered.some((account) => account.weekly !== null);

    const shown = current ?? defaultAccount;
    const isChip = variant === 'chip';
    const isDefault = isChip && shown !== undefined && (current === undefined || current.id === defaultAccount?.id);

    return (
        <Menu.Root>
            <Menu.Trigger aria-label={label} disabled={disabled} className={cn('inline-flex items-center', isChip && CHIP_TRIGGER, className)}>
                {isChip ? (
                    <>
                        {shown && <AccountMark appearance={shown} size={20} />}
                        <span className="truncate pl-0.5">{shown?.name ?? defaultLabel}</span>
                        {isDefault && <span className={CHIP_TAG}>Default</span>}
                        <ChevronDown size={13} className="shrink-0 text-faint" aria-hidden="true" />
                    </>
                ) : (
                    <span className="flex min-w-0 flex-1 items-center gap-1.5">
                        {shown && <AccountMark appearance={shown} size={18} />}
                        <span className="truncate">{current ? current.name : defaultLabel}</span>
                        <ChevronDown size={12} className="ml-auto shrink-0 text-faint" aria-hidden="true" />
                    </span>
                )}
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Positioner className="outline-none" align="start" sideOffset={4}>
                    <Menu.Popup className="ui-floating min-w-[180px] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel p-1 shadow-overlay" data-testid="account-picker-menu">
                        {showsHeads && (
                            <div aria-hidden="true" className="flex h-6 items-center gap-2 px-2.5 text-[11.5px] text-muted" data-testid="account-picker-heads">
                                <span className="flex-1">Used</span>
                                {showsFiveHour && <span className={COLUMN}>5-hour</span>}
                                <span className={COLUMN}>Weekly</span>
                            </div>
                        )}
                        {rows.map((entry) => (
                            <Fragment key={entry.key}>
                                {entry.dividerAbove && <Menu.Separator className="my-1 h-px bg-hair" />}
                                <PickerRow row={entry} showsFiveHour={showsFiveHour} />
                            </Fragment>
                        ))}
                    </Menu.Popup>
                </Menu.Positioner>
            </Menu.Portal>
        </Menu.Root>
    );
}
