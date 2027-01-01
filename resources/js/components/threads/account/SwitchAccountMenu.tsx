import { Menu } from '@base-ui/react/menu';
import { cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { claudeAccounts } from '@/routes/settings';
import type { AccountOption } from '@/types/threads';
import { CHIP_TAG } from '../start/chipStyles';
import { nearLimit, usageLine } from './accountWords';

/** The accounts a person can move the thread to, each with what it has used. */
export function SwitchAccountMenu({ options, onPick, label, className, disabled = false }: { options: AccountOption[]; onPick: (accountId: number) => void; label: string; className?: string; disabled?: boolean }) {
    const hasOther = options.some((option) => !option.isCurrent);

    return (
        <Menu.Root>
            <Menu.Trigger disabled={disabled} className={className} aria-label={`${label}: Claude account`} data-testid="switch-account">
                {label}
                <ChevronDown size={13} className="shrink-0" aria-hidden />
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Positioner align="end" sideOffset={4} className="z-50 outline-none">
                    <Menu.Popup className="ui-floating w-[340px] max-w-[calc(100vw-24px)] rounded-card border border-hair bg-panel p-1 shadow-overlay outline-none" data-testid="switch-account-menu">
                        {options.map((option) => (
                            <Menu.Item
                                key={option.id}
                                disabled={option.isCurrent || option.state !== 'ready'}
                                onClick={() => onPick(option.id)}
                                className={cn('flex min-h-11 cursor-pointer items-start gap-2.5 rounded-control px-2 py-1.5 text-[13px] outline-none data-[disabled]:cursor-default data-[highlighted]:bg-panel-2', option.isCurrent && 'bg-[var(--accent-soft)]')}
                                data-testid={`switch-account-${option.id}`}
                            >
                                <AccountMark appearance={option} size={20} dimmed={option.state !== 'ready'} />
                                <span className="min-w-0 flex-1">
                                    <span className={cn('flex min-w-0 items-center gap-1.5 font-medium', option.state === 'ready' || option.isCurrent ? 'text-body' : 'text-muted')}>
                                        <span className="truncate">{option.name}</span>
                                        {option.isShared && <span className={CHIP_TAG}>Shared</span>}
                                        {option.isCurrent && <span className={CHIP_TAG}>In use</span>}
                                    </span>
                                    <span className={cn('block text-[12px]', option.state === 'ready' && nearLimit(option) !== null ? 'font-medium text-body' : 'text-muted')}>{usageLine(option)}</span>
                                </span>
                            </Menu.Item>
                        ))}
                        <div className="mt-1 border-t border-hair px-2 pt-2 pb-1.5 text-[12px] text-muted">
                            {hasOther ? (
                                'The switch counts from the next turn. Yak then reads the conversation again, which uses more of the new account once.'
                            ) : (
                                <>
                                    You have no other account to switch to.{' '}
                                    <Link href={claudeAccounts.url()} className="text-accent-text hover:underline">
                                        Add a Claude account
                                    </Link>
                                </>
                            )}
                        </div>
                    </Menu.Popup>
                </Menu.Positioner>
            </Menu.Portal>
        </Menu.Root>
    );
}
