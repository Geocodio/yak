import { router, usePage } from '@inertiajs/react';
import { Badge, Button, Textarea, cn } from '@geocodio/console-ui';
import { ArrowLeft, ArrowRight, Check, Lightbulb } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Prose } from '@/components/Prose';
import { SEVERITY_DOT, severityLabel } from '@/components/threads/reviews/reviewWords';
import { answer as answerRoute, send as sendRoute } from '@/routes/threads/review-questions';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import type { AddressFinding, AddressQuestions, AddressStep } from '@/types/reviews';
import { recommendedAnswers } from './reviewAddress';

/** What the review question is about: the finding, its place in the code and its proof. */
function FindingContext({ finding }: { finding: AddressFinding }) {
    const actions = useReviewCodeActions();
    const place = `${finding.file}:${finding.line}`;

    return (
        <div className="mb-3 rounded-control border border-hair bg-app px-3 py-2.5" data-testid={`review-question-finding-${finding.id}`}>
            <div className="flex flex-wrap items-center gap-2 text-[12px] text-muted">
                <span aria-hidden className={cn('size-1.5 shrink-0 rounded-pill', finding.isQuestion ? 'border border-faint' : SEVERITY_DOT[finding.severity])} />
                <span className="font-medium text-body">{severityLabel(finding)}</span>
                <span>· {finding.source === 'deep' ? 'Deep review' : 'Yak'}</span>
                {actions === null ? (
                    <span className="font-mono">{place}</span>
                ) : (
                    <button type="button" onClick={() => actions.openFinding(finding.pullRequest, finding.id)} className="cursor-pointer font-mono hover:text-accent-text hover:underline" data-testid={`review-question-finding-open-${finding.id}`}>
                        {place}
                    </button>
                )}
                {finding.proof !== null && (
                    <span className="inline-flex items-center gap-1">
                        <Check size={11} aria-hidden />
                        {finding.proof}
                    </span>
                )}
            </div>
            <Prose html={finding.bodyHtml} className="mt-1.5 text-[12.5px]" />
        </div>
    );
}

/**
 * The review question card: kept on the server, so everyone who can drive the thread answers the same card, and Yak
 * keeps working while it waits. Each pick is saved at once; Send appears once every current step has been seen.
 */
export function ReviewQuestionsCard({ threadId, questions }: { threadId: string; questions: AddressQuestions }) {
    const errors = (usePage().props.errors ?? {}) as Record<string, string | undefined>;
    const current = questions.steps.filter((step) => step.removedReason === null);
    const [chosen, setChosen] = useState(0);
    const step = questions.steps[Math.min(chosen, questions.steps.length - 1)];
    const [seen, setSeen] = useState<string[]>([]);
    const [others, setOthers] = useState<Record<string, string>>({});
    const [isSending, setIsSending] = useState(false);
    const canAnswer = questions.canAnswer;

    // A new version can bring new steps: they must be seen again before Send shows.
    useEffect(() => setSeen([]), [questions.version]);
    useEffect(() => {
        if (step !== undefined && !seen.includes(step.id)) {
            setSeen((ids) => [...ids, step.id]);
        }
    }, [step, seen]);

    if (step === undefined) {
        return null;
    }

    const save = (answers: Record<string, { choices: string[]; other: string | null }>) => router.post(answerRoute.url([threadId, questions.id]), { answers }, { preserveScroll: true });
    const pick = (target: AddressStep, label: string) => {
        const choices = target.answer?.choices ?? [];
        const has = choices.includes(label);
        const next = target.multiSelect ? (has ? choices.filter((choice) => choice !== label) : [...choices, label]) : has ? [] : [label];
        save({ [target.id]: { choices: next, other: target.answer?.other ?? null } });
    };
    const recommendations = recommendedAnswers(questions.steps);
    const hasSeenAll = current.every((candidate) => seen.includes(candidate.id));
    const answered = current.filter((candidate) => candidate.answer !== null).length;
    const index = questions.steps.indexOf(step);

    return (
        <section id="card-review-questions" aria-labelledby="review-questions-title" className="rounded-card border border-hair-strong bg-panel shadow-card" data-testid="review-questions" data-version={questions.version}>
            <div className="flex items-center justify-between gap-4 border-b border-hair px-6 py-4">
                <div>
                    <h2 id="review-questions-title" className="flex items-center gap-2 text-[14px] font-semibold">
                        <span aria-hidden className="size-2 flex-none rounded-full bg-warn" />
                        Yak has {current.length} review {current.length === 1 ? 'question' : 'questions'}
                    </h2>
                    <p className="text-[12px] text-muted">Yak keeps fixing the clear items while you answer. Anyone who works on this thread can answer.</p>
                </div>
                <span className="whitespace-nowrap text-[12px] text-muted">{answered} of {current.length} answered</span>
            </div>

            {questions.steps.length > 1 && (
                <nav aria-label="Review questions" className="flex flex-wrap items-center gap-1.5 border-b border-hair px-6 py-3" data-testid="review-questions-stepper">
                    {questions.steps.map((candidate, position) => (
                        <button
                            key={candidate.id}
                            type="button"
                            onClick={() => setChosen(position)}
                            aria-current={candidate === step ? 'step' : undefined}
                            className={cn(
                                'inline-flex min-h-8 cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12px] font-medium',
                                candidate === step ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong bg-panel text-body hover:border-accent',
                                candidate.removedReason !== null && 'line-through opacity-60',
                            )}
                            data-testid={`review-questions-step-${candidate.id}`}
                        >
                            {candidate.answer !== null ? <Check className="size-3.5" strokeWidth={2.5} aria-label="Answered" /> : <span className="tnum opacity-70">{position + 1}</span>}
                            {candidate.label}
                            {candidate.isNew && candidate.removedReason === null && <span className="rounded-chip bg-info-soft px-1 text-[10.5px] text-info">New</span>}
                        </button>
                    ))}
                </nav>
            )}

            {errors.answers && <p role="alert" className="border-b border-hair px-6 py-3 text-[12px] text-fail" data-testid="review-questions-error">{errors.answers}</p>}

            <fieldset className="@container min-w-0 border-b border-hair px-6 py-5" disabled={!canAnswer || step.removedReason !== null} data-testid={`review-question-${step.id}`}>
                <legend className="mb-3 flex w-full flex-col gap-1.5">
                    <span className="flex items-center gap-2">
                        <span className="rounded-chip bg-accent-soft px-1.5 py-0.5 text-[11px] font-semibold text-accent-text">{step.label}</span>
                        {step.isNew && step.removedReason === null && <Badge tone="info" data-testid={`review-question-new-${step.id}`}>New</Badge>}
                        <span className="text-[11px] text-muted">Question {index + 1} of {questions.steps.length}</span>
                    </span>
                    <span className={cn('whitespace-pre-line text-[14px] font-semibold leading-snug', step.removedReason !== null && 'text-muted line-through')}>{step.question}</span>
                </legend>
                {step.removedReason !== null && (
                    <p className="mb-3 rounded-control bg-panel-2 px-3 py-2 text-[12.5px] text-muted" data-testid={`review-question-removed-${step.id}`}>
                        No longer asked: {step.removedReason}
                    </p>
                )}
                {step.finding !== null && <FindingContext finding={step.finding} />}
                {step.why !== null && (
                    <div className="mb-3 flex gap-2 rounded-control border border-hair bg-info-soft px-3 py-2 text-[12.5px] text-body" data-testid={`review-question-why-${step.id}`}>
                        <Lightbulb size={14} aria-hidden className="mt-0.5 shrink-0 text-info" />
                        <span><strong className="font-semibold">Why Yak asks:</strong> {step.why}</span>
                    </div>
                )}
                <div className="grid grid-cols-1 gap-2">
                    {step.options.map((option) => {
                        const isPicked = step.answer?.choices.includes(option.label) === true;

                        return (
                            <button
                                key={option.label}
                                type="button"
                                role={step.multiSelect ? 'checkbox' : 'radio'}
                                aria-checked={isPicked}
                                onClick={() => pick(step, option.label)}
                                className={cn('flex min-h-11 w-full cursor-pointer items-start gap-3 rounded-control border px-3 py-2.5 text-left disabled:cursor-default', isPicked ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel enabled:hover:border-accent')}
                                data-testid={`review-question-option-${step.id}-${option.label}`}
                            >
                                <span aria-hidden className={cn('mt-0.5 flex size-4 flex-none items-center justify-center border', step.multiSelect ? 'rounded-[4px]' : 'rounded-full', isPicked ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong')}>
                                    {isPicked && <Check className="size-3" strokeWidth={3} />}
                                </span>
                                <span className="flex min-w-0 flex-1 flex-col gap-0.5">
                                    <span className="flex flex-wrap items-center gap-2 text-[13px] font-semibold">
                                        {option.label}
                                        {option.recommended && <Badge tone="ok">Recommended</Badge>}
                                    </span>
                                    {option.description !== '' && <span className="text-[12px] leading-snug text-muted">{option.description}</span>}
                                </span>
                            </button>
                        );
                    })}
                    {canAnswer && step.removedReason === null && (
                        <label className="flex flex-col gap-1.5 text-[12px] text-muted">
                            Or write your own answer
                            <Textarea
                                rows={2}
                                maxLength={2000}
                                value={others[step.id] ?? step.answer?.other ?? ''}
                                onChange={(event) => setOthers({ ...others, [step.id]: event.target.value })}
                                onBlur={() => others[step.id] !== undefined && others[step.id] !== (step.answer?.other ?? '') && save({ [step.id]: { choices: step.answer?.choices ?? [], other: others[step.id] } })}
                                data-testid={`review-question-other-${step.id}`}
                            />
                        </label>
                    )}
                </div>
                {step.answer !== null && (
                    <p className="mt-2 text-[12px] text-muted" data-testid={`review-question-answered-${step.id}`}>
                        Answered by {step.answer.byName}
                    </p>
                )}
            </fieldset>

            <div className="flex flex-col gap-3 rounded-b-card bg-app px-6 py-3.5">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    {canAnswer && recommendations.count > 0 ? (
                        <Button variant="tertiary" onClick={() => save(recommendations.answers)} data-testid="review-questions-take-all">
                            Take all {recommendations.count} {recommendations.count === 1 ? 'recommendation' : 'recommendations'}
                        </Button>
                    ) : (
                        <span />
                    )}
                    <div className="ml-auto flex flex-wrap items-center justify-end gap-2">
                        {index > 0 && (
                            <Button variant="secondary" onClick={() => setChosen(index - 1)} data-testid="review-questions-back">
                                <ArrowLeft className="size-3.5" aria-hidden />
                                Back
                            </Button>
                        )}
                        {index < questions.steps.length - 1 && (
                            <Button variant={hasSeenAll ? 'secondary' : 'primary'} onClick={() => setChosen(index + 1)} data-testid="review-questions-next">
                                Next
                                <ArrowRight className="size-3.5" aria-hidden />
                            </Button>
                        )}
                        {canAnswer && hasSeenAll && (
                            <Button
                                variant="primary"
                                pending={isSending}
                                onClick={() => {
                                    setIsSending(true);
                                    router.post(sendRoute.url([threadId, questions.id]), { version: questions.version }, { preserveScroll: true, onFinish: () => setIsSending(false) });
                                }}
                                data-testid="review-questions-send"
                            >
                                Send answers
                            </Button>
                        )}
                    </div>
                </div>
            </div>
        </section>
    );
}
