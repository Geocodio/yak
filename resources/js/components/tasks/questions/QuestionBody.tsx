import { Textarea, cn } from '@geocodio/console-ui';
import { Check, Plus } from 'lucide-react';
import { useState } from 'react';
import { Prose } from '@/components/Prose';
import type { QuestionAttachmentData, QuestionData, QuestionOptionData } from '@/types/tasks';
import { noteAnchor, toggleOption, toggleOther, type QuestionAnswer } from './answers';
import { QuestionAttachment } from './QuestionAttachment';

/** What a person reads and picks for one question: the attached context, the options, Other, and the note on a picked option. */
export function QuestionBody({ question, answer, who, error, onChange }: { question: Pick<QuestionData, 'id' | 'context' | 'options' | 'multiSelect'>; answer: QuestionAnswer; who: string; error?: string; onChange: (answer: QuestionAnswer) => void }) {
    const anchor = noteAnchor(question.options, answer);

    return (
        <>
            {question.context.length > 0 && <QuestionContext attachments={question.context} />}
            <div className="grid grid-cols-1 gap-2 @min-[620px]:grid-cols-2">
                {question.options.map((option) => {
                    const selected = answer.choices.includes(option.label);
                    const isCard = hasAttachment(option);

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
                            <OptionRow label={option.label} description={option.description} selected={selected} multiSelect={question.multiSelect} onClick={() => onChange(toggleOption(answer, option.label, question.multiSelect))} isCardHeader={isCard} />
                            {isCard && option.attachments.map((attachment) => <QuestionAttachment key={attachment.id} attachment={attachment} size="option" />)}
                            {isCard && option.previewHtml !== null && <Prose html={option.previewHtml} className="px-1 text-[12.5px]" />}
                            {anchor === option.label && (
                                <AnswerNote
                                    questionId={question.id}
                                    who={who}
                                    isOpen={answer.noteOpen}
                                    value={answer.note}
                                    className={isCard ? 'pl-[34px] pr-1.5 pb-1' : 'pl-10 pr-3 pb-2.5'}
                                    onOpen={() => onChange({ ...answer, noteOpen: true })}
                                    onChange={(note) => onChange({ ...answer, note })}
                                    onRemove={() => onChange({ ...answer, note: '', noteOpen: false })}
                                />
                            )}
                        </div>
                    );
                })}
                <div className={cn('col-span-full rounded-control border', answer.otherOpen ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel hover:border-accent')}>
                    <OptionRow label="Other" description="Write your own answer." selected={answer.otherOpen} multiSelect={question.multiSelect} onClick={() => onChange(toggleOther(answer, question.multiSelect))} />
                </div>
                {answer.otherOpen && (
                    <label className="flex flex-col gap-1.5 text-[12px] text-muted">
                        Your answer
                        <Textarea
                            rows={2}
                            maxLength={2000}
                            value={answer.other ?? ''}
                            onChange={(event) => onChange({ ...answer, other: event.target.value })}
                            placeholder={`Tell ${who} what you want instead…`}
                            data-testid={`question-${question.id}-other`}
                        />
                    </label>
                )}
                {error !== undefined && <p role="alert" className="text-[12px] text-fail">{error}</p>}
            </div>
        </>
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
