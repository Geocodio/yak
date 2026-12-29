import { Button } from '@geocodio/console-ui';
import { CloudOff, RotateCcw } from 'lucide-react';
import { useState } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { Timestamp } from '@/components/threads/conversation/Timestamp';
import { useRouterAction } from '@/lib/useRouterAction';
import { stop } from '@/routes/threads';
import { tryNow } from '@/routes/threads/claude';
import type { ThreadClaudeWait } from '@/types/threads';

/** A turn that waits because Claude's API does not answer: why, when Yak tries again, and the two ways to not wait. */
export function ClaudeWaitCard({ threadId, wait, canDrive }: { threadId: string; wait: ThreadClaudeWait; canDrive: boolean }) {
    const action = useRouterAction();
    const [error, setError] = useState<string | null>(null);
    const isDue = Date.parse(wait.retryAt) <= useNow();

    const send = (key: string, url: string, failure: string) => {
        const fail = (): false => {
            setError(failure);

            return false;
        };

        action.run(key, 'post', url, {}, { onStart: () => setError(null), onError: fail, onHttpException: fail, onNetworkError: fail });
    };

    return (
        <section className="rounded-card bg-warn-soft px-4 py-4" aria-labelledby="claude-wait-title" data-testid="card-claude-wait">
            <h2 id="claude-wait-title" className="flex items-center gap-2 text-[15px] font-semibold">
                <CloudOff className="size-4 text-warn" aria-hidden />
                Yak is waiting for Claude
            </h2>
            <p className="mt-1 text-[13px] leading-normal" data-testid="claude-wait-summary">{wait.summary}</p>
            <p className="mt-1 text-[12.5px] leading-normal text-muted" data-testid="claude-wait-next-step">
                {isDue ? 'Yak is trying again now.' : <>Yak tries again at <Timestamp at={wait.retryAt} /> and goes on from here. Nothing needed from you.</>}
            </p>
            {error !== null && <p role="alert" className="mt-3 rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="claude-wait-error">{error}</p>}
            {canDrive && (
                <div className="mt-3 flex flex-wrap gap-2 max-sm:flex-col">
                    <Button variant="primary" className="max-sm:h-11 max-sm:w-full" icon={<RotateCcw size={13} />} pending={action.isPending('try') || isDue} pendingLabel="Trying again…" disabled={action.busy || isDue} onClick={() => send('try', tryNow.url(threadId), 'Yak could not try again. Press Try now once more.')} data-testid="claude-wait-try">
                        Try now
                    </Button>
                    <Button className="max-sm:h-11 max-sm:w-full" pending={action.isPending('stop')} disabled={action.busy} onClick={() => send('stop', stop.url(threadId), 'Yak could not stop. Press Stop once more.')} data-testid="claude-wait-stop">
                        Stop
                    </Button>
                </div>
            )}
        </section>
    );
}
