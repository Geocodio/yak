import { cn } from '@geocodio/console-ui';
import { Check, Circle, Loader2, X } from 'lucide-react';
import { useRef } from 'react';
import { StatusButton } from '@/threads/panels/review/ReviewStatusParts';
import { STILLS } from './clips';
import { useTellInView } from './cardsInView';
import { cardChecks, cardTitle, type CardCheck } from './reviewCard';
import type { ReviewCardState } from './useReviewCards';
import { useReviewScene, type ReviewScene } from './useReviewScene';

/** Yak, the stamp and the barrier. Decoration: the words and Merge say it all. The ink is flat on the card, so its letters keep their shape. */
function Scene({ scene }: { scene: ReviewScene }) {
    return (
        <div aria-hidden className="review-scene" data-testid="review-scene" data-playing={scene.playing ?? ''}>
            {scene.hasInk && (
                <svg viewBox="0 0 96 50" className="review-scene-ink" data-testid="review-scene-ink">
                    <ellipse cx="48" cy="25" rx="45.5" ry="22.5" fill="none" stroke="currentColor" strokeWidth="3.6" />
                    <text x="48" y="33.2" textAnchor="middle" fontWeight="700" fontSize="23" fill="currentColor">LGTM</text>
                </svg>
            )}
            <img src={STILLS[scene.still]} alt="" width={256} height={164} draggable={false} className={cn(!scene.isStillShown && 'opacity-0')} />
            <video ref={scene.video} muted playsInline disablePictureInPicture tabIndex={-1} width={256} height={164} className={cn(!scene.isVideoShown && 'opacity-0')} />
        </div>
    );
}

const MARKS: Record<CardCheck['state'], React.ReactNode> = {
    done: <Check size={13} strokeWidth={2.4} aria-hidden className="text-ok" />,
    running: <Loader2 size={12} strokeWidth={2.4} aria-hidden className="animate-spin motion-reduce:animate-none" />,
    waiting: <Circle size={10} strokeWidth={2.8} aria-hidden />,
    failed: <X size={13} strokeWidth={2.4} aria-hidden className="text-fail" />,
};

/** The newest clean review of a pull request: Yak stamps LGTM, and opens the barrier to Merge once nothing is missing. */
export function ReviewResultCard({ threadId, view, clip, canDrive }: ReviewCardState & { threadId: string; canDrive: boolean }) {
    const { status } = view;
    const { number } = view.review.pullRequest;
    const isReady = status.key === 'ready';
    const scene = useReviewScene(isReady || status.key === 'merged', clip);
    const checks = cardChecks(view);
    const card = useRef<HTMLElement>(null);
    useTellInView(card, view.review.pullRequest.url);

    return (
        <section ref={card} className={cn('review-card relative mt-14 ml-9 rounded-card border border-hair bg-panel', scene.playing === 'stamp' && scene.hasInk && 'review-card-hit')} aria-label={`Yak's review of #${number}`} data-testid="review-result-card" data-status={status.key} data-pull-request={number}>
            <div className="review-card-words">
                <p className="m-0 truncate text-[13.5px] font-semibold text-body" data-testid="review-card-title">{cardTitle(status.key, number)}</p>
                {checks.length > 0 && (
                    <ul className="m-0 mt-0.5 flex list-none items-center gap-2.5 overflow-hidden p-0 whitespace-nowrap text-[12px] text-muted" data-testid="review-card-checks">
                        {checks.map(({ word, state }) => (
                            <li key={word} className={cn('flex items-center gap-1', state !== 'running' && state !== 'waiting' && 'text-body')}>
                                {MARKS[state]}
                                {word}
                                <span className="sr-only">: {state}</span>
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <Scene scene={scene} />
            {isReady && canDrive && scene.isBarrierUp && <StatusButton threadId={threadId} view={view} isPrimary mergeLabel="Merge" onSelect={() => undefined} onRefusal={() => undefined} testId="review-card-merge" className="review-card-merge" />}
        </section>
    );
}
