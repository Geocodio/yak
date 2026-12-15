import { usePoll } from '@inertiajs/react';
import { useState } from 'react';
import { PublicTextChecks } from '@/components/threads/board/PublicTextCheck';
import type { PublicReview } from '@/types/threads';

const REVIEW_POLL_MS = 10_000;

/** The brief of a public sub-thread, on the sub-thread's own page: a person reads it and sends it from here, or finds the main thread that can. */
export function PublicReviewCard({ review, parentId }: { review: PublicReview; parentId: string }) {
    const [announcement, setAnnouncement] = useState('');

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
                    onDecided={(what) => setAnnouncement(what === 'sent' ? 'Sent.' : 'Left out.')}
                    onOwnPage={{ waitingSince: review.waitingSince, parentId }}
                />
                <p className="sr-only" role="status">
                    {announcement}
                </p>
            </div>
        </div>
    );
}
