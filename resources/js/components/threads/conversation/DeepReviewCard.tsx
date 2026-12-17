import { ScanSearch } from 'lucide-react';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import type { ReviewEvent } from '@/types/reviews';
import { FindingList } from './ReviewResultCard';

function plural(count: number, word: string): string {
    return `${count} ${word}${count === 1 ? '' : 's'}`;
}

/** What a deep review did when it finished: the findings it added and the ones it withdrew. */
export function DeepReviewCard({ event }: { event: ReviewEvent }) {
    const summary = [event.added > 0 ? `added ${plural(event.added, 'finding')}` : 'added nothing', event.withdrawn > 0 ? `withdrew ${plural(event.withdrawn, 'finding')}` : null].filter((part): part is string => part !== null).join(', ');

    return (
        <section className="ml-9 overflow-hidden rounded-card border border-hair bg-panel" aria-label={`Deep review of #${event.pullRequest.number}`} data-testid="deep-review-card" data-pull-request={event.pullRequest.number}>
            <header className="flex flex-wrap items-baseline gap-x-2 gap-y-0.5 px-3 py-2.5 text-[13px]">
                <ScanSearch size={14} aria-hidden className="self-center text-muted" />
                <strong className="font-semibold text-body">Deep review finished on #{event.pullRequest.number}</strong>
                <span className="text-muted">· {summary}</span>
                <span className="tnum ml-auto text-[12px] text-muted">{[event.sha?.slice(0, 7), clockTime(event.at)].filter(Boolean).join(' · ')}</span>
            </header>
            {event.findings.length > 0 && (
                <div className="border-t border-hair">
                    <FindingList findings={event.findings} testId={`deep-findings-${event.key}`} pullRequest={event.pullRequest} />
                </div>
            )}
        </section>
    );
}
