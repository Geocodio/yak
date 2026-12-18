import { clockTime } from '@/components/threads/reviews/reviewWords';
import type { ReviewEvent } from '@/types/reviews';

/** A clean review's header: the mascot stands in front of the card's corner and an LGTM stamp lands on the right. */
function LooksGoodToMe({ event, aux }: { event: ReviewEvent; aux: string[] }) {
    return (
        <header className="flex min-h-14 items-center gap-3 py-3 pr-3 pl-[104px]" data-testid="review-result-clean">
            <img src="/mascot-lgtm.webp" alt="" width={70} height={91} className="lgtm-mascot pointer-events-none absolute -top-10 left-4 z-[1] h-[91px] w-auto select-none" draggable={false} />
            <div className="min-w-0 flex-1">
                <p className="m-0 text-[13.5px]">
                    <strong className="font-semibold text-body">Yak reviewed #{event.pullRequest.number}</strong>
                    {event.verdict !== null && (
                        <span className="font-semibold text-ok" data-testid="review-result-verdict">
                            {' '}
                            · {event.verdict}
                        </span>
                    )}
                </p>
                <p className="tnum m-0 mt-0.5 text-[12px] text-muted">{['Nothing to fix', ...aux].join(' · ')}</p>
            </div>
            <span aria-hidden className="lgtm-stamp" data-testid="review-lgtm-stamp">
                <span className="lgtm-stamp-ring">{event.verdict === 'Approved' ? 'Approved' : 'Yak'}</span>
                <span className="lgtm-stamp-word">LGTM</span>
                <span className="lgtm-stamp-ring">#{event.pullRequest.number}</span>
            </span>
        </header>
    );
}

/** A clean review in the conversation: the LGTM stamp card, with the mascot on its corner. Other reviews are one line of history. */
export function ReviewResultCard({ event }: { event: ReviewEvent }) {
    const aux = [event.isFollowUp ? 'follow-up review' : 'fast review', event.sha?.slice(0, 7), clockTime(event.at)].filter((part): part is string => part !== undefined && part !== null);

    return (
        <section className="relative mt-12 ml-9 rounded-card border border-hair bg-panel" aria-label={`Yak's review of #${event.pullRequest.number}`} data-testid="review-result-card" data-pull-request={event.pullRequest.number}>
            <LooksGoodToMe event={event} aux={aux} />
        </section>
    );
}
