import { Button, ConfirmDialog } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ServerOff } from 'lucide-react';
import { useState } from 'react';
import { PendingAction } from '@/components/async/PendingAction';
import { useLiveProps } from '@/components/async/useLiveProps';
import { RUN_KIND, useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { formatWhen } from '@/lib/format';
import { rebuildElsewhere } from '@/routes/threads';
import type { ThreadNotice } from '@/types/threads';

/** The steps that `RebuildElsewhereJob` reports. */
const STEPS = ['Leaving the lost server', 'Rebuilding on another server'];

/** The server of the sandbox is silent. Waiting needs no button; leaving gives up what is only in that sandbox, so a person chooses it. */
export function LostServerCard({ notice, threadId, readonly }: { notice: ThreadNotice; threadId: string; readonly: boolean }) {
    const run = useThreadRun(RUN_KIND.rebuildElsewhere);
    const [isSending, setIsSending] = useState(false);
    const [isConfirming, setIsConfirming] = useState(false);
    const isRebuilding = isSending || run?.status === 'pending';
    const server = notice.server ?? null;
    // A run of an earlier loss says nothing about this one.
    const hasFailed = !isRebuilding && run?.status === 'failed' && server !== null && run.startedAt >= server.lostAt;

    useLiveProps({ channel: null, props: ['actionRuns', 'notice', 'composer', 'thread'], isWaiting: run?.status === 'pending' });

    const holdsOnlyCopy = server?.holdsOnlyCopy ?? false;
    const onlyOwner = server?.onlyOwner ?? null;
    const warning = `This thread has work that is not published. The only copy is on ${server?.name}. If you rebuild, that work is lost.`;

    function text(): string {
        if (server === null) {
            return notice.body;
        }

        const lost = `Yak lost contact with ${server.name} at ${formatWhen(server.lostAt)}. If it comes back, this thread continues by itself.`;

        if (holdsOnlyCopy) {
            return `${lost} ${warning}${onlyOwner === null ? '' : ` Only ${onlyOwner} can rebuild it.`}`;
        }

        return `${lost} You can also rebuild the sandbox on another server ${
            server.savedAt === null
                ? 'from the branch as it is on GitHub. Changes that were not pushed are lost.'
                : `from the last saved work (${formatWhen(server.savedAt)}). Changes after that are lost.`
        }`;
    }

    function rebuild(): void {
        router.post(rebuildElsewhere.url(threadId), holdsOnlyCopy ? { loses_unpublished_work: true } : {}, {
            preserveScroll: true,
            onStart: () => setIsSending(true),
            onFinish: () => {
                setIsSending(false);
                setIsConfirming(false);
            },
        });
    }

    return (
        <div className="rounded-card bg-warn-soft p-4" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start gap-3">
                <ServerOff className="mt-0.5 size-4 shrink-0 text-warn" aria-hidden />
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">{notice.title}</p>
                    <p className="mt-1 text-[13px] text-muted">{text()}</p>
                    {hasFailed && <p className="mt-2 text-[13px] text-fail" role="alert" data-testid="rebuild-elsewhere-failure">{run.message}</p>}
                    {!readonly && onlyOwner === null && (
                        <div className="mt-3">
                            <Button
                                onClick={() => holdsOnlyCopy ? setIsConfirming(true) : rebuild()}
                                pending={isRebuilding}
                                disabled={isRebuilding}
                                data-testid="rebuild-elsewhere"
                            >
                                {hasFailed ? 'Try again' : 'Rebuild on another server'}
                            </Button>
                        </div>
                    )}
                    {run?.status === 'pending' && <div className="mt-3"><PendingAction run={run} status={STEPS[0]} steps={STEPS} /></div>}
                </div>
            </div>
            <ConfirmDialog
                open={isConfirming}
                onOpenChange={setIsConfirming}
                title="Rebuild without the unpublished work?"
                body={warning}
                confirmLabel="Rebuild and lose the work"
                busy={isSending}
                onConfirm={rebuild}
            />
        </div>
    );
}
