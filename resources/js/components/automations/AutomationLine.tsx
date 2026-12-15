import { cn } from '@geocodio/console-ui';
import { ChevronRight, Lock } from 'lucide-react';
import type { ReactNode } from 'react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { formatAgo } from '@/lib/format';
import type { AutomationRow, AutomationRunMark, AutomationTrigger } from '@/types/automations';
import { RunStrip } from './RunStrip';
import { TriggerTile } from './TriggerTile';

type Props = {
    name: string;
    trigger: AutomationTrigger;
    triggerText: string;
    account?: AutomationRow['runsOn']['account'];
    isPrivate?: boolean;
    runs: AutomationRunMark[];
    /** What it last found, or why it is quiet. */
    status: string;
    /** When it found that, null when `status` is not a result. */
    foundAt: string | null;
    /** The id of what opens below the line. */
    bodyId: string;
    isOpen: boolean;
    onToggleOpen: () => void;
    /** The control at the end of the line. */
    children: ReactNode;
};

/** The line of one automation that you scan: how it starts, its last runs, what it found and its switch. */
export function AutomationLine({ name, trigger, triggerText, account = null, isPrivate = false, runs, status, foundAt, bodyId, isOpen, onToggleOpen, children }: Props) {
    return (
        <div className="flex items-center gap-3 px-3.5 py-2.5 hover:bg-panel-2/55 sm:gap-3.5">
            <button
                type="button"
                onClick={onToggleOpen}
                aria-expanded={isOpen}
                aria-controls={bodyId}
                className="grid min-w-0 flex-1 cursor-pointer grid-cols-[30px_minmax(0,1fr)] items-center gap-x-3 rounded-lg text-left @3xl:grid-cols-[30px_minmax(0,1fr)_144px_190px] @3xl:gap-x-3.5"
            >
                <TriggerTile trigger={trigger} />
                <span className="min-w-0">
                    <span className="flex items-center gap-1.5 text-[13.5px] font-medium text-body">
                        <span className="truncate">{name}</span>
                        {isPrivate && <Lock size={12} className="shrink-0 text-faint" aria-label="Its threads are private" />}
                    </span>
                    <span className="flex min-w-0 items-center gap-2 text-[12.5px] text-muted">
                        <span className="truncate @max-lg:line-clamp-2 @max-lg:whitespace-normal" title={triggerText}>{triggerText}</span>
                        {account !== null && (
                            <span className="inline-flex shrink-0 items-center gap-1 @max-lg:hidden">
                                <AccountMark appearance={account} size={16} />
                                {account.name}
                            </span>
                        )}
                    </span>
                </span>
                <RunStrip runs={runs} className="@max-3xl:hidden" />
                <span className="min-w-0 text-[12.5px] @max-3xl:hidden">
                    <span className={cn('block truncate', foundAt !== null ? 'text-body' : 'text-muted')} title={status}>{status}</span>
                    {foundAt !== null && <span className="block truncate text-faint">{formatAgo(foundAt)}</span>}
                </span>
            </button>
            {children}
            <button type="button" tabIndex={-1} aria-hidden="true" onClick={onToggleOpen} className="grid size-6 shrink-0 cursor-pointer place-items-center text-faint">
                <ChevronRight size={14} className={cn('transition-transform duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
            </button>
        </div>
    );
}
