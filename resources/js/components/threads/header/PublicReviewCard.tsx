import { usePoll } from '@inertiajs/react';
import { PublicTextChecks } from '@/components/threads/board/PublicTextCheck';
import type { PublicReview } from '@/types/threads';

const REVIEW_POLL_MS = 10_000;

/**
 * The texts that wait for a public sub-thread, on the sub-thread's own page: a person reads them and sends them from here, or finds the main
 * thread that can. The page announces the decision, because the card is gone once nothing waits.
 */
export function PublicReviewCard({ review, parentId, onDecided }: { review: PublicReview; parentId: string; onDecided: (announcement: string) => void }) {
    // Somebody else may send the brief from the main thread, so the page asks again until it is gone.
    usePoll(REVIEW_POLL_MS, { only: ['publicReview', 'request', 'progress', 'composer', 'thread', 'brief'] });

    return (
        <div className="px-4 pt-4 sm:px-8" data-testid="public-review">
            <div className="mx-auto max-w-[760px]">
                <PublicTextChecks
                    checks={review.checks}
                    rootId={review.rootId}
                    canDrive={review.canDrive}
                    decider={review.decider}
                    onDecided={(what) => onDecided(what === 'sent' ? 'Sent.' : 'Left out.')}
                    onOwnPage={{ waitingSince: review.waitingSince, parentId }}
                />
            </div>
        </div>
    );
}
