import { cn } from '@geocodio/console-ui';
import { Check, CircleHelp } from 'lucide-react';
import type { ThreadAnsweredQuestions } from '@/types/threads';

/** The suffix Claude puts on the option it suggests; the card shows it as a badge. */
const RECOMMENDED_SUFFIX = /\s*\(recommended\)\s*$/i;

/** Claude's questions and the person's answers, in place of the answer's text: each question with every option, the picked ones marked. */
export function AnsweredQuestionsCard({ answered }: { answered: ThreadAnsweredQuestions }) {
    return (
        <section className="mt-1.5 overflow-hidden rounded-xl border border-hair bg-panel" aria-label={answered.cancelled ? 'Cancelled questions' : answered.questions.length === 1 ? 'Answered question' : 'Answered questions'} data-testid="answered-questions">
            {answered.questions.map((question, index) => (
                <div key={index} className={cn(index > 0 && 'border-t border-hair')} data-testid="answered-question">
                    <div className="flex items-center gap-2 border-b border-hair px-4 py-2.5 text-[12px] text-muted">
                        <CircleHelp className="size-3.5" aria-hidden />
                        <span className="font-medium text-body">Question</span>
                        {question.header !== '' && <span className="rounded-pill bg-panel-2 px-2 py-px text-[11px]">{question.header}</span>}
                        <span className={cn('ml-auto inline-flex items-center gap-1 font-medium', answered.leftToClaude || answered.cancelled || question.skipped ? 'text-muted' : 'text-ok')}>
                            {answered.cancelled ? (
                                'Not answered'
                            ) : answered.leftToClaude ? (
                                'Left to Yak'
                            ) : question.skipped ? (
                                'Skipped'
                            ) : (
                                <>
                                    <Check className="size-3.5" aria-hidden />
                                    Answered
                                </>
                            )}
                        </span>
                    </div>
                    <p className="px-4 pt-3 pb-1.5 text-[14px] leading-normal text-body">{question.question}</p>
                    <ul className="flex flex-col gap-1 px-3 pb-3">
                        {question.options.map((option) => (
                            <li key={option.label} className={cn('flex items-start gap-2.5 rounded-lg px-3 py-2', option.chosen && 'bg-ok-soft')} data-testid={option.chosen ? 'answered-option-chosen' : 'answered-option'}>
                                {option.chosen ? <ChosenMark /> : <span className="mt-0.5 size-4 shrink-0 rounded-pill border-[1.5px] border-hair-strong" aria-hidden />}
                                <div className="min-w-0 flex-1">
                                    <div className={cn('flex flex-wrap items-center gap-2 text-[13.5px]', option.chosen ? 'font-medium text-body' : 'text-muted')}>
                                        {option.label.replace(RECOMMENDED_SUFFIX, '')}
                                        {option.chosen && <span className="sr-only">(picked)</span>}
                                        {RECOMMENDED_SUFFIX.test(option.label) && <span className="rounded-pill bg-accent-soft px-1.5 py-px text-[10.5px] font-medium text-accent-text">Recommended</span>}
                                    </div>
                                    {option.description && <p className="mt-0.5 text-[12.5px] text-muted">{option.description}</p>}
                                </div>
                            </li>
                        ))}
                        {question.other !== null && (
                            <li className="flex items-start gap-2.5 rounded-lg bg-ok-soft px-3 py-2" data-testid="answered-option-other">
                                <ChosenMark />
                                <div className="min-w-0 flex-1 text-[13.5px]">
                                    <span className="font-medium text-body">Other</span>
                                    <p className="mt-0.5 whitespace-pre-wrap text-body">{question.other}</p>
                                </div>
                            </li>
                        )}
                    </ul>
                </div>
            ))}
            {answered.note !== null && (
                <p className="border-t border-hair px-4 py-3 text-[13px] whitespace-pre-wrap text-body" data-testid="answered-questions-note">
                    {answered.note}
                </p>
            )}
        </section>
    );
}

function ChosenMark() {
    return (
        <span className="mt-0.5 flex size-4 shrink-0 items-center justify-center rounded-pill bg-ok text-accent-ink">
            <Check className="size-2.5" strokeWidth={3.5} aria-hidden />
        </span>
    );
}
