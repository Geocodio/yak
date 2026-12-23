import { router } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { Check } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Prose } from '@/components/Prose';
import { answerNote, answerOf, isAnswered, type QuestionAnswer } from '@/components/tasks/questions/answers';
import { QuestionBody } from '@/components/tasks/questions/QuestionBody';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import { recommendedAnswers } from '@/components/threads/reviews/reviewAddress';
import { csrfToken } from '@/lib/csrfToken';
import { draft as draftRoute, send as sendRoute } from '@/routes/threads/review-questions';
import type { SharedProps } from '@/types/shared';
import type { AddressQuestions, AddressStep } from '@/types/reviews';
import type { ThreadDiffSummary } from '@/types/thread-changes';
import { CodeExcerpt, ErrorLine, failureOptions } from './ReviewParts';
import { nextOpenStep, shownSteps } from './reviewTab';

/** How long typing pauses before the answer is kept as the person's draft. */
const DRAFT_DELAY_MS = 600;

type Props = {
    threadId: string;
    questions: AddressQuestions;
    stepId: string;
    onSelectStep: (stepId: string) => void;
    diff: ThreadDiffSummary | null;
    onOpenFile?: (path: string) => void;
    isWaking: boolean;
    /** On a narrow tab the code waits behind a button, so the options stay near the question. */
    isNarrow: boolean;
    meta: ReactNode;
};

/**
 * One question Yak asks about a review item, with the same form as the thread's own questions. Picks and notes are the
 * person's private draft, saved on the server as they go. Send sends this question alone and moves to the next open one.
 */
export function ReviewQuestion({ threadId, questions, stepId, onSelectStep, diff, onOpenFile, isWaking, isNarrow, meta }: Props) {
    const steps = shownSteps(questions);
    const step = steps.find((candidate) => candidate.id === stepId);
    const [local, setLocal] = useCardDraft<Record<string, QuestionAnswer>>(cardDraftKey(threadId, 'review-question', String(questions.id)), {});
    // An answer to a step that somebody sent or Yak withdrew is nobody's draft any more.
    useEffect(() => {
        const open = shownSteps(questions).filter((candidate) => !candidate.isSent).map((candidate) => candidate.id);
        setLocal((all) => Object.fromEntries(Object.entries(all).filter(([id]) => open.includes(id))));
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- `questions` is a new object on every render, its steps are not
    }, [questions.steps, setLocal]);
    const [pending, setPending] = useState<'one' | 'all' | null>(null);
    const [failure, setFailure] = useState<{ kind: 'save' | 'send'; title: string; text: string } | null>(null);
    // What the person saw first, so options Yak adds while they answer are marked new.
    const [seen] = useState(() => Object.fromEntries(questions.steps.map((entry) => [entry.id, entry.options.map((option) => option.label)])));
    const unsaved = useRef<{ timer: ReturnType<typeof setTimeout>; save: () => Promise<void> } | null>(null);
    // Draft saves go one after another, so Send never overtakes the pick or note before it.
    const saves = useRef<Promise<unknown>>(Promise.resolve());

    useEffect(
        () => () => {
            if (unsaved.current !== null) {
                clearTimeout(unsaved.current.timer);
                unsaved.current.save().catch(() => undefined);
            }
        },
        [],
    );

    if (step === undefined) {
        return null;
    }

    const isLocked = step.isSent || !questions.canAnswer;
    const answerFor = (target: AddressStep): QuestionAnswer => (target.isSent ? answerOf(target.answer) : (local[target.id] ?? answerOf(target.draft ?? target.answer)));
    const answer = answerFor(step);

    const save = (target: AddressStep, given: QuestionAnswer): Promise<void> => {
        const body = JSON.stringify({ step: target.id, choices: given.choices, other: answerNote(target.options, given) });
        const saved = saves.current.then(async () => {
            const response = await fetch(draftRoute.url([threadId, questions.id]), { method: 'PUT', credentials: 'same-origin', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken() }, body });

            if (!response.ok) {
                throw new Error('The draft was not saved.');
            }
        });
        saves.current = saved.catch(() => undefined);

        return saved.catch((error: unknown) => {
            setFailure({ kind: 'save', title: 'Not saved', text: 'The server could not keep your draft.' });

            throw error;
        });
    };
    const change = (given: QuestionAnswer) => {
        setLocal((all) => ({ ...all, [step.id]: given }));
        setFailure(null);
        if (unsaved.current !== null) {
            clearTimeout(unsaved.current.timer);
        }
        const saveNow = () => {
            unsaved.current = null;

            return save(step, given);
        };
        const isTyping = given.other !== answer.other || given.note !== answer.note;
        unsaved.current = { save: saveNow, timer: setTimeout(() => saveNow().catch(() => undefined), isTyping ? DRAFT_DELAY_MS : 0) };
    };
    const send = async (answers: Record<string, QuestionAnswer>) => {
        const ids = Object.keys(answers);
        setPending(ids.length > 1 ? 'all' : 'one');
        setFailure(null);
        if (unsaved.current !== null) {
            clearTimeout(unsaved.current.timer);
            unsaved.current = null;
        }

        try {
            await Promise.all(steps.filter((candidate) => ids.includes(candidate.id)).map((candidate) => save(candidate, answers[candidate.id])));
        } catch {
            setPending(null);

            return;
        }

        router.post(sendRoute.url([threadId, questions.id]), { version: questions.version, steps: ids }, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                const refusal = (page.props as Partial<SharedProps>).flash?.error ?? null;

                if (refusal !== null) {
                    setFailure({ kind: 'send', title: 'Not accepted', text: refusal });

                    return;
                }
                const next = nextOpenStep(steps.filter((candidate) => candidate.id === step.id || !ids.includes(candidate.id)), step.id);

                if (next !== null) {
                    onSelectStep(next.id);
                }
            },
            onFinish: () => setPending(null),
            ...failureOptions((reason) => setFailure({ kind: 'send', ...reason })),
        });
    };

    const recommendations = recommendedAnswers(steps);
    const recommended = step.options.find((option) => option.recommended);
    const seenLabels: string[] | undefined = seen[step.id];
    const header = step.label.split(' · ').pop() ?? step.label;

    return (
        <>
            <div className="@container px-5 pt-4 pb-5" data-testid={`review-question-${step.id}`} data-sent={step.isSent}>
                {meta}
                {steps.length > 1 && (
                    <nav aria-label="Questions" className="mt-2.5 flex gap-1.5 overflow-x-auto [scrollbar-width:none]" data-testid="review-question-steps">
                        {steps.map((candidate, index) => (
                            <button
                                key={candidate.id}
                                type="button"
                                onClick={() => onSelectStep(candidate.id)}
                                aria-current={candidate === step ? 'step' : undefined}
                                className={cn('inline-flex min-h-8 cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12px] font-medium whitespace-nowrap max-sm:min-h-11', candidate === step ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong bg-panel text-body hover:border-accent')}
                                data-testid={`review-question-step-${candidate.id}`}
                            >
                                {candidate.isSent ? <Check className="size-3.5" strokeWidth={2.5} aria-label="Sent" /> : <span className="tabular-nums">{index + 1}</span>}
                                {candidate.label.split(' · ').pop()}
                            </button>
                        ))}
                    </nav>
                )}
                <fieldset aria-labelledby={`review-question-${step.id}-label`} className="min-w-0">
                    <div id={`review-question-${step.id}-label`} tabIndex={-1} className="mt-2.5 mb-3 flex flex-col gap-1.5 rounded-control outline-none focus-visible:ring-2 focus-visible:ring-accent" data-testid="review-question-label">
                        <span className="flex items-center gap-2">
                            <span className="rounded-chip bg-accent-soft px-1.5 py-0.5 text-[11px] font-semibold text-accent-text">{header}</span>
                            <span className="text-[11px] text-muted">Question {steps.indexOf(step) + 1} of {steps.length}</span>
                        </span>
                        <span className="text-[15px] leading-[22px] font-semibold whitespace-pre-line text-body">{step.question}</span>
                    </div>
                    {(step.found !== null || step.finding !== null) && (
                        <div className="mb-3 text-[13px] leading-5 text-body" data-testid="review-question-found">
                            {step.found ?? <Prose html={step.finding?.bodyHtml ?? ''} className="text-[13px]" />}
                        </div>
                    )}
                    {step.why !== null && <p className="m-0 mb-3 text-[13px] leading-5 text-body">{step.why}</p>}
                    {step.finding !== null && <Code key={`code-${step.id}`} isNarrow={isNarrow}><CodeExcerpt threadId={threadId} diff={diff} repo={step.finding.pullRequest.repo} file={step.finding.file} line={step.finding.line} testId="review-question-code" onOpenFile={onOpenFile === undefined ? undefined : () => onOpenFile(step.finding?.file ?? '')} isWaking={isWaking} /></Code>}
                    <QuestionBody
                        key={`answer-${step.id}`}
                        question={{ id: step.id, context: step.context, multiSelect: step.multiSelect, options: step.options.map((option) => ({ ...option, description: [option.example, option.description].filter((part) => part !== '').join('\n') })) }}
                        answer={answer}
                        who="Yak"
                        onChange={change}
                        isLocked={isLocked}
                        recommended={recommended === undefined ? undefined : { label: recommended.label, reason: step.recommendation }}
                        newLabels={seenLabels === undefined ? [] : step.options.map((option) => option.label).filter((label) => !seenLabels.includes(label))}
                    />
                </fieldset>
                {failure !== null && (
                    <ErrorLine testId="review-question-error" actions={failure.kind === 'save' ? <Button variant="secondary" onClick={() => change(answer)} data-testid="review-question-retry">Retry</Button> : undefined}>
                        {failure.text} <span className="text-muted">Your answer is kept.</span>
                    </ErrorLine>
                )}
            </div>
            {(step.isSent || questions.canAnswer) && (
                <div className="sticky bottom-0 z-1 mt-auto flex min-h-14 flex-wrap items-center justify-end gap-2 border-t border-hair bg-app px-5 py-3" data-testid="review-question-footer">
                    {step.isSent ? (
                        <span className="mr-auto inline-flex items-center gap-2 text-[13px] text-body" role="status" data-testid="review-question-sent">
                            <Check size={14} aria-hidden className="text-ok" />
                            Sent{step.answer === null ? '' : ` by ${step.answer.byName}`}
                        </span>
                    ) : (
                        <>
                            {recommendations.count > 1 && (
                                <Button variant="secondary" pending={pending === 'all'} disabled={pending !== null} onClick={(event) => event.detail < 2 && void send(Object.fromEntries(Object.entries(recommendations.answers).map(([id, stored]) => [id, answerOf(stored)])))} className="max-sm:h-11" data-testid="review-use-recommendations">
                                    Use all recommendations
                                </Button>
                            )}
                            <Button variant="primary" pending={pending === 'one'} disabled={!isAnswered(answer) || pending !== null} onClick={(event) => event.detail < 2 && void send({ [step.id]: answer })} className="max-sm:h-11" data-testid="review-send-answer">
                                Send answer
                            </Button>
                        </>
                    )}
                </div>
            )}
        </>
    );
}

/** The code a question is about: shown at once where there is room, behind a button on a narrow tab. */
function Code({ isNarrow, children }: { isNarrow: boolean; children: ReactNode }) {
    const [isOpened, setIsOpened] = useState(false);

    return isOpened || !isNarrow ? (
        <div className="mb-4">{children}</div>
    ) : (
        <button type="button" onClick={() => setIsOpened(true)} className="mb-2 min-h-8 cursor-pointer text-[12.5px] text-accent-text hover:underline" data-testid="review-question-show-code">
            Show code
        </button>
    );
}
