import { Button } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { PendingAction } from '@/components/async/PendingAction';
import { JobFailure } from '@/components/async/JobFailure';
import { useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { answer } from '@/routes/threads/linear-issues';
import type { LinearIssueCheck } from '@/types/threads';

/** A linked ticket that looks off: Yak asks before it moves the ticket to In Progress. */
export function LinearIssueCheckCard({ threadId, check }: { threadId: string; check: LinearIssueCheck }) {
    const run = useThreadRun(`linear-issue.answer:${check.rowId}`);
    const isPending = run?.status === 'pending';
    const reply = (move: boolean) => router.post(answer.url({ thread: threadId, row: check.rowId }), { move }, { preserveScroll: true });

    return (
        <div className="space-y-3 rounded-card border border-hair bg-panel px-4 py-3.5 text-[13.5px] text-body" data-testid="linear-check-card">
            <p className="m-0">
                <span className="font-mono text-[12.5px]">{check.identifier}</span>
                {check.stateName === null ? ' could not be read from Linear' : ` is ${check.stateName} in Linear${check.assigneeName === null ? '' : ` and assigned to ${check.assigneeName}`}`}
            </p>
            {run?.status === 'failed' && <JobFailure title="Could not answer" message={run.message} />}
            {isPending && run !== undefined ? (
                <PendingAction run={run} status="Updating the ticket" />
            ) : (
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="primary" onClick={() => reply(true)}>
                        Move to In Progress
                    </Button>
                    <Button variant="secondary" onClick={() => reply(false)}>
                        Leave it as it is
                    </Button>
                </div>
            )}
        </div>
    );
}
