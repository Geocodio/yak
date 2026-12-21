import { usePage } from '@inertiajs/react';
import { ChevronDown, RotateCcw, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import type { ThreadEventDataMap } from '@/types/thread-events';
import type { EndedAllowance } from '@/types/threads';
import { Timestamp } from '../conversation/Timestamp';
import { PersonAvatar } from '../environment/PersonAvatar';
import { scopeLabel } from './holdReply';

/**
 * A new Claude session, and the allowed statements it ended, folded to one quiet row that opens to list them. Open on a
 * wide screen, folded on a phone.
 */
export function AllowancesEndedRow({ ended, at }: { ended: ThreadEventDataMap['allowances.ended']; at: string | null }) {
    const { endedAllowances = [] } = usePage<{ endedAllowances?: EndedAllowance[] } & Record<string, unknown>>().props;
    const isPhone = useMediaQuery('(max-width: 1023px)');
    const [isOpen, setIsOpen] = useState(!isPhone);
    const ids = ended.ids ?? [];
    const statements = endedAllowances.filter((allowance) => ids.includes(allowance.id));

    return (
        <div className="row-enter flex flex-col gap-2" data-testid="allowances-ended">
            <div className="flex items-center gap-3 text-[11px] text-muted" data-testid="new-session-divider">
                <span className="h-px flex-1 bg-hair" />
                <span className="inline-flex items-center gap-1.5">
                    <RotateCcw size={12} aria-hidden />
                    <span>
                        New session
                        {at !== null && (
                            <>
                                {' · '}
                                <Timestamp at={at} />
                            </>
                        )}
                    </span>
                </span>
                <span className="h-px flex-1 bg-hair" />
            </div>
            <details open={isOpen} onToggle={(event) => setIsOpen(event.currentTarget.open)} className="group text-[12px] leading-[18px] text-muted @min-[34rem]:ml-9">
                <summary className="flex cursor-pointer list-none items-center gap-2.5 rounded-[6px] px-3 py-0.5 transition-colors duration-(--duration-quick) hover:text-body motion-reduce:transition-none max-lg:min-h-11 [&::-webkit-details-marker]:hidden" data-testid="allowances-ended-summary">
                    <ShieldCheck size={14} className="shrink-0 text-faint" aria-hidden />
                    <span className="min-w-0 flex-1 truncate">
                        {ended.count} allowed {ended.count === 1 ? 'statement' : 'statements'} ended
                    </span>
                    <ChevronDown size={14} className="shrink-0 text-faint transition-[rotate] duration-(--duration-quick) ease-(--ease-out-quart) group-open:rotate-180 motion-reduce:transition-none" aria-hidden />
                </summary>
                {statements.length > 0 && (
                    <ul className="row-enter m-0 mt-1.5 flex list-none flex-col gap-1.5 py-0 pr-3 pl-9" data-testid="allowances-ended-list">
                        {statements.map((allowance) => (
                            <li key={allowance.id} className="flex min-w-0 items-center gap-2 text-[12.5px]">
                                {allowance.by !== null && <PersonAvatar name={allowance.by.name} avatarUrl={allowance.by.avatarUrl} size={16} colour={allowance.by.colour} initials={allowance.by.initials} />}
                                <q className="min-w-0 [quotes:none] wrap-anywhere">{scopeLabel(allowance.scope)}</q>
                            </li>
                        ))}
                    </ul>
                )}
            </details>
        </div>
    );
}
