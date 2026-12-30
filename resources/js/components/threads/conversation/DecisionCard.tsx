import { Button, TextInput, cn } from '@geocodio/console-ui';
import { CircleCheck, Columns2, GitMerge, Loader2, PanelRight, Split, Users } from 'lucide-react';
import { useState } from 'react';
import { Fold } from '@/components/Fold';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { answeredLabel, askStatus, choiceLabel, clashTitle, isVariantShown, outcomeSentence, preferenceLabel, raisedByLabel, variantPerson, variantsHead, variantTitle, withdrawnLabel } from '@/threads/decisions/decisionWords';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { SIDE_BY_SIDE_QUERY } from '@/threads/output/pageScale';
import type { PersonRef } from '@/types/people';
import type { DecisionChoiceKey, ShownVariants, ThreadDecision, VariantKey } from '@/types/thread-decisions';
import type { SharedFile } from '@/types/threads';
import { DesignPicture } from './DesignPicture';
import { Timestamp } from './Timestamp';

/** Settles to the sentence that refused the answer, or null when it went through. */
type Answer<Value> = (value: Value) => Promise<string | null>;

const FIRST_LINE_LIMIT = 160;

function oneLine(text: string): string {
    return text.length > FIRST_LINE_LIMIT ? `${text.slice(0, FIRST_LINE_LIMIT - 1)}…` : text;
}

function Ask({ side, decision }: { side: 'first' | 'second'; decision: ThreadDecision }) {
    const { person, text } = decision[side];

    return (
        <div className="min-w-0 rounded-control bg-[var(--person-soft)] px-3 py-2 text-[12.5px] text-body" data-testid={`decision-ask-${side}`} data-person-colour={person.colour ?? undefined}>
            <span className="mb-1 flex items-center gap-1.5">
                <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={16} colour={person.colour} initials={person.initials} />
                <b className="font-semibold">{person.firstName}</b>
            </span>
            <span className="break-words">{oneLine(text)}</span> <span className="text-muted">{askStatus(decision, side)}</span>
        </div>
    );
}

/** A request that cannot be done together with another person's work: both asks, the reason, and whose goes first. */
export function DecisionCard({ decision, canAnswer, onChoose, onWithdraw }: { decision: ThreadDecision; canAnswer: boolean; onChoose: Answer<DecisionChoiceKey>; onWithdraw: () => Promise<string | null> }) {
    const [isWithdrawing, setIsWithdrawing] = useState(false);
    const [pending, setPending] = useState<DecisionChoiceKey | null>(null);
    const [error, setError] = useState<string | null>(null);
    const isShared = decision.outputKind === 'shared_file';
    const label = answeredLabel(decision);
    const isAnswerable = canAnswer && decision.choice === null && decision.state === 'open';
    const withdrawn = withdrawnLabel(decision);
    const withdraw = async () => {
        setIsWithdrawing(true);
        setError(null);
        const refusal = await onWithdraw();
        setError(refusal);
        if (refusal !== null) {
            setIsWithdrawing(false);
        }
    };
    const answer = async (choice: DecisionChoiceKey) => {
        setPending(choice);
        setError(null);
        const refusal = await onChoose(choice);
        setError(refusal);
        // A sent answer keeps the buttons off until the decision's own update arrives and takes them away.
        if (refusal !== null) {
            setPending(null);
        }
    };

    return (
        <div className="row-enter overflow-hidden rounded-card border border-hair bg-panel shadow-card @min-[34rem]:ml-9" data-testid="decision-card" data-decision-id={decision.id} data-state={decision.state}>
            <p className="flex items-center gap-2 px-3.5 pt-3 text-[13px] font-semibold text-body">
                <Split size={14} className="shrink-0 text-muted" aria-hidden />
                {clashTitle(decision)}
            </p>
            <div className="px-3.5 pt-2.5 pb-3">
                <div className="@container">
                    <div className="grid grid-cols-1 gap-2 @[480px]:grid-cols-2">
                        <Ask side="first" decision={decision} />
                        <Ask side="second" decision={decision} />
                    </div>
                </div>
                <p className="mt-2.5 text-[12.5px] text-muted" data-testid="decision-reason">
                    {decision.reason}
                </p>
                <p className="mt-1.5 flex items-center gap-1.5 text-[11.5px] text-faint" data-testid="decision-raised-by">
                    {decision.raisedBy !== null && <PersonAvatar name={decision.raisedBy.name} avatarUrl={decision.raisedBy.avatarUrl} size={16} colour={decision.raisedBy.colour} initials={decision.raisedBy.initials} />}
                    {raisedByLabel(decision)}
                </p>
                {isAnswerable && (
                    <>
                        <div className="mt-3 grid grid-cols-2 gap-2">
                            {isShared && (
                                <Button variant="primary" className="col-span-2" onClick={() => answer('both')} pending={pending === 'both'} disabled={pending !== null} data-testid="decision-choice-both">
                                    <Columns2 size={13} aria-hidden />
                                    {choiceLabel(decision, 'both')}
                                </Button>
                            )}
                            <Button variant="secondary" onClick={() => answer('second')} pending={pending === 'second'} disabled={pending !== null} data-testid="decision-choice-second">
                                {choiceLabel(decision, 'second')}
                            </Button>
                            <Button variant="secondary" onClick={() => answer('first')} pending={pending === 'first'} disabled={pending !== null} data-testid="decision-choice-first">
                                {choiceLabel(decision, 'first')}
                            </Button>
                        </div>
                        <p className="mt-2 text-[11.5px] text-faint" data-testid="decision-code-line">
                            For code changes, pick whose request goes first.
                        </p>
                        <Button variant="tertiary" className="mt-1 -ml-3" onClick={withdraw} pending={isWithdrawing} disabled={pending !== null || isWithdrawing} data-testid="decision-withdraw">
                            Withdraw this decision
                        </Button>
                    </>
                )}
                {error !== null && (
                    <p className="mt-2 text-[12px] text-fail" role="alert" data-testid="decision-error">
                        {error}
                    </p>
                )}
            </div>
            <div className="flex items-center gap-2 border-t border-hair bg-panel-2 px-3.5 py-2 text-[12px] text-muted" data-testid="decision-foot">
                {withdrawn !== null ? (
                    <>
                        {decision.withdrawnBy !== null && <PersonAvatar name={decision.withdrawnBy.name} avatarUrl={decision.withdrawnBy.avatarUrl} size={16} colour={decision.withdrawnBy.colour} initials={decision.withdrawnBy.initials} />}
                        <span className="min-w-0 flex-1" data-testid="decision-withdrawn">
                            <b className="font-semibold text-body">{withdrawn}</b>
                        </span>
                        {decision.withdrawnAt !== null && <Timestamp at={decision.withdrawnAt} className="text-faint" />}
                    </>
                ) : label !== null && decision.decidedBy !== null ? (
                    <>
                        <PersonAvatar name={decision.decidedBy.name} avatarUrl={decision.decidedBy.avatarUrl} size={16} colour={decision.decidedBy.colour} initials={decision.decidedBy.initials} />
                        <span className="min-w-0 flex-1">
                            <b className="font-semibold text-body">{decision.decidedBy.firstName}</b> chose <b className="font-semibold text-body">{label.slice('chose '.length)}</b>
                        </span>
                        {decision.decidedAt !== null && <Timestamp at={decision.decidedAt} className="text-faint" />}
                    </>
                ) : (
                    <>
                        <Users size={12} className="shrink-0" aria-hidden />
                        <span>
                            Anyone in the thread can answer · <b className="font-semibold text-body">Open until someone decides</b>
                        </span>
                    </>
                )}
            </div>
        </div>
    );
}

function PreferenceChip({ person, variant, where }: { person: PersonRef; variant: VariantKey; where: 'card' | 'pane' }) {
    return (
        <span className="presence-enter inline-flex h-[22px] items-center gap-1 rounded-pill bg-[var(--person-soft)] pr-2 pl-[3px] text-[11.5px] whitespace-nowrap text-body" data-testid="variants-pref" data-person-id={person.id ?? undefined} data-person-colour={person.colour ?? undefined}>
            <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={16} colour={person.colour} initials={person.initials} />
            {preferenceLabel(person, variant, where)}
        </span>
    );
}

export { PreferenceChip };

/** The tag of a variant, tinted with the colour of the person it was built for; a page of a choice was built for nobody in particular. */
export function VariantTag({ variant, person, large = false, isActive = false }: { variant: VariantKey; person: PersonRef | null; large?: boolean; /** Filled while this variant is on screen. */ isActive?: boolean }) {
    return (
        <span
            className={cn('inline-grid shrink-0 place-items-center rounded-control font-mono font-semibold transition-colors duration-200', isActive ? 'bg-[var(--text)] text-[var(--panel)]' : person === null ? 'bg-panel-2 text-body' : 'bg-[var(--person-soft)] text-[var(--person)]', large ? 'size-[22px] text-[12px]' : 'size-[18px] text-[11px]')}
            data-person-colour={person?.colour ?? undefined}
            data-testid={`variants-tag-${variant}`}
        >
            {variant.toUpperCase()}
        </span>
    );
}

/** One variant on the card: its picture, which opens only this variant, over its letter, its title and who is behind it. */
function VariantTile({ decision, variant, file, isWorking, isShown, onShow }: { decision: ThreadDecision; variant: VariantKey; file: SharedFile | null; isWorking: boolean; isShown: boolean; /** Absent in the phone app's conversation, which can show no page and so no picture. */ onShow?: (fileId: string) => void }) {
    const isChoice = decision.kind === 'choice';
    const person = variantPerson(decision, variant);
    const title = variantTitle(decision, variant);
    const letter = variant.toUpperCase();

    return (
        <div className="flex min-w-0 flex-col gap-2" data-testid={`variants-row-${variant}`} data-shown={isShown}>
            {onShow !== undefined && (file !== null ? (
                <button
                    type="button"
                    onClick={() => onShow(file.id)}
                    aria-label={`Show only ${letter}: ${title}`}
                    title={`Show only ${letter}`}
                    className={cn('group relative aspect-[8/5] w-full cursor-pointer overflow-hidden rounded-control border bg-panel-2 transition-[border-color,box-shadow] duration-200', isShown ? 'border-[var(--text)] shadow-[0_0_0_1px_var(--text)]' : 'border-hair-strong hover:border-[var(--text-3)]')}
                    data-testid={`variants-open-${variant}`}
                >
                    <DesignPicture file={file} />
                    <span className="absolute top-1.5 right-1.5 inline-flex size-[26px] items-center justify-center rounded-control border border-hair-strong bg-panel text-muted group-hover:text-body">
                        <PanelRight size={14} aria-hidden />
                    </span>
                </button>
            ) : (
                <span className="flex aspect-[8/5] w-full items-center justify-center gap-1.5 rounded-control border border-hair bg-panel-2 px-3 text-center text-[12px] text-muted" data-testid={`variants-missing-${variant}`}>
                    {isWorking && <Loader2 size={13} className="shrink-0 animate-spin" aria-hidden />}
                    {isWorking ? 'Yak is building this' : 'Yak did not build this'}
                </span>
            ))}
            <div className="flex items-start gap-2">
                <VariantTag variant={variant} person={isChoice ? null : person} large isActive={isShown} />
                <div className="flex min-w-0 flex-1 flex-col gap-1">
                    <b className="text-[13px] leading-[22px] font-medium wrap-break-word text-body">{title}</b>
                    <span className="flex flex-wrap items-center gap-1.5 empty:hidden">
                        {!isChoice && <PersonChip person={person} label="asked by" />}
                        {decision.preferences
                            .filter((preference) => preference.variant === variant)
                            .map((preference) => (
                                <PreferenceChip key={preference.person.id ?? preference.person.name} person={preference.person} variant={variant} where="card" />
                            ))}
                    </span>
                </div>
            </div>
        </div>
    );
}

/** Both variants of a shared file as pictures, one button that opens them together, and how to settle: a pick or a mix. */
export function VariantsCard({ decision, files, canAnswer, isWorking, shown = null, onPick, onShowVariant, onCompare }: { decision: ThreadDecision; files: { a: SharedFile | null; b: SharedFile | null }; canAnswer: boolean; isWorking: boolean; shown?: ShownVariants | null; onPick: (kind: VariantKey | 'mix', text?: string) => Promise<string | null>; onShowVariant?: (fileId: string) => void; onCompare?: () => void }) {
    const hasRoomForBoth = useMediaQuery(SIDE_BY_SIDE_QUERY);
    const [isMixing, setIsMixing] = useState(false);
    const [mixText, setMixText] = useState('');
    const [pending, setPending] = useState<VariantKey | 'mix' | null>(null);
    const [error, setError] = useState<string | null>(null);
    const isSettled = decision.state === 'settled';
    const isChoice = decision.kind === 'choice';
    const isMissingOne = files.a === null || files.b === null;
    const answer = async (kind: VariantKey | 'mix', text?: string) => {
        setPending(kind);
        setError(null);
        const refusal = await onPick(kind, text);
        setError(refusal);
        if (refusal !== null) {
            setPending(null);
        }
    };

    return (
        <div className="row-enter @container overflow-hidden rounded-card border border-hair bg-panel shadow-card @min-[34rem]:ml-9" data-testid="variants-card" data-decision-id={decision.id}>
            <div className="flex items-start gap-3 px-3.5 pt-3 pb-3 text-[13px] font-semibold text-body">
                <span className={cn('min-w-0 flex-1', isChoice ? 'wrap-break-word' : 'truncate')} data-testid="variants-head">{variantsHead(decision)}</span>
                <span className="inline-flex h-5 shrink-0 items-center rounded-pill bg-panel-2 px-2 text-[11px] font-medium text-muted" data-testid="variants-status">
                    {isSettled ? 'Decided' : isMissingOne && isWorking ? 'Building' : 'Waiting for a pick'}
                </span>
            </div>
            <div className="grid grid-cols-2 gap-3 px-3.5 pb-3">
                {(['a', 'b'] as const).map((variant) => (
                    <VariantTile key={variant} decision={decision} variant={variant} file={files[variant]} isWorking={isWorking} isShown={isVariantShown(shown, decision.id, variant)} onShow={onShowVariant} />
                ))}
            </div>
            {!canAnswer && !isSettled && isChoice && (
                <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] text-muted" data-testid="variants-answer-hint">
                    Write A or B in a message to pick.
                </p>
            )}
            {!isSettled && (canAnswer || onCompare !== undefined) && (
                <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3.5 py-2.5">
                    {onCompare !== undefined && (
                        <Button variant="primary" onClick={onCompare} disabled={isMissingOne} className="mr-auto max-sm:h-10 @max-[31rem]:w-full" data-testid="variants-compare-open">
                            <Columns2 size={13} aria-hidden />
                            {hasRoomForBoth ? 'Compare side by side' : 'Compare A and B'}
                        </Button>
                    )}
                    {canAnswer && (
                        <>
                            {(['a', 'b'] as const).map((variant) => (
                                <Button
                                    key={variant}
                                    variant="secondary"
                                    className="max-sm:h-10"
                                    onClick={() => answer(variant)}
                                    pending={pending === variant}
                                    disabled={pending !== null || files[variant] === null}
                                    title={files[variant] === null ? (isWorking ? 'Yak is still building this variant.' : 'That variant is not ready yet.') : undefined}
                                    aria-label={isChoice ? `Pick ${variant.toUpperCase()}: ${variantTitle(decision, variant)}` : undefined}
                                    data-testid={`variants-pick-${variant}`}
                                >
                                    Pick {variant.toUpperCase()}
                                </Button>
                            ))}
                            <Button variant="tertiary" className="max-sm:h-10" onClick={() => setIsMixing(true)} disabled={pending !== null || isMissingOne} aria-label="Mix the two" title="Mix the two" aria-expanded={isMixing} data-testid="variants-mix">
                                <GitMerge size={13} aria-hidden />
                                Mix
                            </Button>
                        </>
                    )}
                </div>
            )}
            <Fold isOpen={canAnswer && !isSettled && isMixing}>
                    <form
                        className="flex items-center gap-2 border-t border-hair px-3.5 py-2.5"
                        onSubmit={(event) => {
                            event.preventDefault();
                            if (mixText.trim() !== '') {
                                void answer('mix', mixText.trim());
                            }
                        }}
                    >
                        <TextInput autoFocus value={mixText} onChange={(event) => setMixText(event.target.value)} placeholder="Say how to mix them" maxLength={2000} aria-label="Say how to mix them" className="min-w-0 flex-1" data-testid="variants-mix-input" />
                        <Button type="submit" variant="primary" pending={pending === 'mix'} disabled={mixText.trim() === '' || pending !== null} data-testid="variants-mix-apply">
                            Apply
                        </Button>
                    </form>
            </Fold>
            {error !== null && (
                <p className="border-t border-hair px-3.5 py-2 text-[12px] text-fail" role="alert" data-testid="variants-error">
                    {error}
                </p>
            )}
        </div>
    );
}

/** The line that stands for a pick or a mix; it replaces the message the pick sent to Claude. */
export function DecisionOutcomeRow({ decision, isShared = true, onView }: { decision: ThreadDecision; isShared?: boolean; onView?: (variant: VariantKey) => void }) {
    const outcome = outcomeSentence(decision, isShared);

    if (outcome === null) {
        return null;
    }

    return (
        <div className="row-enter ml-9 flex items-start gap-2.5 rounded-card bg-panel-2 px-3 py-2 text-[12.5px] text-muted" data-testid="decision-outcome">
            <CircleCheck size={14} className="mt-0.5 shrink-0 text-ok" aria-hidden />
            <span>
                {outcome.text}
                {outcome.viewVariant !== null && onView !== undefined && (
                    <>
                        {' '}
                        <button type="button" onClick={() => onView(outcome.viewVariant as VariantKey)} className="cursor-pointer whitespace-nowrap text-accent-text hover:underline" data-testid="decision-outcome-view">
                            View {outcome.viewVariant.toUpperCase()}
                        </button>
                    </>
                )}
            </span>
        </div>
    );
}
