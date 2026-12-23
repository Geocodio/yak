import { useForm } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { ArrowLeft, ArrowRight, Check, ChevronDown } from 'lucide-react';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { store as storeThreadAnswers } from '@/routes/threads/clarification-answers';
import { answerNote, emptyAnswer, hasPictures, isAnswered, type QuestionAnswer } from '@/components/tasks/questions/answers';
import { QuestionBody } from '@/components/tasks/questions/QuestionBody';
import { QuestionPictures } from '@/components/tasks/questions/QuestionPictures';
import { firstQuestionWithError, nextStep, visibleStep } from '@/components/tasks/questions/steps';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import type { QuestionData } from '@/types/tasks';

type Props = {
    threadId: string;
    questions: QuestionData[];
    who?: string;
    footer?: string;
    isLive?: boolean;
    /** Folded to one line, so the person can read the conversation first. The answers so far are kept. */
    isFolded?: boolean;
    onFoldChange: (isFolded: boolean) => void;
};

/** The questions Yak waits on: answers at the left, the picture that helps to decide at the right. Only the answers scroll, so the picture and the buttons stay in view. */
export function QuestionsForm({ threadId, questions, who = 'Yak', footer = 'Your answers are sent as your next message.', isLive = false, isFolded = false, onFoldChange }: Props) {
    const form = useForm<{ answers: Record<string, { choices: string[]; other: string | null }>; note: string }>({ answers: {}, note: '' });
    // The questions are part of the key, so a new round never starts with the answers of the one before.
    const draft = (field: string) => cardDraftKey(threadId, 'question', `${questions.map((question) => `${question.id}=${question.question}`).join('|')}:${field}`);
    const [answers, setAnswers] = useCardDraft<Record<string, QuestionAnswer>>(draft('answers'), Object.fromEntries(questions.map((question) => [question.id, emptyAnswer()])));
    const [note, setNote] = useCardDraft(draft('note'), '');
    const [isCancelling, setIsCancelling] = useState(false);
    const [failure, setFailure] = useState<{ action: 'send' | 'cancel'; message: string } | null>(null);
    const errors = form.errors as Record<string, string | undefined>;
    const [chosenStep, setChosenStep] = useCardDraft(draft('step'), 0);
    const step = visibleStep(chosenStep, questions.length);
    const [shownSteps, setShownSteps] = useCardDraft<number[]>(draft('shown-steps'), [0]);
    const next = nextStep(step, questions.length, shownSteps);
    const isStepped = questions.length > 1;
    const shouldFocusStep = useRef(false);
    const mainButton = useRef<HTMLButtonElement>(null);

    // Moving between questions takes keyboard focus along, so the next Tab starts inside the question shown.
    const setStep = (index: number) => {
        shouldFocusStep.current = true;
        setChosenStep(index);
        setShownSteps((shown) => (shown.includes(index) ? shown : [...shown, index]));
    };

    useEffect(() => {
        if (shouldFocusStep.current) {
            shouldFocusStep.current = false;
            document.getElementById(`question-${questions[step]?.id}-label`)?.focus();
        }
    }, [step]); // eslint-disable-line react-hooks/exhaustive-deps

    // A validation error on a question that is not shown brings that question forward.
    useEffect(() => {
        const failing = firstQuestionWithError(questions.map((question) => question.id), Object.keys(form.errors));

        if (failing !== -1) {
            setStep(failing);
        }
    }, [form.errors]); // eslint-disable-line react-hooks/exhaustive-deps

    const answeredCount = questions.filter((question) => isAnswered(answers[question.id])).length;

    const updateAnswer = (question: QuestionData, answer: QuestionAnswer) => setAnswers({ ...answers, [question.id]: answer });

    // Returns nothing, so the global handlers still run: they reload an ended session and tell the phone app that the send failed.
    const visitFor = (action: 'send' | 'cancel') => ({
        preserveScroll: true,
        onStart: () => setFailure(null),
        onHttpException: () => setFailure({ action, message: action === 'send' ? 'Your answers could not be sent. They are kept here. Try again.' : 'The questions could not be cancelled. Try again.' }),
        onNetworkError: () => setFailure({ action, message: `You are offline. Your answers are kept here. ${action === 'send' ? 'Try again' : 'Cancel again'} when the connection is back.` }),
    });

    const submit = () => {
        form.transform(() => ({
            answers: Object.fromEntries(
                questions.map((question) => {
                    return [question.id, { choices: answers[question.id].choices, other: answerNote(question.options, answers[question.id]) }];
                }),
            ),
            note,
        }));
        form.post(storeThreadAnswers.url(threadId), visitFor('send'));
    };

    const cancel = () => {
        setIsCancelling(true);
        form.transform(() => ({ cancel: true }));
        form.post(storeThreadAnswers.url(threadId), { ...visitFor('cancel'), onFinish: () => setIsCancelling(false) });
    };

    const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
        // React also passes on the keys of a picture at full size, which is drawn outside the card.
        if (event.key !== 'Enter' || (!event.metaKey && !event.ctrlKey) || !event.currentTarget.contains(event.target as Node)) {
            return;
        }

        event.preventDefault();

        // A held key repeats, and must not run through the questions and send.
        if (!event.repeat) {
            mainButton.current?.click();
        }
    };

    const title = `${who} needs your answer`;
    const errorText = errors.answers ?? failure?.message;

    if (isFolded) {
        return (
            <section id="card-question" aria-labelledby="questions-title" className="flex items-center gap-2 rounded-card border border-hair-strong bg-panel py-2 pr-2 pl-4 shadow-card" data-testid="questions-folded">
                <span aria-hidden className="size-2 flex-none rounded-full bg-warn" />
                <h2 id="questions-title" className="min-w-0 flex-1 text-[14px] font-semibold">
                    {title} · {questions.length} {questions.length === 1 ? 'question' : 'questions'}
                </h2>
                <Button variant="primary" onClick={() => onFoldChange(false)} data-testid="questions-unfold">
                    Answer
                </Button>
            </section>
        );
    }

    return (
        // A window as low as a phone on its side cannot hold the card, so the card keeps its height there and scrolls as a whole.
        // Focusable, so a click anywhere on the card brings Cmd+Enter to it, also in Safari, which does not focus a clicked button.
        <section id="card-question" aria-labelledby="questions-title" tabIndex={-1} onKeyDown={onKeyDown} className="@container flex min-h-0 flex-col [@media(max-height:500px)]:min-h-fit rounded-card border border-hair-strong bg-panel shadow-card outline-none" data-testid="questions-form">
            <div className="flex shrink-0 flex-wrap items-center gap-x-4 gap-y-2 border-b border-hair px-4 py-2 short:lg:py-1.5">
                <h2 id="questions-title" className="flex items-center gap-2 text-[14px] font-semibold" data-testid={isLive ? 'questions-live' : undefined}>
                    <span aria-hidden className="size-2 flex-none rounded-full bg-warn" />
                    {title}
                </h2>
                {isStepped && (
                    <nav aria-label="Questions" className="flex flex-wrap items-center gap-1.5 @max-[720px]:order-last @max-[720px]:basis-full" data-testid="questions-stepper">
                        {questions.map((question, index) => {
                            const isCurrent = index === step;
                            const isDone = isAnswered(answers[question.id]);

                            return (
                                <button
                                    key={question.id}
                                    type="button"
                                    onClick={() => setStep(index)}
                                    aria-current={isCurrent ? 'step' : undefined}
                                    className={cn(
                                        'inline-flex min-h-7 cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12px] font-medium max-lg:min-h-9',
                                        isCurrent ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong bg-panel text-body hover:border-accent',
                                    )}
                                    data-testid={`questions-step-${question.id}`}
                                >
                                    {isDone ? <Check className="size-3.5" strokeWidth={2.5} aria-label="Answered" /> : <span className="tabular-nums opacity-70">{index + 1}</span>}
                                    {question.header}
                                </button>
                            );
                        })}
                    </nav>
                )}
                <div className="ml-auto flex items-center gap-1">
                    <span className="whitespace-nowrap text-[12px] text-muted @max-[480px]:hidden">{answeredCount} of {questions.length} answered</span>
                    <Button variant="tertiary" onClick={() => onFoldChange(true)} className="h-7 px-2 text-[12px] max-lg:h-10" data-testid="questions-fold">
                        <ChevronDown className="size-3.5" aria-hidden />
                        Fold
                    </Button>
                </div>
            </div>

            {errorText != null && <p role="alert" className="shrink-0 border-b border-hair bg-fail-soft px-4 py-2 text-[12.5px] text-fail" data-testid="questions-error">{errorText}</p>}

            {questions.map((question, index) => {
                const hasContext = question.context.length > 0;

                return (
                    <fieldset
                        key={question.id}
                        hidden={index !== step}
                        aria-labelledby={`question-${question.id}-label`}
                        className={cn(
                            'flex min-h-40 min-w-0 flex-col overflow-y-auto',
                            hasContext && '@min-[720px]:grid @min-[720px]:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] @min-[720px]:grid-rows-[minmax(0,1fr)] @min-[720px]:overflow-hidden short:@min-[720px]:grid-cols-[minmax(0,11fr)_minmax(0,9fr)]',
                        )}
                        data-testid={`question-${question.id}`}
                    >
                        {/* In a narrow card the picture stands between the question and its answers, so this column gives up its box. */}
                        <div className={cn(hasContext ? 'contents @min-[720px]:block @min-[720px]:min-h-0 @min-[720px]:overflow-y-auto @min-[720px]:p-4 short:@min-[720px]:py-2.5' : 'w-full p-4 short:lg:py-2.5', !hasPictures([question]) && 'max-w-[820px]')}>
                            <div id={`question-${question.id}-label`} tabIndex={-1} className={cn('rounded-control text-[14px] font-semibold leading-snug whitespace-pre-line outline-none focus-visible:ring-2 focus-visible:ring-accent', hasContext ? '@max-[720px]:mx-4 @max-[720px]:mt-4 @min-[720px]:mb-2.5' : 'mb-2.5', 'short:lg:mb-1.5')}>
                                {question.question}
                            </div>
                            <div className={cn('@container min-w-0', hasContext && '@max-[720px]:order-1 @max-[720px]:px-4 @max-[720px]:pb-4')}>
                                <QuestionBody
                                    question={{ ...question, context: [] }}
                                    answer={answers[question.id]}
                                    who={who}
                                    error={errors[`answers.${question.id}`] ?? errors[`answers.${question.id}.other`]}
                                    onChange={(answer) => updateAnswer(question, answer)}
                                    isCompact
                                />
                            </div>
                        </div>
                        {hasContext && <QuestionPictures attachments={question.context} className="p-4 @max-[720px]:h-60 @max-[720px]:flex-none @max-[720px]:py-3 @min-[720px]:min-h-80 @min-[720px]:border-l @min-[720px]:border-hair @min-[720px]:bg-app @min-[720px]:p-3 short:@min-[720px]:min-h-0 @min-[720px]:[@media(max-height:500px)]:self-start" />}
                    </fieldset>
                );
            })}

            {!isLive && <div className="flex shrink-0 flex-col gap-1.5 border-t border-hair px-4 py-3">
                <label htmlFor="questions-note" className="text-[13px] font-semibold">Anything else? <span className="font-normal text-muted">(optional)</span></label>
                <Textarea id="questions-note" rows={1} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} data-testid="questions-note" />
                {errors.note && <p role="alert" className="text-[12px] text-fail">{errors.note}</p>}
            </div>}

            {/* The card scrolls below desktop width, with the conversation, and in a low window; its buttons stay at the bottom edge, past the padding of the scroller. */}
            <div className="flex shrink-0 flex-wrap items-center gap-2 rounded-b-card border-t border-hair bg-app px-4 py-2 short:lg:py-1.5 sticky -bottom-5 z-[1] lg:-bottom-3 short:lg:-bottom-1.5">
                <Button variant="tertiary" onClick={cancel} pending={form.processing && isCancelling} disabled={form.processing} className="-ml-2 px-2" data-testid="questions-cancel">
                    Cancel questions
                </Button>
                <span className="min-w-0 flex-1 text-[12px] text-muted @max-[720px]:hidden">{footer}</span>
                <div className="ml-auto flex items-center gap-2">
                    {step > 0 && (
                        <Button variant="secondary" onClick={() => setStep(step - 1)} disabled={form.processing} data-testid="questions-back">
                            <ArrowLeft className="size-3.5" aria-hidden />
                            Back
                        </Button>
                    )}
                    {next !== null ? (
                        <Button ref={mainButton} variant="primary" onClick={() => setStep(next)} disabled={form.processing} data-testid="questions-next">
                            Next: {questions[next].header}
                            <ArrowRight className="size-3.5" aria-hidden />
                        </Button>
                    ) : (
                        // Send takes the place of Next, so the second click of a double click on Next must not send.
                        <Button ref={mainButton} variant="primary" onClick={(event) => event.detail < 2 && submit()} pending={form.processing && !isCancelling} disabled={answeredCount === 0 || form.processing} data-testid="questions-submit">
                            {failure?.action === 'send' ? 'Try again' : 'Send answers'}
                        </Button>
                    )}
                </div>
            </div>
        </section>
    );
}
