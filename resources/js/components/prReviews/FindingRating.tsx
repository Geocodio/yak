import { Popover } from '@base-ui/react/popover';
import { router } from '@inertiajs/react';
import { Tooltip, cn } from '@geocodio/console-ui';
import { ThumbsDown, ThumbsUp } from 'lucide-react';
import { useState } from 'react';
import { rating as ratingRoute } from '@/routes/review-findings';
import type { FindingRating as FindingRatingState } from '@/types/reviews';

export const DOWN_REASONS = [
    { key: 'wrong', label: 'Wrong' },
    { key: 'noise', label: 'Noise / nitpick' },
    { key: 'wrong_severity', label: 'Wrong severity' },
    { key: 'already_handled', label: 'Already handled' },
] as const;

const YAK_ONLY = 'Saved in Yak only: link GitHub to post it there';

function send(findingId: number, data: { value: 'up' | 'down'; reason?: string; note?: string }) {
    router.post(ratingRoute.url(findingId), data, { preserveScroll: true, preserveState: true });
}

const BUTTON = 'inline-flex size-6 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent';

/**
 * 👍/👎 on one Yak finding. The rating is saved in Yak at once; GitHub gets the same reaction as the person when
 * they linked it and the finding has a comment there. A thumbs down asks for an optional reason.
 */
export function FindingRating({ findingId, rating }: { findingId: number; rating: FindingRatingState }) {
    const [isAsking, setIsAsking] = useState(false);
    const [note, setNote] = useState('');
    const hint = rating.postsToGitHub ? undefined : YAK_ONLY;
    const isFailed = rating.value !== null && rating.github === 'failed';

    const down = (reason?: string) => {
        send(findingId, { value: 'down', reason, note: note.trim() === '' ? undefined : note.trim() });
        setIsAsking(false);
    };

    return (
        <span className="inline-flex items-center gap-0.5" data-testid={`finding-rating-${findingId}`} data-value={rating.value ?? ''}>
            <Tooltip label={hint ?? 'Helpful'}>
                <button type="button" aria-label="Helpful" aria-pressed={rating.value === 'up'} className={cn(BUTTON, rating.value === 'up' && 'text-ok')} data-testid={`finding-rating-up-${findingId}`} onClick={() => send(findingId, { value: 'up' })}>
                    <ThumbsUp size={13} aria-hidden />
                </button>
            </Tooltip>
            <Popover.Root open={isAsking} onOpenChange={setIsAsking}>
                <Tooltip label={hint ?? 'Not helpful'}>
                    <Popover.Trigger render={<button type="button" aria-label="Not helpful" aria-pressed={rating.value === 'down'} className={cn(BUTTON, rating.value === 'down' && 'text-fail')} data-testid={`finding-rating-down-${findingId}`} />}>
                        <ThumbsDown size={13} aria-hidden />
                    </Popover.Trigger>
                </Tooltip>
                <Popover.Portal>
                    <Popover.Positioner side="bottom" align="end" sideOffset={6} className="z-50 outline-none">
                        <Popover.Popup className="ui-floating w-64 rounded-[10px] border border-hair-strong bg-panel p-2 text-[13px] text-body shadow-overlay outline-none" data-testid={`finding-rating-reasons-${findingId}`}>
                            <Popover.Title className="m-0 px-1 pb-1.5 text-[12px] font-semibold text-muted">What was off?</Popover.Title>
                            <div className="flex flex-wrap gap-1.5">
                                {DOWN_REASONS.map((reason) => (
                                    <button key={reason.key} type="button" className="cursor-pointer rounded-pill border border-hair px-2.5 py-1 text-[12px] hover:bg-panel-2" data-testid={`finding-rating-reason-${reason.key}`} onClick={() => down(reason.key)}>
                                        {reason.label}
                                    </button>
                                ))}
                            </div>
                            <textarea value={note} onChange={(event) => setNote(event.target.value)} maxLength={500} rows={2} placeholder="Add a note (optional)" aria-label="Note" className="mt-2 w-full resize-none rounded-control border border-hair bg-panel px-2 py-1 text-[12px]" data-testid={`finding-rating-note-${findingId}`} />
                            <button type="button" className="mt-1.5 w-full cursor-pointer rounded-control bg-panel-2 px-2 py-1 text-[12px] hover:bg-hair" data-testid={`finding-rating-send-${findingId}`} onClick={() => down()}>
                                Send
                            </button>
                        </Popover.Popup>
                    </Popover.Positioner>
                </Popover.Portal>
            </Popover.Root>
            {isFailed && rating.value !== null && (
                <span className="ml-1 text-[11.5px] text-muted" data-testid={`finding-rating-failed-${findingId}`}>
                    GitHub didn&apos;t take it ·{' '}
                    <button type="button" className="cursor-pointer text-accent-text hover:underline" onClick={() => send(findingId, { value: rating.value as 'up' | 'down', reason: rating.reason ?? undefined, note: rating.note ?? undefined })}>
                        Retry
                    </button>
                </span>
            )}
        </span>
    );
}
