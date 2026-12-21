import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Archive, GitMerge, Plus, RotateCcw } from 'lucide-react';
import { formatWhen } from '@/lib/format';
import { useRouterAction } from '@/lib/useRouterAction';
import { newMethod, reopen } from '@/routes/threads';
import type { ClosedInfo } from '@/types/redesign';

/** Takes the place of the message box on a closed thread: why it closed, and the two ways to go on. A merged thread that still takes replies keeps the message box below it. */
export function ClosedCard({ threadId, closedInfo, isMerged }: { threadId: string; closedInfo: ClosedInfo; isMerged: boolean }) {
    const action = useRouterAction();
    const { reason, closedAt, canReopen, openPullRequests, replyUntil } = closedInfo;

    return (
        <div className="mx-auto flex w-full max-w-[760px] flex-wrap items-center gap-x-3 gap-y-2 rounded-card border border-hair bg-panel px-3.5 py-3 text-[13.5px]" role="status" data-testid="thread-closed-card">
            {isMerged ? <GitMerge className="size-4 shrink-0 text-merged" aria-hidden /> : <Archive className="size-4 shrink-0 text-muted" aria-hidden />}
            <p className="min-w-0 flex-1 basis-56 text-body">
                {reason} <span className="whitespace-nowrap text-muted">Closed {formatWhen(closedAt)}.</span>
                {openPullRequests > 0 && <span className="text-muted"> {openPullRequests === 1 ? '1 pull request is still open.' : `${openPullRequests} pull requests are still open.`}</span>}
                {replyUntil !== null && <span className="text-muted" data-testid="thread-closed-reply-hint"> Reply below to ask a follow-up and Yak opens it again.</span>}
            </p>
            <div className="flex flex-wrap gap-2 max-sm:w-full max-sm:flex-col">
                {canReopen && replyUntil === null && (
                    <Button
                        className="max-sm:h-11 max-sm:w-full"
                        icon={<RotateCcw size={13} />}
                        pending={action.isPending('reopen')}
                        pendingLabel="Opening…"
                        disabled={action.busy}
                        onClick={() => action.run('reopen', 'post', reopen.url(threadId))}
                        data-testid="thread-reopen"
                    >
                        Open again
                    </Button>
                )}
                <Button className="max-sm:h-11 max-sm:w-full" icon={<Plus size={13} />} onClick={() => router.visit(newMethod.url({ query: { follows: threadId } }))} data-testid="thread-follow-up">
                    Follow-up thread
                </Button>
            </div>
        </div>
    );
}
