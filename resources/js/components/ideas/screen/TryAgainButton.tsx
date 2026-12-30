import { Button } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { useRouterAction } from '@/lib/useRouterAction';
import { retry } from '@/routes/threads';
import type { PageProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';

/** Runs the failed turn again, as the card in the conversation does. Nothing where the person or the state does not allow it. */
export function TryAgainButton({ className }: { className?: string }) {
    const { thread, actions } = usePage<PageProps<ThreadPageData>>().props;
    const action = useRouterAction();
    const isQueued = useThreadRun(RUN_KIND.retry)?.status === 'pending';

    return actions.canRetry ? (
        <Button variant="secondary" icon={<RotateCcw size={13} />} pending={action.isPending('retry') || isQueued} disabled={action.busy || isQueued} onClick={() => action.run('retry', 'post', retry.url(thread.id))} className={className} data-testid="idea-try-again">
            Try again
        </Button>
    ) : null;
}
