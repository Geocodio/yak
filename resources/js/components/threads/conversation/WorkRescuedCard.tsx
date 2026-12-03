import { router } from '@inertiajs/react';
import { GitBranch } from 'lucide-react';
import { dismiss } from '@/routes/threads/wip-rescue';
import type { ThreadNotice } from '@/types/threads';

/** Tells the person that Yak's last commits moved to a rescue branch because the thread branch changed under them. */
export function WorkRescuedCard({ notice, threadId, readonly }: { notice: ThreadNotice; threadId: string; readonly: boolean }) {
    return (
        <div className="rounded-card bg-warn-soft p-4" data-testid="thread-notice" data-kind={notice.kind}>
            <div className="flex items-start gap-3">
                <GitBranch className="mt-0.5 size-4 shrink-0 text-warn" aria-hidden />
                <div className="min-w-0 flex-1">
                    <p className="text-[13px] font-medium text-body">{notice.title}</p>
                    <p className="mt-1 text-[13px] text-muted">{notice.body}</p>
                    <div className="mt-3 flex items-center gap-3">
                        {notice.rescueCompareUrl != null && (
                            <a href={notice.rescueCompareUrl} target="_blank" rel="noreferrer" data-testid="thread-rescue-compare" className="text-[13px] text-body underline">
                                Compare on GitHub
                            </a>
                        )}
                        {!readonly && (
                            <button type="button" data-testid="thread-rescue-dismiss" onClick={() => router.post(dismiss.url(threadId), {}, { preserveScroll: true })} className="text-[13px] text-muted underline">
                                Dismiss
                            </button>
                        )}
                    </div>
                </div>
            </div>
        </div>
    );
}
