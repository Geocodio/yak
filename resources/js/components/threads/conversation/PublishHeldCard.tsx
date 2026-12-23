import { Button, toast } from '@geocodio/console-ui';
import { CloudUpload } from 'lucide-react';
import { useState } from 'react';
import { RUN_KIND, useRunFailure, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { requestPullRequest } from '@/threads/panels/changes/OpenPullRequestButton';
import type { ThreadNotice } from '@/types/threads';

/** Commits of a private thread wait for its owner. The main thread asks once for all of its sub-threads. */
export function PublishHeldCard({ notice, threadId, readonly }: { notice: ThreadNotice; threadId: string; readonly: boolean }) {
    const [processing, setProcessing] = useState(false);
    const publishRun = useThreadRun(RUN_KIND.openPullRequest);
    const isPublishing = processing || publishRun?.status === 'pending';
    useRunFailure(publishRun, (failed) => toast.error('Could not publish the work', { description: failed.message ?? 'Try again in a moment.' }));

    const publish = () => {
        setProcessing(true);
        requestPullRequest(threadId, true, () => setProcessing(false));
    };

    return (
        <div className="rounded-card bg-warn-soft p-4" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start gap-3">
                <CloudUpload className="mt-0.5 size-4 shrink-0 text-warn" aria-hidden />
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">{notice.title}</p>
                    <p className="mt-1 text-[13px] text-muted">{notice.body}</p>
                    {notice.canPublish === true && !readonly && (
                        <div className="mt-3">
                            <Button variant="primary" onClick={publish} pending={isPublishing} disabled={isPublishing} data-testid="thread-publish-held">
                                {isPublishing ? 'Publishing…' : 'Publish'}
                            </Button>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
