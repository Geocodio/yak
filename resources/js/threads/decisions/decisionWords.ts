import type { PersonRef } from '../../types/people.ts';
import type { DecisionChoiceKey, ShownVariants, ThreadDecision, VariantKey } from '../../types/thread-decisions.ts';
import type { SharedFile } from '../../types/threads.ts';

/** The head of the card: the second person's request, then the first person's. */
export function clashTitle(decision: ThreadDecision): string {
    return `${decision.second.person.firstName}'s request would undo ${decision.first.person.firstName}'s`;
}

/** Who stopped the queue for this card: the person who raised it by hand, else Claude. */
export function raisedByLabel(decision: ThreadDecision): string {
    return decision.raisedBy === null ? 'Yak raised this' : `Raised by ${decision.raisedBy.firstName}`;
}

/** The button for a choice: `first` and `second` name whose request goes first. */
export function choiceLabel(decision: ThreadDecision, choice: DecisionChoiceKey): string {
    if (choice === 'both') {
        return 'Build both';
    }

    return `${(choice === 'first' ? decision.first : decision.second).person.firstName}'s first`;
}

/** Where one request stands: the first is done (in a version of the file) or still running, the second waits. */
export function askStatus(decision: ThreadDecision, side: 'first' | 'second'): string {
    if (side === 'second') {
        return 'Waiting.';
    }

    if (!decision.first.isDone) {
        return 'In progress.';
    }

    return decision.first.version === null ? 'Done.' : `Done in v${decision.first.version}.`;
}

/** What the foot of an answered card says after the name; null while the card is open. */
export function answeredLabel(decision: ThreadDecision): string | null {
    return decision.choice === null ? null : `chose ${choiceLabel(decision, decision.choice)}`;
}

/** The foot of a withdrawn card: who took the decision back, or just "Withdrawn" when that account is gone. */
export function withdrawnLabel(decision: ThreadDecision): string | null {
    if (decision.state !== 'withdrawn') {
        return null;
    }

    return decision.withdrawnBy !== null ? `Withdrawn by ${decision.withdrawnBy.firstName}` : 'Withdrawn';
}

/** The line that stands for a pick or a mix; null until one was made. `viewVariant` is the variant that stays in the history. A person who works alone is not named. */
export function outcomeSentence(decision: ThreadDecision, isShared = true): { text: string; viewVariant: VariantKey | null } | null {
    const name = decision.pickedBy?.firstName ?? 'Someone';

    if (decision.kind === 'choice' && decision.pick !== null) {
        if (decision.pick === 'mix') {
            return { text: `${isShared ? `${name} asked` : 'Asked'} for a mix: “${decision.mixText ?? ''}”.`, viewVariant: null };
        }

        return { text: `${isShared ? `${name} picked` : 'Picked'} ${decision.pick.toUpperCase()}: ${variantTitle(decision, decision.pick)}.`, viewVariant: decision.pick === 'a' ? 'b' : 'a' };
    }

    if (decision.pick === 'a' || decision.pick === 'b') {
        const other = decision.pick === 'a' ? 'B' : 'A';

        return { text: `${name} picked ${decision.pick.toUpperCase()}. Variant ${other} stays in the file's history.`, viewVariant: decision.pick === 'a' ? 'b' : 'a' };
    }

    if (decision.pick === 'mix') {
        return { text: `${name} asked for a mix: “${decision.mixText ?? ''}”. Both variants stay in the file's history.`, viewVariant: null };
    }

    return null;
}

/** A preference as a name, never a count: the card says who prefers which, a pane only the name. */
export function preferenceLabel(person: PersonRef, variant: VariantKey, where: 'card' | 'pane'): string {
    return where === 'card' ? `${person.firstName} prefers ${variant.toUpperCase()}` : person.firstName;
}

/** The two variant files, matched by the names the decision gives them; null while one is not written. */
export function variantFiles(decision: ThreadDecision, sharedFiles: SharedFile[]): { a: SharedFile | null; b: SharedFile | null } {
    const find = (name: string | undefined): SharedFile | null => (name === undefined ? null : (sharedFiles.find((file) => file.name === name) ?? null));

    return { a: find(decision.variants?.a), b: find(decision.variants?.b) };
}

/** The decision that is still unsettled: open, or waiting for a pick. */
export function openDecisionOf(decisions: ThreadDecision[]): ThreadDecision | null {
    return decisions.find((decision) => decision.state === 'open' || decision.state === 'variants') ?? null;
}

/** Whose request a variant answers: A the first person's, B the second's. */
export function variantPerson(decision: ThreadDecision, variant: VariantKey): PersonRef {
    return (variant === 'a' ? decision.first : decision.second).person;
}

/** What both variants are about: the question of a choice, or the file two people asked to change. */
export function variantsHead(decision: ThreadDecision): string {
    return decision.kind === 'choice' ? decision.reason : `2 variants of ${decision.file?.fileName ?? ''}`;
}

/** Whether a file opens both variants side by side: the file of a conflict, or either page of a choice. */
export function showsVariantsFor(decision: ThreadDecision, file: Pick<SharedFile, 'id' | 'name'>): boolean {
    return decision.state === 'variants' && (decision.file?.artifactId === file.id || (decision.kind === 'choice' && (decision.variants?.a === file.name || decision.variants?.b === file.name)));
}

/** The request a variant answers, or the title a choice gives it, as the one line the rows show. */
export function variantTitle(decision: ThreadDecision, variant: VariantKey): string {
    const text = decision.titles?.[variant] ?? (variant === 'a' ? decision.first : decision.second).text;

    return text.length > 80 ? `${text.slice(0, 79)}…` : text;
}

/** The letter and title of a file that is one of two designs waiting for a pick; null for any other file. */
export function waitingDesign(decisions: ThreadDecision[], fileName: string): { decision: ThreadDecision; variant: VariantKey; title: string } | null {
    const decision = decisions.find((candidate) => candidate.kind === 'choice' && candidate.state === 'variants' && (candidate.variants?.a === fileName || candidate.variants?.b === fileName));

    if (decision === undefined) {
        return null;
    }

    const variant = decision.variants?.a === fileName ? 'a' : 'b';

    return { decision, variant, title: variantTitle(decision, variant) };
}

/** Whether a file was offered as one of two designs, picked or not: a page made for a desktop screen. */
export function isOfferedDesign(decisions: ThreadDecision[], fileName: string): boolean {
    return decisions.some((decision) => decision.kind === 'choice' && (decision.variants?.a === fileName || decision.variants?.b === fileName));
}

/** Whether a view that shows `segment` of a decision has this variant on screen. */
export function isVariantShown(shown: ShownVariants | null | undefined, decisionId: number, variant: VariantKey): boolean {
    return shown?.decisionId === decisionId && (shown.segment === 'both' || shown.segment === variant);
}
