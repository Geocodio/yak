import { router, usePage } from '@inertiajs/react';
import { Button, Textarea, cn } from '@geocodio/console-ui';
import { ArrowRight, Check, FileText, Sparkles } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Prose } from '@/components/Prose';
import { recommendedAnswers } from '@/components/threads/reviews/reviewAddress';
import { answer as answerRoute, send as sendRoute } from '@/routes/threads/review-questions';
import type { AddressQuestions, AddressStep } from '@/types/reviews';
import type { ThreadDiffSummary } from '@/types/thread-changes';
import { CodeExcerpt } from './ReviewParts';

type Answers = Record<string, { choices: string[]; other: string | null }>;

/** The steps still asked, in the card's order. */
export function pendingSteps(questions: AddressQuestions | null | undefined): AddressStep[] {
    return (questions?.steps ?? []).filter((step) => step.removedReason === null);
}

function shortFile(path: string): string {
    return path.split('/').pop() ?? path;
}

/**
 * A decision Yak asks about a review item, readable without the review: what Yak found, why it matters, where in the code,
 * what each option would do, and Yak's recommendation with its reason. Under the options a note can add information, ask
 * a question or propose another way; it is sent with the answer, with or without a picked option. The card lives on the
 * server, so the bar and the Review tab show the same picks: each pick and note is saved at once.
 *
 * In the bar it steps through every open decision; in the tab it shows the one the queue selected.
 */
export function DecisionCard({ threadId, questions, where, onlyStepId = null, onSelectStep, diff = null, onOpenFile }: { threadId: string; questions: AddressQuestions; where: 'bar' | 'tab'; onlyStepId?: string | null; /** In the tab, Next moves the queue's selection. */ onSelectStep?: (stepId: string) => void; diff?: ThreadDiffSummary | null; onOpenFile?: (path: string) => void }) {
    const errors = (usePage().props.errors ?? {}) as Record<string, string | undefined>;
    const pending = pendingSteps(questions);
    const [chosenId, setChosenId] = useState<string | null>(null);
    const step = pending.find((candidate) => candidate.id === (onlyStepId ?? chosenId)) ?? pending.find((candidate) => candidate.answer === null) ?? pending[0];
    const [notes, setNotes] = useState<Record<string, string>>({});
    const [isCodeOpen, setIsCodeOpen] = useState(where === 'tab');
    const [isSending, setIsSending] = useState(false);
    const canAnswer = questions.canAnswer;

    useEffect(() => setIsCodeOpen(where === 'tab'), [step?.id, where]);

    if (step === undefined) {
        return null;
    }

    const noteOf = (target: AddressStep) => notes[target.id] ?? target.answer?.other ?? '';
    const save = (answers: Answers, onSuccess?: () => void) => router.post(answerRoute.url([threadId, questions.id]), { answers }, { preserveScroll: true, preserveState: true, onSuccess: () => onSuccess?.() });
    const pick = (label: string) => {
        const choices = step.answer?.choices ?? [];
        const has = choices.includes(label);
        const next = step.multiSelect ? (has ? choices.filter((choice) => choice !== label) : [...choices, label]) : has ? [] : [label];
        save({ [step.id]: { choices: next, other: noteOf(step).trim() === '' ? null : noteOf(step) } });
    };
    const saveNote = (then?: () => void) => {
        const note = notes[step.id];

        if (note === undefined || note === (step.answer?.other ?? '')) {
            then?.();

            return;
        }
        save({ [step.id]: { choices: step.answer?.choices ?? [], other: note.trim() === '' ? null : note } }, then);
    };
    const isAnswered = (target: AddressStep) => target.answer !== null || noteOf(target).trim() !== '';
    const index = pending.indexOf(step);
    const next = pending.slice(index + 1).find((candidate) => !isAnswered(candidate)) ?? pending.slice(0, index).find((candidate) => !isAnswered(candidate));
    const answeredCount = pending.filter(isAnswered).length;
    const recommendations = recommendedAnswers(pending);
    const recommended = step.options.find((option) => option.recommended);
    const send = () => {
        setIsSending(true);
        saveNote(() => router.post(sendRoute.url([threadId, questions.id]), { version: questions.version }, { preserveScroll: true, onFinish: () => setIsSending(false) }));
    };

    return (
        <div className="@container" data-testid={`${where}-decision-card`} data-step={step.id}>
            {where === 'bar' && pending.length > 1 && (
                <nav aria-label="Decisions" className="flex flex-wrap gap-1.5 px-3.5 pt-2.5" data-testid="bar-decision-steps">
                    {pending.map((candidate, position) => (
                        <button
                            key={candidate.id}
                            type="button"
                            onClick={() => setChosenId(candidate.id)}
                            aria-current={candidate === step ? 'step' : undefined}
                            className={cn('inline-flex h-[26px] cursor-pointer items-center gap-1.5 rounded-pill border px-2.5 text-[12px] whitespace-nowrap', candidate === step ? 'border-transparent bg-body text-app' : isAnswered(candidate) ? 'border-hair-strong bg-panel text-ok' : 'border-hair-strong bg-panel text-muted hover:text-body')}
                            data-testid={`bar-decision-step-${candidate.id}`}
                        >
                            {isAnswered(candidate) && candidate !== step ? <Check size={12} aria-label="Answered" /> : <span className="tnum">{position + 1}</span>}
                            {candidate.label}
                            {candidate.isNew && <span className="rounded-chip bg-info-soft px-1 text-[10.5px] text-info">New</span>}
                        </button>
                    ))}
                </nav>
            )}
            <fieldset className="min-w-0 px-3.5 pt-3 pb-1" data-testid={`${where}-decision-${step.id}`}>
                <legend className="contents">
                    <span className="mb-1 flex items-center gap-2 text-[12px] text-muted">
                        <span className="font-semibold text-accent-text">{step.label}</span>
                        <span>{where === 'tab' ? (step.finding?.source === 'deep' ? 'Asked by deep review' : 'Asked by Yak') : `Decision ${index + 1} of ${pending.length}`}</span>
                    </span>
                    <span className="mb-2.5 block text-[14.5px] leading-[1.45] font-semibold text-body" data-testid={`${where}-decision-question`}>{step.question}</span>
                </legend>
                {(step.found !== null || step.finding !== null || step.why !== null) && (
                    <div className="flex flex-col gap-2.5" data-testid={`${where}-decision-context`}>
                        {step.found !== null ? (
                            <Fact label="What Yak found">{step.found}</Fact>
                        ) : (
                            step.finding !== null && (
                                <Fact label="What Yak found">
                                    <Prose html={step.finding.bodyHtml} className="text-[13px]" />
                                </Fact>
                            )
                        )}
                        {step.why !== null && <Fact label="Why it matters">{step.why}</Fact>}
                    </div>
                )}
                {step.finding !== null && (
                    <>
                        <div className="mt-2.5 flex items-center gap-2 text-[12px] text-muted">
                            <FileText size={12} aria-hidden />
                            <span className="font-mono">
                                {shortFile(step.finding.file)}:{step.finding.line}
                            </span>
                            <button type="button" aria-expanded={isCodeOpen} onClick={() => setIsCodeOpen((open) => !open)} className="cursor-pointer text-accent-text hover:underline" data-testid={`${where}-decision-code-toggle`}>
                                {isCodeOpen ? 'Hide code' : 'Show code'}
                            </button>
                        </div>
                        {isCodeOpen && <CodeExcerpt threadId={threadId} diff={diff} repo={step.finding.pullRequest.repo} file={step.finding.file} line={step.finding.line} testId={`${where}-decision-code`} onOpenFile={onOpenFile === undefined ? undefined : () => onOpenFile(step.finding?.file ?? '')} />}
                    </>
                )}
                <p className="mt-3.5 mb-1.5 text-[12px] font-semibold text-body">Your options</p>
                <div role={step.multiSelect ? 'group' : 'radiogroup'} aria-label={step.question} className="grid gap-2 @min-[560px]:grid-cols-2">
                    {step.options.map((option, position) => {
                        const isPicked = step.answer?.choices.includes(option.label) === true;

                        return (
                            <button
                                key={option.label}
                                type="button"
                                role={step.multiSelect ? 'checkbox' : 'radio'}
                                aria-checked={isPicked}
                                disabled={!canAnswer}
                                onClick={() => pick(option.label)}
                                className={cn('flex w-full cursor-pointer items-start gap-2.5 rounded-control border px-3 py-2.5 text-left disabled:cursor-default', isPicked ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel enabled:hover:border-accent')}
                                data-testid={`${where}-option-${step.id}-${position}`}
                            >
                                <span aria-hidden className={cn('mt-px grid size-4 shrink-0 place-items-center border-[1.5px]', step.multiSelect ? 'rounded-[4px]' : 'rounded-pill', isPicked ? 'border-accent bg-accent text-accent-ink' : 'border-hair-strong bg-panel')}>
                                    {isPicked && (step.multiSelect ? <Check size={10} strokeWidth={3} /> : <span className="size-1.5 rounded-pill bg-accent-ink" />)}
                                </span>
                                <span className="min-w-0">
                                    <span className="text-[13px] font-semibold text-body">{option.label}</span>
                                    {option.recommended && <span className="ml-1.5 inline-flex h-[18px] items-center rounded-[5px] bg-ok-soft px-1.5 align-[1px] text-[10.5px] font-semibold text-ok">Recommended</span>}
                                    {option.example !== '' && <span className="mt-0.5 block font-mono text-[11.5px] text-body">{option.example}</span>}
                                    {option.description !== '' && <span className="mt-0.5 block text-[12px] leading-[1.45] text-muted">{option.description}</span>}
                                </span>
                            </button>
                        );
                    })}
                </div>
                {recommended !== undefined && (
                    <p className="mt-2.5 flex items-start gap-2 text-[12.5px] leading-[18px] text-body" data-testid={`${where}-decision-recommendation`}>
                        <Sparkles size={12} aria-hidden className="mt-[3px] shrink-0 text-muted" />
                        <span>
                            <strong className="font-semibold">Yak recommends “{recommended.label}”.</strong>
                            {step.recommendation !== null && ` ${step.recommendation}`}
                        </span>
                    </p>
                )}
                <Textarea
                    rows={2}
                    maxLength={2000}
                    className="mt-3"
                    aria-label="Add information, ask a question or suggest another way"
                    placeholder="Add information, ask a question or suggest another way"
                    disabled={!canAnswer}
                    value={noteOf(step)}
                    onChange={(event) => setNotes({ ...notes, [step.id]: event.target.value })}
                    onBlur={() => saveNote()}
                    data-testid={`${where}-decision-note`}
                />
                {step.answer !== null && <p className="mt-1.5 mb-0 text-[12px] text-muted" data-testid={`${where}-decision-answered`}>Answered by {step.answer.byName}</p>}
            </fieldset>
            {errors.answers && <p role="alert" className="m-0 px-3.5 text-[12px] text-fail" data-testid={`${where}-decision-error`}>{errors.answers}</p>}
            {canAnswer && (
                <div className="flex flex-wrap items-center justify-end gap-2 px-3.5 pt-2.5 pb-3">
                    {recommendations.count > 1 && (
                        <Button variant="secondary" onClick={() => save(recommendations.answers)} data-testid={`${where}-take-all`}>
                            Take all recommendations
                        </Button>
                    )}
                    {next !== undefined ? (
                        <Button variant="primary" disabled={!isAnswered(step)} onClick={() => saveNote(() => (onSelectStep === undefined ? setChosenId(next.id) : onSelectStep(next.id)))} data-testid={`${where}-next-decision`}>
                            Next: {next.label}
                            <ArrowRight size={12} aria-hidden />
                        </Button>
                    ) : (
                        <Button variant="primary" disabled={answeredCount === 0} pending={isSending} onClick={send} data-testid={`${where}-send-answers`}>
                            {pending.length === 1 ? 'Send answer' : `Send ${answeredCount} ${answeredCount === 1 ? 'answer' : 'answers'}`}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

function Fact({ label, children }: { label: string; children: React.ReactNode }) {
    return (
        <div>
            <div className="text-[12px] font-semibold text-body">{label}</div>
            <div className="text-[13px] leading-5 text-body">{children}</div>
        </div>
    );
}
