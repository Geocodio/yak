import { Button } from '@geocodio/console-ui';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { useRouterAction } from '@/lib/useRouterAction';
import { retry, skip } from '@/routes/threads/continue-work';
import type { ActionRun } from '@/types/async';

const STEPS_ON_PULL_REQUEST = ['Checking the pull request on GitHub', 'Starting the thread'];
const STEPS_ON_BRANCH = ['Checking the branch on GitHub', 'Starting the thread'];

/** Where a thread that continues a pull request or branch is while Yak checks it with GitHub, and why it could not start. */
export function ExistingWorkCard({ threadId, run }: { threadId: string; run: ActionRun }) {
    const action = useRouterAction();

    if (run.status === 'failed') {
        return (
            <JobFailure title="Could not continue the pull request or branch" message={run.message} onRetry={() => action.run('continue-work', 'post', retry.url(threadId))} isRetrying={action.isPending('continue-work')}>
                {/* Without a request of the person there is nothing to do on a new branch. */}
                {run.result?.isDefaultRequest !== true && (
                    <Button variant="secondary" onClick={() => action.run('continue-work-skip', 'post', skip.url(threadId))} pending={action.isPending('continue-work-skip')}>
                        Start on a new branch instead
                    </Button>
                )}
            </JobFailure>
        );
    }

    const isBranch = typeof run.result?.pullRequest !== 'number';

    return (
        <div className="rounded-card border border-hair bg-panel px-4 py-3.5">
            <PendingAction run={run} status={isBranch ? STEPS_ON_BRANCH[0] : STEPS_ON_PULL_REQUEST[0]} steps={isBranch ? STEPS_ON_BRANCH : STEPS_ON_PULL_REQUEST} />
        </div>
    );
}
