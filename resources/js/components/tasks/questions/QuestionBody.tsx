import { Textarea, cn } from '@geocodio/console-ui';
import { Check, Plus } from 'lucide-react';
import { useRef, useState } from 'react';
import { Fold } from '@/components/Fold';
import { Prose } from '@/components/Prose';
import type { QuestionAttachmentData, QuestionData, QuestionOptionData } from '@/types/tasks';
import { noteAnchor, optionName, toggleOption, toggleOther, type QuestionAnswer } from './answers';
import { OptionViewer } from './OptionViewer';
import { QuestionAttachment } from './QuestionAttachment';
import { QuestionPictures } from './QuestionPictures';

type QuestionBodyProps = {
    question: Pick<QuestionData, 'id' | 'context' | 'options' | 'multiSelect'> & { question?: string };
    answer: QuestionAnswer;
    who: string;
    error?: string;
    onChange: (answer: QuestionAnswer) => void;
    /** The option Yak recommends, with its reason. */
    recommended?: { label: string; reason: string | null };
    /** Options added after the person first saw the question. */
    newLabels?: string[];
    /** A sent answer: shown as it was given, and nothing can change. */
    isLocked?: boolean;
    /** Whether the person can also write: Other, and a note on the picked option. */
    canWrite?: boolean;
    /** In the question card: rows stand close together on a desktop screen, and an option's picture is scaled to show whole. */
    isCompact?: boolean;
};

/** What a person reads and picks for one question: the attached context, the options, Other, and the note on a picked option. */
export function QuestionBody({ question, answer, who, error, onChange, recommended, newLabels = [], isLocked = false, canWrite = true, isCompact = false }: QuestionBodyProps) {
    const anchor = canWrite ? noteAnchor(question.options, answer) : null;
    const [openPicture, setOpenPicture] = useState<string | null>(null);
    const grid = useRef<HTMLDivElement>(null);
    const cards = question.options.filter(hasAttachment).length;
    const border = (selected: boolean) => (selected ? 'border-accent bg-accent-soft' : cn('border-hair-strong bg-panel', !isLocked && 'hover:border-accent'));

    return (
        <>
            {question.context.length > 0 && <QuestionContext attachments={question.context} />}
            <div ref={grid} className={cn('grid grid-cols-1 gap-2 @min-[620px]:grid-cols-2', isCompact && 'short:lg:gap-1.5', cards === 3 && '@min-[780px]:grid-cols-3', cards === 4 && '@min-[900px]:grid-cols-4')}>
                {question.options.map((option) => {
                    const selected = answer.choices.includes(option.label);
                    const isCard = hasAttachment(option);

                    return (
                        <div
                            key={option.label}
                            className={cn(
                                'flex min-w-0 flex-col rounded-control border',
                                isCard ? 'gap-2.5 p-2' : 'col-span-full',
                                border(selected),
                            )}
                            data-testid={isCard ? 'question-option-card' : undefined}
                        >
                            <OptionRow label={option.label} description={option.description} selected={selected} multiSelect={question.multiSelect} onClick={() => onChange(toggleOption(answer, option.label, question.multiSelect))} isCardHeader={isCard} isCompact={isCompact} isLocked={isLocked} isNew={newLabels.includes(option.label)} recommended={recommended?.label === option.label ? recommended : undefined} />
                            {isCompact && option.attachments.length > 0 && <QuestionPictures attachments={option.attachments} className="h-[clamp(200px,32dvh,320px)] flex-none short:h-[200px]" testId="question-option-pictures" onOpen={(attachment) => setOpenPicture(attachment.id)} />}
                            {!isCompact && option.attachments.map((attachment) => <QuestionAttachment key={attachment.id} attachment={attachment} size="option" />)}
                            {isCard && option.previewHtml !== null && <Prose html={option.previewHtml} className="px-1 text-[12.5px]" />}
                            {anchor === option.label && isLocked && answer.note !== '' && <p className={cn('text-[12.5px] whitespace-pre-line text-body', isCard ? 'pb-1' : 'px-3 pb-2.5')}>{answer.note}</p>}
                            {canWrite && !isLocked && (answer.noteOpen ? anchor === option.label : selected) && (
                                <AnswerNote
                                    questionId={question.id}
                                    who={who}
                                    isOpen={answer.noteOpen}
                                    value={answer.note}
                                    className={isCard ? 'pb-1' : 'px-3 pb-2.5'}
                                    onOpen={() => onChange({ ...answer, noteOpen: true, noteOn: option.label })}
                                    onChange={(note) => onChange({ ...answer, note })}
                                    onRemove={() => onChange({ ...answer, note: '', noteOpen: false })}
                                />
                            )}
                        </div>
                    );
                })}
                {canWrite && (!isLocked || answer.otherOpen) && (
                    <div className={cn('col-span-full rounded-control border', border(answer.otherOpen))}>
                        <OptionRow label="Other" description={isLocked ? (answer.other ?? '') : ''} selected={answer.otherOpen} multiSelect={question.multiSelect} onClick={() => onChange(toggleOther(answer, question.multiSelect))} isCompact={isCompact} isLocked={isLocked} />
                    </div>
                )}
                {answer.otherOpen && !isLocked && (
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
            {openPicture !== null && (
                <OptionViewer
                    question={question.question ?? 'Options'}
                    options={question.options}
                    startAt={openPicture}
                    choices={answer.choices}
                    multiSelect={question.multiSelect}
                    recommendedLabel={recommended?.label}
                    onPick={(label) => {
                        onChange(toggleOption(answer, label, question.multiSelect));
                        // The options come first in the grid. On a phone the picked one can be far from the one that was opened.
                        grid.current?.children[question.options.findIndex((option) => option.label === label)]?.scrollIntoView({ block: 'nearest' });
                    }}
                    onClose={() => setOpenPicture(null)}
                />
            )}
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
            <Fold isOpen={isShown}>
                    <div className={cn('grid grid-cols-1 gap-3', attachments.length > 1 && '@min-[520px]:grid-cols-2')}>
                        {attachments.map((attachment) => <QuestionAttachment key={attachment.id} attachment={attachment} size="context" />)}
                    </div>
            </Fold>
        </div>
    );
}

function OptionRow({ label, description, selected, multiSelect, onClick, isCardHeader = false, isCompact = false, isLocked = false, isNew = false, recommended }: { label: string; description: string; selected: boolean; multiSelect: boolean; onClick: () => void; isCardHeader?: boolean; isCompact?: boolean; isLocked?: boolean; isNew?: boolean; recommended?: { reason: string | null } }) {
    const { name, isRecommended } = optionName(label);

    return (
        <button
            type="button"
            role={multiSelect ? 'checkbox' : 'radio'}
            aria-checked={selected}
            disabled={isLocked}
            onClick={onClick}
            className={cn(
                'flex min-h-11 w-full items-start gap-3 rounded-control text-left',
                !isLocked && 'cursor-pointer',
                isCardHeader ? 'px-1.5 py-1' : 'px-3 py-2.5',
                isCompact && 'lg:min-h-8 lg:py-1.5 short:lg:py-1',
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
            <span className="flex min-w-0 flex-col gap-0.5">
                <span className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px] font-semibold">
                    {name}
                    {(recommended !== undefined || isRecommended) && <span className="rounded-chip bg-ok-soft px-1.5 py-0.5 text-[11px] leading-4 font-semibold text-ok">Recommended</span>}
                    {isNew && <span className="rounded-chip bg-info-soft px-1.5 py-0.5 text-[11px] leading-4 font-semibold text-info">New</span>}
                </span>
                {description !== '' && <span className="text-[12px] leading-snug whitespace-pre-line text-muted">{description}</span>}
                {recommended !== undefined && recommended.reason !== null && <span className="text-[12px] leading-snug text-body">{recommended.reason}</span>}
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
