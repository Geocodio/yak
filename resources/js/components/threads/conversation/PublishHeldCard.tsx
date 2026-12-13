import { Button } from '@geocodio/console-ui';
import { CloudUpload } from 'lucide-react';
import { useState } from 'react';
import { PrivatePublishGate } from '@/components/threads/share/PrivatePublishGate';
import { requestPullRequest } from '@/threads/panels/changes/OpenPullRequestButton';
import type { ThreadNotice } from '@/types/threads';

/** Commits of a private thread wait for its owner. The main thread asks once for all of its sub-threads. */
export function PublishHeldCard({ notice, threadId, readonly }: { notice: ThreadNotice; threadId: string; readonly: boolean }) {
    const [processing, setProcessing] = useState(false);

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
                            <PrivatePublishGate
                                required
                                onConfirm={publish}
                                title={notice.title}
                                message="This thread is private. Publishing puts the code and descriptions written from the private conversation on GitHub."
                                confirmLabel="Publish"
                            >
                                {(open) => (
                                    <Button variant="primary" onClick={open} pending={processing} disabled={processing} data-testid="thread-publish-held">
                                        Publish
                                    </Button>
                                )}
                            </PrivatePublishGate>
                        </div>
                    )}
                </div>
            </div>
        </div>
    );
}
