import { Button } from '@geocodio/console-ui';
import { RotateCcwClock } from 'lucide-react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { formatWhen } from '@/lib/format';
import { recapSubject, recapTitle } from '@/threads/recap/recapWords';
import type { ThreadRecap } from '@/types/threads';

/**
 * What happened since a person last looked, built by Yak from stored records: a row for each request and comment,
 * then a live row for what Claude does now and what waits.
 */
export function RecapCard({ recap, myId, myFirstName, nowLine, canJump, onJump, onShowVariants, onDismiss }: { recap: ThreadRecap; myId: number | null; myFirstName: string; nowLine: string; canJump: boolean; onJump: () => void; onShowVariants?: () => void; onDismiss: () => void }) {
    const { title, subtitle } = recapTitle(recap, myFirstName);
    const rowClass = 'flex items-start gap-2.5 px-3.5 py-[5px] text-[13px]';

    return (
        <div className="presence-enter flex min-h-0 flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-overlay" data-testid="thread-recap">
            <div className="flex items-center gap-2 bg-panel-2 px-3.5 py-2.5 text-[12.5px]">
                <RotateCcwClock size={14} aria-hidden />
                <span className="font-semibold">{title}</span>
                <span className="text-muted">{subtitle}</span>
            </div>
            <div className="overflow-y-auto py-1.5" tabIndex={0} role="region" aria-label={title}>
                {recap.items.map((item) => (
                    <div key={`${item.kind}-${item.sequence}`} className={rowClass} data-testid="thread-recap-item" data-kind={item.kind}>
                        <span className="mt-px shrink-0">
                            {item.person === null ? <img src="/mascot-avatar.png" alt="" className="size-[18px] rounded-pill" /> : <PersonAvatar name={item.person.name} avatarUrl={item.person.avatarUrl} size={18} colour={item.person.colour} initials={item.person.initials} />}
                        </span>
                        <span className="min-w-0 break-words">
                            <b className="font-medium">{recapSubject(item.person, myId)}</b> {item.text}
                        </span>
                        <span className="ml-auto pl-2 text-[11.5px] text-faint whitespace-nowrap">{formatWhen(item.at)}</span>
                    </div>
                ))}
                {recap.hasEarlier && (
                    <p className="px-3.5 py-[5px] text-[12px] text-faint" data-testid="thread-recap-more">
                        More happened before these.
                    </p>
                )}
                <div className={rowClass} data-testid="thread-recap-now">
                    <img src="/mascot-avatar.png" alt="" className="mt-px size-[18px] shrink-0 rounded-pill" />
                    <span className="min-w-0 break-words">{nowLine}</span>
                </div>
            </div>
            <div className="flex gap-1.5 px-3.5 pb-3 pt-2">
                {canJump && (
                    <Button variant="primary" onClick={onJump} data-testid="thread-recap-jump">
                        Jump to first unread
                    </Button>
                )}
                {onShowVariants !== undefined && (
                    <Button variant="primary" onClick={onShowVariants} data-testid="thread-recap-show-variants">
                        Show the variants
                    </Button>
                )}
                <Button onClick={onDismiss} data-testid="thread-recap-dismiss">
                    Dismiss
                </Button>
            </div>
        </div>
    );
}
