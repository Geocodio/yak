import { unreadLineText } from '@/threads/recap/recapWords';

/** Marks where a returning person left: the rules and the clock time of the last time they looked. */
export function UnreadDivider({ since }: { since: string }) {
    return (
        <div id="thread-unread-line" role="separator" className="flex items-center gap-3 text-[11.5px] font-medium text-info whitespace-nowrap" data-testid="thread-unread-line">
            <span className="h-px flex-1 bg-info/45" />
            {unreadLineText(since)}
            <span className="h-px flex-1 bg-info/45" />
        </div>
    );
}
