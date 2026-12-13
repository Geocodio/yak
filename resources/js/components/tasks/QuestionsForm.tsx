import { useForm } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { ArrowLeft, ArrowRight, Check, Plus } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { store as storeThreadAnswers } from '@/routes/threads/clarification-answers';
import { Prose } from '@/components/Prose';
import { QuestionAttachment } from '@/components/tasks/questions/QuestionAttachment';
import { firstQuestionWithError, visibleStep } from '@/components/tasks/questions/steps';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import type { QuestionAttachmentData, QuestionData, QuestionOptionData } from '@/types/tasks';

type Answer = { choices: string[]; other: string | null; otherOpen: boolean; note: string; noteOpen: boolean };

export function QuestionsForm({ threadId, questions, who = 'Yak', footer = 'Your answers are sent as your next message.', isLive = false }: { threadId: string; questions: QuestionData[]; who?: string; footer?: string; isLive?: boolean }) {
    const form = useForm<{ answers: Record<string, { choices: string[]; other: string | null }>; note: string }>({ answers: {}, note: '' });
    // The questions are part of the key, so a new round never starts with the answers of the one before.
    const draft = (field: string) => cardDraftKey(threadId, 'question', `${questions.map((question) => `${question.id}=${question.question}`).join('|')}:${field}`);
    const [answers, setAnswers] = useCardDraft<Record<string, Answer>>(draft('answers'), Object.fromEntries(questions.map((question) => [question.id, { choices: [], other: null, otherOpen: false, note: '', noteOpen: false }])));
    const [note, setNote] = useCardDraft(draft('note'), '');
    const [pendingAction, setPendingAction] = useState<'decide' | 'cancel' | null>(null);
    const errors = form.errors as Record<string, string | undefined>;
    const [chosenStep, setChosenStep] = useCardDraft(draft('step'), 0);
    const step = visibleStep(chosenStep, questions.length);
    const isStepped = questions.length > 1;
    const shouldFocusStep = useRef(false);

    // Moving between questions takes keyboard focus along, so the next Tab starts inside the question shown.
    const setStep = (index: number) => {
        shouldFocusStep.current = true;
        setChosenStep(index);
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

    const isAnswered = (answer: Answer) => answer.choices.length > 0 || (answer.otherOpen && (answer.other ?? '').trim() !== '');
    const answeredCount = questions.filter((question) => isAnswered(answers[question.id])).length;

    const toggle = (question: QuestionData, label: string) => {
        const current = answers[question.id];
        const has = current.choices.includes(label);
        const choices = question.multiSelect ? (has ? current.choices.filter((choice) => choice !== label) : [...current.choices, label]) : has ? [] : [label];
        setAnswers({ ...answers, [question.id]: { ...current, choices, otherOpen: question.multiSelect ? current.otherOpen : false } });
    };

    const toggleOther = (question: QuestionData) => {
        const current = answers[question.id];
        const otherOpen = !current.otherOpen;
        setAnswers({ ...answers, [question.id]: { ...current, otherOpen, choices: question.multiSelect || !otherOpen ? current.choices : [] } });
    };

    const updateAnswer = (question: QuestionData, change: Partial<Answer>) => setAnswers({ ...answers, [question.id]: { ...answers[question.id], ...change } });

    // The note sits on the last picked option and travels with the selection; it only counts while an option is picked.
    const noteAnchor = (question: QuestionData): string | null => {
        const choices = answers[question.id].choices;

        return [...question.options].reverse().find((option) => choices.includes(option.label))?.label ?? null;
    };

    const otherText = (question: QuestionData): string | null => {
        const answer = answers[question.id];
        const parts = [answer.otherOpen ? answer.other : null, answer.noteOpen && noteAnchor(question) !== null ? answer.note : null].filter((part): part is string => part !== null && part.trim() !== '');

        return parts.length > 0 ? parts.join('\n\n') : null;
    };

    const submit = () => {
        form.transform(() => ({
            answers: Object.fromEntries(
                questions.map((question) => {
                    return [question.id, { choices: answers[question.id].choices, other: otherText(question) }];
                }),
            ),
            note,
        }));
        form.post(storeThreadAnswers.url(threadId), { preserveScroll: true });
    };

    // The turn waits for the answer: the person can hand the choice back instead of answering.
    const sendAction = (action: 'decide' | 'cancel') => {
        setPendingAction(action);
        form.transform(() => ({ [action]: true }));
        form.post(storeThreadAnswers.url(threadId), { preserveScroll: true, onFinish: () => setPendingAction(null) });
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
                    {question.context.length > 0 && <QuestionContext attachments={question.context} />}
                    <div className="grid grid-cols-1 gap-2 @min-[620px]:grid-cols-2">
                        {question.options.map((option) => {
                            const selected = answers[question.id].choices.includes(option.label);
                            const isCard = hasAttachment(option);
                            const answer = answers[question.id];

                            return (
                                <div
                                    key={option.label}
                                    className={cn(
                                        'flex min-w-0 flex-col rounded-control border',
                                        isCard ? 'gap-2.5 p-2' : 'col-span-full',
                                        selected ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel hover:border-accent',
                                    )}
                                    data-testid={isCard ? 'question-option-card' : undefined}
                                >
                                    <OptionRow label={option.label} description={option.description} selected={selected} multiSelect={question.multiSelect} onClick={() => toggle(question, option.label)} isCardHeader={isCard} />
                                    {isCard && option.attachments.map((attachment) => <QuestionAttachment key={attachment.id} attachment={attachment} size="option" />)}
                                    {isCard && option.previewHtml !== null && <Prose html={option.previewHtml} className="px-1 text-[12.5px]" />}
                                    {noteAnchor(question) === option.label && (
                                        <AnswerNote
                                            questionId={question.id}
                                            who={who}
                                            isOpen={answer.noteOpen}
                                            value={answer.note}
                                            className={isCard ? 'pl-[34px] pr-1.5 pb-1' : 'pl-10 pr-3 pb-2.5'}
                                            onOpen={() => updateAnswer(question, { noteOpen: true })}
                                            onChange={(note) => updateAnswer(question, { note })}
                                            onRemove={() => updateAnswer(question, { note: '', noteOpen: false })}
                                        />
                                    )}
                                </div>
                            );
                        })}
                        <div className={cn('col-span-full rounded-control border', answers[question.id].otherOpen ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel hover:border-accent')}>
                            <OptionRow label="Other" description="Write your own answer." selected={answers[question.id].otherOpen} multiSelect={question.multiSelect} onClick={() => toggleOther(question)} />
                        </div>
                        {answers[question.id].otherOpen && (
                            <label className="flex flex-col gap-1.5 text-[12px] text-muted">
                                Your answer
                                <Textarea
                                    rows={2}
                                    maxLength={2000}
                                    value={answers[question.id].other ?? ''}
                                    onChange={(event) => setAnswers({ ...answers, [question.id]: { ...answers[question.id], other: event.target.value } })}
                                    placeholder={`Tell ${who} what you want instead…`}
                                    data-testid={`question-${question.id}-other`}
                                />
                            </label>
                        )}
                        {(errors[`answers.${question.id}`] || errors[`answers.${question.id}.other`]) && (
                            <p role="alert" className="text-[12px] text-fail">{errors[`answers.${question.id}`] ?? errors[`answers.${question.id}.other`]}</p>
                        )}
                    </div>
                    {isStepped && index === step && (
                        <div className="mt-4 flex flex-wrap items-center justify-between gap-2">
                            {index > 0 ? (
                                <Button variant="secondary" onClick={() => setStep(index - 1)} data-testid="questions-back">
                                    <ArrowLeft className="size-3.5" aria-hidden />
                                    Back
                                </Button>
                            ) : <span />}
                            {index < questions.length - 1 && (
                                <Button variant="secondary" onClick={() => setStep(index + 1)} data-testid="questions-next">
                                    Next: {questions[index + 1].header}
                                    <ArrowRight className="size-3.5" aria-hidden />
                                </Button>
                            )}
                        </div>
                    )}
                </fieldset>
            ))}

            {!isLive && <div className="flex flex-col gap-1.5 border-b border-hair px-6 py-5">
                <label htmlFor="questions-note" className="text-[13px] font-semibold">Anything else? <span className="font-normal text-muted">(optional)</span></label>
                <Textarea id="questions-note" rows={2} maxLength={2000} value={note} onChange={(event) => setNote(event.target.value)} data-testid="questions-note" />
                {errors.note && <p role="alert" className="text-[12px] text-fail">{errors.note}</p>}
            </div>}

            <div className="flex flex-wrap items-center justify-between gap-4 rounded-b-card bg-app px-6 py-3.5">
                <span className="text-[12px] text-muted">{footer}</span>
                <div className="flex flex-wrap items-center gap-2">
                    <Button variant="tertiary" onClick={() => sendAction('cancel')} pending={form.processing && pendingAction === 'cancel'} disabled={form.processing} data-testid="questions-cancel">
                        Cancel questions
                    </Button>
                    {isLive && (
                        <Button variant="secondary" onClick={() => sendAction('decide')} pending={form.processing && pendingAction === 'decide'} disabled={form.processing} data-testid="questions-decide">
                            Let {who} decide
                        </Button>
                    )}
                    <Button variant="primary" onClick={submit} pending={form.processing && pendingAction === null} disabled={answeredCount === 0 || form.processing} data-testid="questions-submit">
                        Send answers
                    </Button>
                </div>
            </div>
        </section>
    );
}

const hasAttachment = (option: QuestionOptionData): boolean => option.attachments.length > 0 || option.previewHtml !== null;

/** What Yak attached to the whole question, open at rest so it reads before the options. */
function QuestionContext({ attachments }: { attachments: QuestionAttachmentData[] }) {
    const [isShown, setIsShown] = useState(true);

    return (
        <div className="mb-4 flex flex-col gap-2" data-testid="question-context">
            <div className="flex items-center justify-between gap-3">
                <span className="text-[11px] font-semibold uppercase tracking-[0.04em] text-muted">Context from Yak · {attachments.length}</span>
                <button type="button" onClick={() => setIsShown(!isShown)} aria-expanded={isShown} className="cursor-pointer text-[12px] text-muted hover:text-body" data-testid="question-context-toggle">
                    {isShown ? 'Hide context' : 'Show context'}
                </button>
            </div>
            {isShown && (
                <div className={cn('grid grid-cols-1 gap-3', attachments.length > 1 && '@min-[520px]:grid-cols-2')}>
                    {attachments.map((attachment) => <QuestionAttachment key={attachment.id} attachment={attachment} size="context" />)}
                </div>
            )}
        </div>
    );
}

function OptionRow({ label, description, selected, multiSelect, onClick, isCardHeader = false }: { label: string; description: string; selected: boolean; multiSelect: boolean; onClick: () => void; isCardHeader?: boolean }) {
    return (
        <button
            type="button"
            role={multiSelect ? 'checkbox' : 'radio'}
            aria-checked={selected}
            onClick={onClick}
            className={cn(
                'flex min-h-11 w-full cursor-pointer items-start gap-3 rounded-control text-left',
                isCardHeader ? 'px-1.5 py-1' : 'px-3 py-2.5',
            )}
        >
            <span
                aria-hidden
                className={cn(
                    'mt-0.5 flex size-4 flex-none items-center justify-center border',
                    multiSelect ? 'rounded-[4px]' : 'rounded-full',
                    selected ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong',
                )}
            >
                {selected && <Check className="size-3" strokeWidth={3} />}
            </span>
            <span className="flex flex-col gap-0.5">
                <span className="text-[13px] font-semibold">{label}</span>
                {description !== '' && <span className="text-[12px] leading-snug text-muted">{description}</span>}
            </span>
        </button>
    );
}

/** An optional note on a picked answer: a quiet link until the person opens it, then a text box inside the picked option. */
function AnswerNote({ questionId, who, isOpen, value, className, onOpen, onChange, onRemove }: { questionId: string; who: string; isOpen: boolean; value: string; className: string; onOpen: () => void; onChange: (note: string) => void; onRemove: () => void }) {
    if (!isOpen) {
        return (
            <div className={className}>
                <button type="button" onClick={onOpen} className="-ml-1.5 inline-flex min-h-8 cursor-pointer items-center gap-1.5 rounded-control px-1.5 text-[12px] font-medium text-accent-text hover:underline" data-testid={`question-${questionId}-add-note`}>
                    <Plus className="size-3.5" aria-hidden />
                    Add a note for {who}
                </button>
            </div>
        );
    }

    return (
        <div className={cn('flex flex-col gap-1.5', className)}>
            <label htmlFor={`question-${questionId}-note`} className="text-[12px] font-semibold text-body">
                Note for {who} <span className="font-normal text-muted">(optional)</span>
            </label>
            <Textarea
                id={`question-${questionId}-note`}
                rows={2}
                maxLength={2000}
                autoFocus
                value={value}
                onChange={(event) => onChange(event.target.value)}
                placeholder="Add context, a condition, or a tweak to this choice…"
                data-testid={`question-${questionId}-note`}
            />
            <div className="flex items-center justify-between gap-3">
                <span className="text-[12px] text-muted">Sent together with your answer.</span>
                <button type="button" onClick={onRemove} className="min-h-8 cursor-pointer px-1.5 text-[12px] text-muted underline hover:text-body" data-testid={`question-${questionId}-remove-note`}>
                    Remove note
                </button>
            </div>
        </div>
    );
}
