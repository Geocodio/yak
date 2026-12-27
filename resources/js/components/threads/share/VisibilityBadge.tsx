import { cn } from '@geocodio/console-ui';
import { Lock, Users } from 'lucide-react';
import type { ThreadData } from '@/types/threads';

/**
 * Who can see the thread, beside its title. For the person who may change that it is also the button that does. A team
 * thread of somebody else says nothing: everybody sees it, and nobody but its owner can change it.
 */
export function VisibilityBadge({ thread, onShare, className, testId = 'visibility-badge' }: { thread: ThreadData; onShare: () => void; className?: string; testId?: string }) {
    const isTeam = thread.visibility === 'team';

    if (isTeam && !thread.canShare) {
        return null;
    }

    const isAlone = !isTeam && thread.isOwner && thread.sharedWithCount === 0;
    // Only the owner hears how many people there are.
    const label = isTeam ? 'Team' : isAlone ? 'Only you' : thread.isOwner ? `Shared with ${thread.sharedWithCount} ${thread.sharedWithCount === 1 ? 'person' : 'people'}` : 'Shared with you';
    const Icon = isAlone ? Lock : Users;
    const content = <><Icon size={13} aria-hidden className="shrink-0" /><span className="truncate">{label}</span></>;
    const look = cn('inline-flex h-6 shrink-0 items-center gap-1 rounded-[7px] px-2 text-[12px] font-medium whitespace-nowrap text-muted', className);

    if (!thread.canShare) {
        return <span className={look} data-testid={testId}>{content}</span>;
    }

    return (
        <button
            type="button"
            title={isAlone ? 'Only you can see this thread. Click to share it' : isTeam ? 'Everyone on the team can see this thread. Click to change that' : 'You and the people you picked can see this thread. Click to change that'}
            onClick={onShare}
            className={cn(look, 'cursor-pointer transition-colors duration-150 hover:bg-panel-2 hover:text-body focus-visible:-outline-offset-2 motion-reduce:transition-none')}
            data-testid={testId}
        >
            {content}
        </button>
    );
}
