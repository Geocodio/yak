import { useForm } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { ArrowLeft, ArrowRight, Check } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { store as storeThreadAnswers } from '@/routes/threads/clarification-answers';
import { answerNote, emptyAnswer, isAnswered, type QuestionAnswer } from '@/components/tasks/questions/answers';
import { QuestionBody } from '@/components/tasks/questions/QuestionBody';
import { firstQuestionWithError, nextStep, visibleStep } from '@/components/tasks/questions/steps';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import type { QuestionData } from '@/types/tasks';

export function QuestionsForm({ threadId, questions, who = 'Yak', footer = 'Your answers are sent as your next message.', isLive = false }: { threadId: string; questions: QuestionData[]; who?: string; footer?: string; isLive?: boolean }) {
    const form = useForm<{ answers: Record<string, { choices: string[]; other: string | null }>; note: string }>({ answers: {}, note: '' });
    // The questions are part of the key, so a new round never starts with the answers of the one before.
    const draft = (field: string) => cardDraftKey(threadId, 'question', `${questions.map((question) => `${question.id}=${question.question}`).join('|')}:${field}`);
    const [answers, setAnswers] = useCardDraft<Record<string, QuestionAnswer>>(draft('answers'), Object.fromEntries(questions.map((question) => [question.id, emptyAnswer()])));
    const [note, setNote] = useCardDraft(draft('note'), '');
    const [isCancelling, setIsCancelling] = useState(false);
    const errors = form.errors as Record<string, string | undefined>;
    const [chosenStep, setChosenStep] = useCardDraft(draft('step'), 0);
    const step = visibleStep(chosenStep, questions.length);
    const [shownSteps, setShownSteps] = useCardDraft<number[]>(draft('shown-steps'), [0]);
    const next = nextStep(step, questions.length, shownSteps);
    const isStepped = questions.length > 1;
    const shouldFocusStep = useRef(false);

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

    const submit = () => {
        form.transform(() => ({
            answers: Object.fromEntries(
                questions.map((question) => {
                    return [question.id, { choices: answers[question.id].choices, other: answerNote(question.options, answers[question.id]) }];
                }),
            ),
            note,
        }));
        form.post(storeThreadAnswers.url(threadId), { preserveScroll: true });
    };

    const cancel = () => {
        setIsCancelling(true);
        form.transform(() => ({ cancel: true }));
        form.post(storeThreadAnswers.url(threadId), { preserveScroll: true, onFinish: () => setIsCancelling(false) });
    };

    const title = questions.length === 1 ? `${who} has a question before it can continue` : `${who} has ${questions.length} questions before it can continue`;

    return (
        <section id="card-question" aria-labelledby="questions-title" className="rounded-card border border-hair-strong bg-panel shadow-card" data-testid="questions-form">
            <div className="flex items-center justify-between gap-4 border-b border-hair px-6 py-4">
                <div>
                    {isLive ? (
                        <h2 id="questions-title" className="flex items-center gap-2 text-[14px] font-semibold" data-testid="questions-live">
                            <span aria-hidden className="size-2 flex-none rounded-full bg-warn" />
                            {who} is waiting for your answer · {questions.length} {questions.length === 1 ? 'question' : 'questions'}
                        </h2>
                    ) : (
                        <h2 id="questions-title" className="text-[15px] font-semibold">{title}</h2>
                    )}
                    <p className="text-[12px] text-muted">Pick an answer, write your own, or skip a question.</p>
                </div>
                <span className="whitespace-nowrap text-[12px] text-muted">{answeredCount} of {questions.length} answered</span>
            </div>

            {isStepped && (
                <nav aria-label="Questions" className="flex flex-wrap items-center gap-1.5 border-b border-hair px-6 py-3" data-testid="questions-stepper">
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
                                    'inline-flex min-h-8 cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12px] font-medium',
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

            {errors.answers && <p role="alert" className="border-b border-hair px-6 py-3 text-[12px] text-fail" data-testid="questions-error">{errors.answers}</p>}

            {questions.map((question, index) => (
                <fieldset key={question.id} hidden={index !== step} aria-labelledby={`question-${question.id}-label`} className="@container min-w-0 border-b border-hair px-6 py-5" data-testid={`question-${question.id}`}>
                    <div id={`question-${question.id}-label`} tabIndex={-1} className="mb-3 flex flex-col gap-1.5 rounded-control outline-none focus-visible:ring-2 focus-visible:ring-accent">
                        <span className="flex items-center gap-2">
                            <span className="rounded-chip bg-accent-soft px-1.5 py-0.5 text-[11px] font-semibold text-accent-text">{question.header}</span>
                            <span className="text-[11px] text-muted">Question {index + 1} of {questions.length}</span>
                        </span>
                        <span className="whitespace-pre-line text-[14px] font-semibold leading-snug">{question.question}</span>
                    </div>
                    <QuestionBody
                        question={question}
                        answer={answers[question.id]}
                        who={who}
                        error={errors[`answers.${question.id}`] ?? errors[`answers.${question.id}.other`]}
                        onChange={(answer) => updateAnswer(question, answer)}
                    />
                </fieldset>
            ))}

            {!isLive && <div className="flex flex-col gap-1.5 border-b border-hair px-6 py-5">
                <label htmlFor="questions-note" className="text-[13px] font-semibold">Anything else? <span className="font-normal text-muted">(optional)</span></label>
                <Textarea id="questions-note" rows={2} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} data-testid="questions-note" />
                {errors.note && <p role="alert" className="text-[12px] text-fail">{errors.note}</p>}
            </div>}

            <div className="flex flex-col gap-3 rounded-b-card bg-app px-6 py-3.5">
                <span className="text-[12px] text-muted">{footer}</span>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <Button variant="tertiary" onClick={cancel} pending={form.processing && isCancelling} disabled={form.processing} data-testid="questions-cancel">
                        Cancel questions
                    </Button>
                    <div className="ml-auto flex flex-wrap items-center justify-end gap-2">
                        {step > 0 && (
                            <Button variant="secondary" onClick={() => setStep(step - 1)} disabled={form.processing} data-testid="questions-back">
                                <ArrowLeft className="size-3.5" aria-hidden />
                                Back
                            </Button>
                        )}
                        {next !== null ? (
                            <Button variant="primary" onClick={() => setStep(next)} disabled={form.processing} data-testid="questions-next">
                                Next: {questions[next].header}
                                <ArrowRight className="size-3.5" aria-hidden />
                            </Button>
                        ) : (
                            // Send takes the place of Next, so the second click of a double click on Next must not send.
                            <Button variant="primary" onClick={(event) => event.detail < 2 && submit()} pending={form.processing && !isCancelling} disabled={answeredCount === 0 || form.processing} data-testid="questions-submit">
                                Send answers
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}
