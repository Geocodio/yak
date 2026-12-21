import { Ban, ChevronDown, Info, MessageSquare, ShieldCheck } from 'lucide-react';
import type { StepHold, StepHoldAnswer } from '@/types/threads';
import { Timestamp } from '../conversation/Timestamp';
import { answeredWord } from './holdReply';
import { HeldCommand } from './HeldCommand';

function AnswerIcon({ answer }: { answer: StepHoldAnswer }) {
    if (answer === 'dont_allow' || answer === 'ended' || answer === 'skipped') {
        return <Ban size={14} className="shrink-0 text-muted" aria-hidden />;
    }

    return answer === 'replied' ? <MessageSquare size={14} className="shrink-0 text-muted" aria-hidden /> : <ShieldCheck size={14} className="shrink-0 text-ok" aria-hidden />;
}

/** An answered step folded to one line: the title and the answer; it opens to the step and why it was held. */
export function HeldStepRow({ hold, answer, answeredAt }: { hold: StepHold; answer: StepHoldAnswer; answeredAt: string | null }) {
    return (
        <details className="group overflow-hidden rounded-card bg-panel-2 text-[12.5px] text-muted @min-[34rem]:ml-9" data-testid="held-step-row" data-answer={answer}>
            <summary className="flex cursor-pointer list-none items-center gap-2.5 rounded-card px-3 py-2 leading-[18px] transition-colors duration-(--duration-quick) hover:text-body motion-reduce:transition-none [&::-webkit-details-marker]:hidden">
                <AnswerIcon answer={answer} />
                <span className="min-w-0 flex-1 truncate">
                    <b className="font-medium text-body">{hold.title}</b> · {answeredWord(answer)}
                </span>
                {answeredAt !== null && <Timestamp at={answeredAt} className="shrink-0 text-faint" />}
                <ChevronDown size={14} className="shrink-0 text-faint transition-[rotate] duration-(--duration-quick) ease-(--ease-out-quart) group-open:rotate-180 motion-reduce:transition-none" aria-hidden />
            </summary>
            <div className="row-enter px-3 pb-2.5 pl-9">
                <HeldCommand command={hold.command} className="bg-panel" />
                {hold.reason !== null && (
                    <p className="mt-2.5 flex items-start gap-1.5 text-[12.5px] leading-[18px] text-muted">
                        <Info size={13} className="mt-0.5 shrink-0" aria-hidden />
                        <span>{hold.reason}</span>
                    </p>
                )}
            </div>
        </details>
    );
}
