import { Button } from '@geocodio/console-ui';
import { useState } from 'react';
import type { ReviewQuestions } from './useReviewQuestions';
import type { ReviewSpot } from './types';

export const FIELD = 'w-full resize-none rounded-control border border-hair bg-panel px-2 py-1.5 text-[16px] text-body outline-none placeholder:text-faint focus:border-accent sm:text-[12.5px]';

/** A comment made from an answer, which the person changes before it goes to their pending review. */
export function CommentForm({ review, spot, initialBody, onClose }: { review: ReviewQuestions; spot: ReviewSpot; initialBody: string; onClose: () => void }) {
    const [body, setBody] = useState(initialBody);
    const [state, setState] = useState<'writing' | 'sending' | 'added'>('writing');
    const [error, setError] = useState<string | null>(null);

    if (state === 'added') {
        return <p className="text-[12px] text-muted" role="status" data-testid="review-comment-added">Added to your pending review on GitHub. Only you see it until you send the review.</p>;
    }

    const add = async (): Promise<void> => {
        setState('sending');
        setError(null);

        try {
            await review.addToReview(spot, body.trim());
            setState('added');
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'Yak could not add the comment. Try again.');
            setState('writing');
        }
    };

    return (
        <div className="flex flex-col gap-2" data-testid="review-comment-form">
            <textarea className={FIELD} rows={4} value={body} onChange={(event) => setBody(event.target.value)} aria-label="Comment for your review" autoFocus />
            {error !== null && <p className="text-[12px] text-fail" role="alert">{error}</p>}
            <div className="flex justify-end gap-2">
                <Button variant="secondary" className="h-7" onClick={onClose}>Cancel</Button>
                <Button variant="primary" className="h-7" pending={state === 'sending'} disabled={body.trim() === '' || !review.isOnline} onClick={() => void add()}>Add to review</Button>
            </div>
        </div>
    );
}
