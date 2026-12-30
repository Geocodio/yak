import { usePage } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { ChevronRight, OctagonX, RotateCcw } from 'lucide-react';
import { Fold } from '@/components/Fold';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import { useRouterAction } from '@/lib/useRouterAction';
import { cancelRetry, retry } from '@/routes/threads';
import type { SharedProps } from '@/types/shared';
import type { ThreadActions, ThreadStopped } from '@/types/threads';

const RESTARTED_TITLE = 'Yak restarted before finishing';

const TITLES: Record<ThreadStopped['kind'], string> = {
    needs_you: 'Yak needs you to go on',
    yak_retrying: 'Yak is retrying',
    yak_stopped: 'Yak could not finish this change',
    cancelled: 'This request was cancelled',
};

/** Why the work stopped, in plain words, with Retry, Move to another repository and the technical detail one click away. */
export function StopCard({ threadId, stopped, actions, onMove, onShowLog, title }: { title?: string; threadId: string; stopped: ThreadStopped; actions: ThreadActions; onMove: () => void; onShowLog: (() => void) | null }) {
    const action = useRouterAction();
    const [error, setError] = useCardDraft<string | null>(cardDraftKey(threadId, 'stopped', 'error'), null);
    const [isDetailShown, setIsDetailShown] = useCardDraft(cardDraftKey(threadId, 'stopped', 'detail'), false);
    const isCalm = stopped.kind === 'yak_retrying' || stopped.kind === 'needs_you' || stopped.isRestartedForUpdate;
    const isUpdating = usePage<SharedProps>().props.yakUpdate != null;
    const retryRun = useThreadRun(RUN_KIND.retry);
    const isRetryQueued = retryRun?.status === 'pending';
    // A cancelled retry is not a failure: the person took it back.
    // A failure from before this stop belongs to an earlier one.
    const isFailureOfThisStop = retryRun != null && (stopped.stoppedAt == null || (retryRun.finishedAt ?? retryRun.startedAt) >= stopped.stoppedAt);
    const retryFailure = retryRun?.status === 'failed' && isFailureOfThisStop && retryRun.result?.reason !== 'cancelled' ? (retryRun.message ?? 'Yak could not retry.').replace(/\s*Try again\.?$/, '') : null;
    const retryLabel = stopped.isRestartedForUpdate ? 'Continue' : retryFailure !== null ? 'Retry again' : stopped.isSandboxOutOfMemory ? 'Retry in a fresh sandbox' : 'Retry';
    const queuedLabel = isUpdating ? 'Retry queued · starts after the update' : 'Retrying…';

    const retryNow = () =>
        action.run('retry', 'post', retry.url(threadId), {}, {
            onStart: () => setError(null),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Yak could not retry. Try again.'),
        });

    const cancelQueuedRetry = () => action.run('cancel-retry', 'delete', cancelRetry.url(threadId));

    return (
        <section className={`rounded-card px-4 py-4 ${isCalm ? 'bg-warn-soft' : 'bg-fail-soft'}`} aria-labelledby="stop-title" data-testid="card-stop" data-kind={stopped.kind}>
            <h2 id="stop-title" className="flex items-center gap-2 text-[15px] font-semibold">
                <OctagonX className={`size-4 ${isCalm ? 'text-warn' : 'text-fail'}`} aria-hidden />
                {title ?? (stopped.isRestartedForUpdate ? RESTARTED_TITLE : TITLES[stopped.kind])}
            </h2>
            <p className="mt-1 text-[13px] leading-normal" data-testid="stop-summary">{stopped.summary}</p>
            <p className="mt-1 text-[12.5px] leading-normal text-muted" data-testid="stop-next-step">{stopped.nextStep}</p>
            {onShowLog !== null && stopped.detail !== null && (
                <details className="mt-2 text-[12px]" data-testid="stop-detail">
                    <summary className="flex w-fit cursor-pointer items-center gap-1 text-muted hover:text-body">
                        <ChevronRight size={14} className="activity-chevron shrink-0 transition-transform duration-150" aria-hidden />
                        Technical detail
                    </summary>
                    <pre className="mt-1 max-h-40 overflow-auto whitespace-pre-wrap break-words rounded-control bg-panel-2 p-2 font-mono text-[11px]">{stopped.detail}</pre>
                </details>
            )}
            <Fold isOpen={onShowLog === null && isDetailShown}>
                <pre className="mt-2 max-h-40 overflow-auto whitespace-pre-wrap break-words rounded-control bg-panel-2 p-2 font-mono text-[11px]" data-testid="stop-inline-detail">{stopped.detail}</pre>
            </Fold>
            {error !== null && <p role="alert" id="stop-error" className="mt-3 rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="stop-error">{error}</p>}
            {retryFailure !== null && !isRetryQueued && <p role="alert" className="mt-3 rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="stop-retry-failure">Retry did not start. {retryFailure}</p>}
            <div className="mt-3 flex flex-wrap gap-2 max-sm:flex-col">
                {actions.canRetry && (
                    <Button variant="primary" className="max-sm:h-11 max-sm:w-full" icon={<RotateCcw size={13} />} pending={action.isPending('retry') || isRetryQueued} pendingLabel={isRetryQueued ? queuedLabel : 'Retrying…'} disabled={action.busy || isRetryQueued} onClick={retryNow} aria-describedby={error !== null ? 'stop-error' : undefined} data-testid="stop-retry">
                        {retryLabel}
                    </Button>
                )}
                {actions.canRetry && isRetryQueued && retryRun?.message == null && (
                    <Button className="max-sm:h-11 max-sm:w-full" pending={action.isPending('cancel-retry')} disabled={action.busy} onClick={cancelQueuedRetry} data-testid="stop-cancel-retry">Cancel retry</Button>
                )}
                {actions.canMove && (
                    <Button className="max-sm:h-11 max-sm:w-full" onClick={onMove} disabled={action.busy} data-testid="stop-move">Move to another repository</Button>
                )}
                {stopped.kind !== 'cancelled' && (onShowLog !== null || stopped.detail !== null) && (
                    <Button className="max-sm:h-11 max-sm:w-full" onClick={onShowLog ?? (() => setIsDetailShown((shown) => !shown))} data-testid="stop-show-log">
                        {onShowLog !== null ? 'Show the failing step' : isDetailShown ? 'Hide the details' : 'Show the details'}
                    </Button>
                )}
            </div>
        </section>
    );
}
