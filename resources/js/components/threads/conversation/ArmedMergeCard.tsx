import { ArmedMergeBox } from '@/components/threads/header/merge/ArmedMergeBox';
import type { ArmedMerge } from '@/types/thread-pull-requests';

/**
 * A merge that Yak makes for a person once the checks pass, in the conversation: armed, paused, held or done. The
 * record comes again with every change of state, so the card always shows the latest; its buttons act on the open one.
 */
export function ArmedMergeCard({ armed, threadId, canAct }: { armed: ArmedMerge; threadId: string; canAct: boolean }) {
    return (
        <div className="ml-9" data-testid="armed-merge-card">
            <ArmedMergeBox armed={armed} threadId={threadId} canAct={canAct} className="px-4 py-3" />
        </div>
    );
}
