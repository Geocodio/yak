import { Check, Eye, Loader2 } from 'lucide-react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import type { ThreadMessage } from '@/types/threads';
import { AnsweredQuestionsCard } from './AnsweredQuestionsCard';
import type { ReviewTurn } from './reviewTurns';
import { Timestamp } from './Timestamp';

/** The start of a turn Yak took by itself to fix a review: like any message, with an eye on the avatar and a light tint. */
export function ReviewTurnMessage({ message, turn }: { message: ThreadMessage; turn: ReviewTurn }) {
    return (
        <div id={`message-${message.uuid ?? message.id}`} className="-mx-2 flex gap-3 rounded-card bg-info-soft px-2 py-2.5" data-testid="review-turn">
            <span className="relative mt-0.5 size-6 shrink-0">
                <YakAvatar className="size-6" />
                <span aria-hidden className="absolute -right-1.5 -bottom-1.5 grid size-[15px] place-items-center rounded-pill bg-info text-panel ring-2 ring-info-soft"><Eye size={9} strokeWidth={2.5} /></span>
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-baseline gap-x-2 text-[12px]">
                    <span className="font-medium text-body" data-testid="review-turn-round">Round {turn.round}</span>
                    {turn.result !== null && <span className="text-muted" data-testid="review-turn-result">{turn.result}</span>}
                    <Timestamp at={message.sentAt} className="text-muted" />
                </div>
                {message.answeredQuestions && <AnsweredQuestionsCard answered={message.answeredQuestions} />}
                {turn.steps.length > 0 && (
                    <ul className="m-0 mt-1.5 flex list-none flex-col gap-0.5 p-0">
                        {turn.steps.map((step) => (
                            <li key={step.text} className="flex items-center gap-2 text-[12.5px] leading-5 text-body" data-running={step.isRunning}>
                                {step.isRunning ? <Loader2 size={13} aria-hidden className="animate-spin text-info motion-reduce:animate-none" /> : <Check size={13} aria-hidden className="text-muted" />}
                                {step.text}
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </div>
    );
}
