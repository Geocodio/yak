import { router } from '@inertiajs/react';
import { Button, IconButton, Textarea, cn } from '@geocodio/console-ui';
import { ArrowLeft, ChevronLeft, ChevronRight, CircleQuestionMark, PenLine } from 'lucide-react';
import { useContext, useEffect, useRef, useState, type ReactNode } from 'react';
import { answer as answerQuestion, dismiss as dismissQuestion } from '@/routes/threads/open-questions';
import { readableName } from '@/components/threads/conversation/stackLine';
import type { OpenQuestion } from '@/types/redesign';
import type { SharedProps } from '@/types/shared';
import { PinButton } from './PinButton';
import { QuestionPinContext } from './questionPin';
import { cardDraftKey, useCardDraft } from './useCardDraft';

type Props = {
    questions: OpenQuestion[];
    /** Whether other people can answer too. */
    isShared: boolean;
    /** Whether another sub-thread works now, so the card can say that nothing waits for the answer. */
    isOtherWorkRunning?: boolean;
};

/**
 * The questions Yak asked at the end of a reply, and those of the sub-threads, one at a time at the end of the thread. They
 * hold nothing up: the person answers with a click or in their own words, or puts the question away.
 */
export function OpenQuestionCards({ questions, isShared, isOtherWorkRunning = false }: Props) {
    const [chosen, setChosen] = useState(0);
    const isPinned = useContext(QuestionPinContext)?.isPinned === true;

    if (questions.length === 0) {
        return null;
    }

    const index = Math.min(chosen, questions.length - 1);
    const question = questions[index];
    const hasOthers = questions.length > 1;

    return (
        <div className={cn('pt-4', isPinned && 'min-h-0 overflow-y-auto')} data-testid="open-questions">
            <div className="mx-auto max-w-[820px]">
                <OpenQuestionCard
                    key={question.id}
                    question={question}
                    isShared={isShared || question.forName !== null}
                    isOtherWorkRunning={isOtherWorkRunning}
                    before={count(questions.slice(0, index))}
                    all={count(questions)}
                    pager={
                        hasOthers && (
                            <nav aria-label="Questions" className="flex items-center gap-0.5">
                                <IconButton label="Previous question" disabled={index === 0} onClick={() => setChosen(index - 1)}>
                                    <ChevronLeft size={14} aria-hidden />
                                </IconButton>
                                <IconButton label="Next question" disabled={index === questions.length - 1} onClick={() => setChosen(index + 1)} data-testid="open-question-next">
                                    <ChevronRight size={14} aria-hidden />
                                </IconButton>
                            </nav>
                        )
                    }
                />
            </div>
        </div>
    );
}

/** How many questions these cards hold; one card can ask several. */
const count = (questions: OpenQuestion[]): number => questions.reduce((sum, question) => sum + question.questions.length, 0);

/** One card. `before` and `all` place its current question among the questions of all cards. */
function OpenQuestionCard({ question, isShared, isOtherWorkRunning, before, all, pager }: { question: OpenQuestion; isShared: boolean; isOtherWorkRunning: boolean; before: number; all: number; pager: ReactNode }) {
    const draft = (field: string) => cardDraftKey(question.threadId, 'open_question', `${question.id}:${field}`);
    const [answers, setAnswers] = useCardDraft<string[]>(draft('answers'), []);
    const [step, setStep] = useCardDraft(draft('step'), 0);
    const [ownWords, setOwnWords] = useCardDraft<string | null>(draft('words'), null);
    const [pending, setPending] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const hasMoved = useRef(false);
    const total = question.questions.length;
    const current = question.questions[Math.min(step, total - 1)];
    const isWriting = ownWords !== null || current.options.length === 0;
    const isBusy = pending !== null;
    // Only a question for somebody else has a name, so a person alone never reads one.
    const forWhom = question.forName === null ? '' : ` ${question.forName}`;

    // Going on to the next question takes the keyboard along.
    useEffect(() => {
        if (hasMoved.current) {
            heading.current?.focus({ preventScroll: true });
        }
    }, [step]);

    const move = (to: number) => {
        hasMoved.current = true;
        setOwnWords(null);
        setStep(to);
    };

    const visit = (key: string, send: (options: Parameters<typeof router.post>[2]) => void) => {
        setPending(key);
        setError(null);
        send({
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => setError((page.props as Partial<SharedProps>).flash?.error ?? null),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'The answer could not be sent. Try again.'),
            onHttpException: () => {
                setError('The answer could not be sent. Try again.');

                return false;
            },
            onNetworkError: () => {
                setError('You are offline. Try again when the connection is back.');

                return false;
            },
            onFinish: () => setPending(null),
        });
    };

    const pick = (words: string) => {
        const given = [...answers.slice(0, step), words, ...answers.slice(step + 1)];
        setAnswers(given);

        if (step < total - 1) {
            move(step + 1);

            return;
        }

        visit(words, (options) => router.post(answerQuestion.url(question.threadId), { answers: given, id: question.id }, options));
    };

    const putAway = () => visit('dismiss', (options) => router.delete(dismissQuestion.url(question.threadId, { query: { id: question.id } }), options));

    return (
        <section id="card-open-question" aria-labelledby={`open-question-${question.id}`} aria-busy={isBusy} className="row-enter rounded-card border border-accent/40 bg-panel" data-testid="open-question" data-kind={question.kind}>
            <div className="rounded-[inherit] bg-accent-soft/40 px-3.5 pt-2.5 pb-3">
                <div className="mb-0.5 flex min-h-[26px] items-start gap-1.5 text-[12px] leading-[18px] text-muted max-sm:mb-1.5">
                    <CircleQuestionMark size={14} className="mt-1.5 shrink-0 text-accent-text max-sm:mt-[11px]" aria-hidden />
                    <span className="min-w-0 py-1 max-sm:py-[9px]" data-testid="open-question-from">
                        {question.from === null ? (
                            `Yak asks${forWhom}${isShared ? '.' : ''}`
                        ) : (
                            <>
                                <span className="font-medium text-body">{readableName(question.from)}</span> asks{forWhom}{isShared && question.canAnswer ? '.' : isOtherWorkRunning && <span className="max-sm:hidden">. The other sub-threads keep working.</span>}
                            </>
                        )}
                        {isShared && question.canAnswer && ' Anyone here can answer.'}
                    </span>
                    <span className="ml-auto flex shrink-0 items-center gap-1">
                        {all > 1 && (
                            <span className="tnum mr-1" data-testid="open-question-position">
                                {before + Math.min(step, total - 1) + 1} of {all}
                            </span>
                        )}
                        {pager}
                        <PinButton className="h-[26px]" />
                        {question.canAnswer && (
                            <Button variant="tertiary" onClick={putAway} pending={pending === 'dismiss'} disabled={isBusy} className="-mr-2 h-[26px] px-2 text-[12px] max-sm:h-9" data-testid="open-question-dismiss">
                                Not now
                            </Button>
                        )}
                    </span>
                </div>
                <h2 ref={heading} id={`open-question-${question.id}`} tabIndex={-1} className="text-[14px] leading-snug font-semibold wrap-break-word text-body outline-none">
                    {current.text}
                </h2>

                {!question.canAnswer ? (
                    <p className="mt-1 text-[12.5px] text-muted">Waits for somebody who can write in this thread.</p>
                ) : (
                    <>
                        {current.options.length > 0 && (
                            <div className="mt-2.5 flex flex-wrap gap-2" role="group" aria-label="Answers">
                                {current.options.map((option, index) => (
                                    <Button key={option} variant={answers[step] === option || (answers[step] === undefined && index === 0 && !isWriting) ? 'primary' : 'secondary'} onClick={() => pick(option)} pending={pending === option} disabled={isBusy} className="h-auto min-h-8 py-1 text-left whitespace-normal max-sm:min-h-10" data-testid="open-question-option">
                                        {option}
                                    </Button>
                                ))}
                                {!isWriting && (
                                    <Button variant="tertiary" icon={<PenLine aria-hidden />} onClick={() => setOwnWords('')} disabled={isBusy} className="max-sm:min-h-10 max-sm:px-1" data-testid="open-question-write">
                                        Write your own
                                    </Button>
                                )}
                            </div>
                        )}
                        {isWriting && (
                            <form
                                className="mt-2.5 flex items-end gap-2 max-sm:flex-col max-sm:items-stretch"
                                onSubmit={(event) => {
                                    event.preventDefault();

                                    if ((ownWords ?? '').trim() !== '' && !isBusy) {
                                        pick((ownWords ?? '').trim());
                                    }
                                }}
                            >
                                <Textarea
                                    rows={2}
                                    autoFocus={current.options.length > 0}
                                    maxLength={2000}
                                    value={ownWords ?? ''}
                                    onChange={(event) => setOwnWords(event.target.value)}
                                    onKeyDown={(event) => {
                                        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                                            event.currentTarget.form?.requestSubmit();
                                        }
                                        if (event.key === 'Escape' && current.options.length > 0) {
                                            event.stopPropagation();
                                            setOwnWords(null);
                                        }
                                    }}
                                    aria-label="Your answer"
                                    placeholder="Your answer"
                                    className="min-w-0 flex-1"
                                    data-testid="open-question-words"
                                />
                                <Button type="submit" variant="primary" pending={isBusy && pending === (ownWords ?? '').trim()} disabled={isBusy || (ownWords ?? '').trim() === ''} className="max-sm:min-h-10" data-testid="open-question-send">
                                    {step < total - 1 ? 'Next' : 'Send answer'}
                                </Button>
                            </form>
                        )}
                        {error !== null && (
                            <p role="alert" className="mt-2 text-[12.5px] text-fail" data-testid="open-question-error">
                                {error}
                            </p>
                        )}
                        {step > 0 && (
                            <Button variant="tertiary" icon={<ArrowLeft aria-hidden />} onClick={() => move(step - 1)} disabled={isBusy} className="mt-1 -mb-1.5 -ml-2 px-2 max-sm:min-h-10" data-testid="open-question-back">
                                Back
                            </Button>
                        )}
                    </>
                )}
            </div>
        </section>
    );
}
