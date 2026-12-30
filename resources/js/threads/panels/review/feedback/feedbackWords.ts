import { isElsewhere, namesOf, type ReviewStatus } from '../../../reviewStatus.ts';
import { groupsOf, type Mark, type ReviewView } from '../reviewTab.ts';
import type { FeedbackAuthor, FeedbackEvent, FeedbackHeadline, FeedbackItem, FeedbackStateKey } from '@/types/feedback';
import type { ReviewTabItem } from '@/types/reviews';

/**
 * The words of the Feedback tab. Where a comment stands comes from the server as its `state`; this file only says it and
 * decides what a person can press.
 */
type Tone = ReviewStatus['tone'] | 'bad';

const STATES: Record<FeedbackStateKey, { mark: Mark; tone: Tone; word: string }> = {
    not_posted: { mark: 'dot', tone: 'bad', word: 'Not posted' },
    choose: { mark: 'dot', tone: 'you', word: 'You choose' },
    answer: { mark: 'dot', tone: 'you', word: 'Your answer' },
    unclear: { mark: 'dot', tone: 'you', word: 'You decide' },
    decide: { mark: 'dot', tone: 'you', word: 'Your answer' },
    outside: { mark: 'dot', tone: 'you', word: 'You decide' },
    reading: { mark: 'spin', tone: 'work', word: 'Yak reads it' },
    next: { mark: 'ring', tone: 'idle', word: 'Yak fixes it next' },
    fixing: { mark: 'spin', tone: 'work', word: 'Yak is fixing it' },
    writing: { mark: 'spin', tone: 'work', word: 'Yak writes an answer' },
    posting: { mark: 'spin', tone: 'work', word: 'Posting' },
    fixed: { mark: 'check', tone: 'good', word: 'Fixed' },
    answered: { mark: 'check', tone: 'good', word: 'Answered' },
    left: { mark: 'dash', tone: 'idle', word: 'Left as it is' },
    note: { mark: 'dash', tone: 'idle', word: 'Nothing to do' },
    resolved: { mark: 'check', tone: 'good', word: 'Resolved on GitHub' },
    open: { mark: 'ring', tone: 'idle', word: 'Open' },
    held: { mark: 'dot', tone: 'you', word: 'The fix failed' },
};

export const itemStateView = (state: FeedbackStateKey): { mark: Mark; tone: Tone; word: string } => STATES[state];

/** The states in which something waits for a person, so the picture of who said it stands on the tab. */
const FOR_PERSON: FeedbackStateKey[] = ['not_posted', 'choose', 'answer', 'unclear', 'decide', 'outside'];

export const waitsForPerson = ({ state }: Pick<FeedbackItem, 'state'>): boolean => FOR_PERSON.includes(state);

const plural = (count: number, one: string): string => `${count} ${one}${count === 1 ? '' : 's'}`;

/** "Noor", or "you" for the person who looks. */
export const nameIn = ({ name, isViewer }: Pick<FeedbackAuthor, 'name' | 'isViewer'>): string => (isViewer ? 'you' : name);

const START = (text: string): string => text.charAt(0).toUpperCase() + text.slice(1);

export type HeadlineWords = { title: string; sub: string; tone: ReviewStatus['tone']; button: string | null };

/** The one sentence on top of the tab. Null when the status of the pull request itself says it: `status` and `closed`. */
export function headlineWords({ kind, people, count, fixed, answered }: FeedbackHeadline, ago: string | null): HeadlineWords | null {
    const [first] = people;
    const name = first === undefined ? 'Somebody' : nameIn(first);
    const isViewer = first?.isViewer === true;
    const rest = count > 0 ? `Yak works on ${count} more` : 'Everything else is done';

    switch (kind) {
        case 'not_posted': return { title: 'Your reply did not post', sub: `${START(name)} did not see it yet`, tone: 'you', button: 'Show it' };
        case 'choose': return { title: `${namesOf(people.map(({ name: each }) => each))} want different things`, sub: 'Yak waits for your choice', tone: 'you', button: 'Choose' };
        case 'answer': return { title: isViewer ? 'Yak answered your question' : `${name} asks you something`, sub: isViewer ? 'Read it before it goes to GitHub' : rest, tone: 'you', button: 'Answer' };
        case 'reply': return { title: `A reply to ${name} is ready`, sub: 'Read it before it goes to GitHub', tone: 'you', button: 'Read it' };
        case 'unclear': return { title: isViewer ? 'Yak is not sure what you want' : `Yak is not sure what ${name} wants`, sub: 'You decide what happens', tone: 'you', button: 'Open' };
        case 'decide': return { title: `Yak has a question about what ${name} asked`, sub: rest, tone: 'you', button: 'Answer' };
        case 'outside': return { title: 'A comment from outside', sub: 'Yak waits for you', tone: 'you', button: 'Open' };
        case 'working': return { title: `Yak works on what ${namesOf(people.map(nameIn))} asked`, sub: `${count} left`, tone: 'work', button: null };
        case 'ask_again': return { title: `${name} got an answer on everything`, sub: [fixed > 0 ? `${fixed} fixed` : null, answered > 0 ? `${answered} answered` : null].filter(Boolean).join(', ') || 'Nothing is left', tone: 'good', button: `Ask ${name} to look again` };
        case 'asked': return { title: `${START(namesOf(people.map(nameIn)))} did not look yet`, sub: ago === null ? 'Asked for a review' : `Asked ${ago}`, tone: 'idle', button: null };
        case 'asked_again': return { title: `${START(namesOf(people.map(nameIn)))} did not look again yet`, sub: ago === null ? 'Asked to look again' : `Asked ${ago}`, tone: 'idle', button: null };
        case 'approved': return { title: `${START(namesOf(people.map(nameIn)))} approved it`, sub: '', tone: 'good', button: null };
        case 'nobody': return { title: 'Nobody looked at it yet', sub: 'Yak found nothing more', tone: 'you', button: null };
        default: return null;
    }
}

/** What the bar above the message box says instead of a status that asks for nothing, when something a person said waits. */
export function waitingHeadline({ status, tab }: Pick<ReviewView, 'status' | 'tab'>): (HeadlineWords & { itemKey: string }) | null {
    const headline = tab.feedback?.headline;

    if (headline == null || headline.itemKey === null || (status.tone === 'you' && headline.kind !== 'not_posted') || (headline.kind !== 'reply' && !FOR_PERSON.some((state) => state === headline.kind))) {
        return null;
    }

    const words = headlineWords(headline, null);

    return words === null ? null : { ...words, itemKey: headline.itemKey };
}

export const VERDICTS: Record<'approved' | 'changes_requested' | 'commented', { word: string; className: string }> = {
    approved: { word: 'Approved', className: 'bg-ok-soft text-ok' },
    changes_requested: { word: 'Asked for changes', className: 'bg-warn-soft text-warn' },
    commented: { word: 'Commented', className: 'bg-info-soft text-info' },
};

/** What a person can press on a comment, in the order of the buttons. */
export type FeedbackButton = { action: 'fix' | 'dismiss' | 'undo' | 'reply' | 'revert'; label: string; isMain?: boolean };

export function buttonsOf({ state, canUndo, isFixed, sha }: Pick<FeedbackItem, 'state' | 'canUndo' | 'isFixed' | 'sha'>): FeedbackButton[] {
    const reply: FeedbackButton = { action: 'reply', label: 'Reply' };
    const revert: FeedbackButton[] = sha === null ? [] : [{ action: 'revert', label: 'Revert' }];

    switch (state) {
        case 'answer':
        case 'not_posted': return [...(isFixed ? revert : [{ action: 'fix', label: 'Change the code instead' } as const]), { action: 'dismiss', label: 'Do not reply' }];
        case 'unclear': return [{ action: 'fix', label: 'Let Yak fix it', isMain: true }, reply, { action: 'dismiss', label: "Don't fix it" }];
        case 'outside': return [{ action: 'fix', label: 'Let Yak fix it', isMain: true }, reply, { action: 'dismiss', label: 'Leave it' }];
        case 'open':
        case 'held': return [{ action: 'fix', label: state === 'held' ? 'Try again' : 'Let Yak fix it', isMain: true }, reply, { action: 'dismiss', label: "Don't fix it" }];
        case 'next': return canUndo ? [{ action: 'undo', label: 'Undo' }] : [{ action: 'reply', label: 'Reply myself' }, { action: 'dismiss', label: "Don't fix it" }];
        case 'writing': return [{ action: 'reply', label: 'Reply myself' }, { action: 'fix', label: 'Change the code instead' }, { action: 'dismiss', label: 'No answer from Yak' }];
        case 'note': return [{ action: 'fix', label: 'Let Yak fix it' }, reply];
        case 'answered':
        case 'left': return [{ action: 'fix', label: 'Let Yak fix it' }, reply];
        case 'fixed': return [reply, ...revert];
        case 'resolved': return [reply];
        default: return [];
    }
}

/** The one line that says what happens next; null when the state says it all. */
export function hintOf({ state, author, isOutside, canUndo }: Pick<FeedbackItem, 'state' | 'author' | 'isOutside' | 'canUndo'>): string | null {
    const name = nameIn(author);

    switch (state) {
        case 'next': return canUndo ? 'Yak takes it up next.' : `Yak replies to ${name} when it is done.`;
        case 'fixing': return `Yak replies to ${name} when it is done.`;
        case 'writing': return `Yak reads the code first. You check the answer before ${author.isViewer ? 'it goes out' : `${name} sees it`}.`;
        case 'posting': return 'Your reply is on its way to GitHub.';
        case 'unclear': return `Yak is not sure whether ${name} ${author.isViewer ? 'want' : 'wants'} a change.`;
        case 'outside': return `${author.name} is not in your team, so Yak does nothing until you say so.`;
        case 'left': return isOutside ? 'Yak did not read it.' : null;
        default: return null;
    }
}

/** What Yak itself still has to fix or to ask; a comment of a person stands with that person. */
export function yakItems({ tab }: Pick<ReviewView, 'tab'>, items: ReviewTabItem[]): ReviewTabItem[] {
    return tab.feedback === undefined ? items : items.filter((item) => item.source !== 'teammate');
}

/** How many of Yak's findings are still open. */
export function yakOpen(items: ReviewTabItem[], status: ReviewStatus): number {
    return groupsOf(items, status).reduce((sum, { key, items: members }) => sum + (['done', 'choices'].includes(key) ? 0 : members.filter(({ state }) => state !== 'fixed').length), 0);
}

/** "2 fixed, 1 left as it is": one line for the findings when nothing of Yak is open. */
export function yakDoneLine(items: ReviewTabItem[]): string {
    const fixed = items.filter(({ state }) => ['fixed', 'confirmed'].includes(state)).length;
    const other = items.length - fixed;

    const choices = items.filter(({ choice }) => choice != null).length;

    return [fixed > 0 ? `${fixed} fixed` : null, other > 0 ? `${other} settled` : null, choices > 0 ? `${plural(choices, 'choice')} of Yak` : null].filter(Boolean).join(', ');
}

export type TabMark = { person: FeedbackAuthor | null; open: number; kind: 'open' | 'ready' | 'alert' };

/** What the tab itself shows: who waits for the person, and how much is open on every pull request that is not over. */
export function tabMarkOf(views: ReviewView[]): TabMark | null {
    const going = views.filter(({ tab }) => tab.feedback?.isClosed !== true);
    const items = going.flatMap(({ tab }) => tab.feedback?.items ?? []);
    const person = items.find(waitsForPerson)?.author ?? null;
    const open = items.filter(({ isOpen }) => isOpen).length + going.reduce((sum, view) => sum + yakOpen(yakItems(view, view.tab.items), view.status), 0);

    if (open > 0) {
        return { person, open, kind: 'open' };
    }
    if (views.some(({ status }) => status.tone === 'you' && !isElsewhere(status))) {
        return { person: null, open: 0, kind: 'alert' };
    }

    return views.length > 0 && views.every(({ status }) => status.key === 'ready') ? { person: null, open: 0, kind: 'ready' } : null;
}

/** "asked for changes", as the conversation says it after the name. */
export function verbOf({ verdict }: Pick<FeedbackEvent, 'verdict'>): string {
    return verdict === 'approved' ? 'approved it' : verdict === 'changes_requested' ? 'asked for changes' : 'commented';
}

/** The words of the lines that are not a review. */
export function lineOf({ kind, count, total, author }: Pick<FeedbackEvent, 'kind' | 'count' | 'total' | 'author'>): string {
    const whose = author.isViewer ? 'your' : `${author.name}'s`;

    if (kind === 'asked_again') {
        return `${author.isViewer ? 'You were' : `${author.name} was`} asked to look again`;
    }

    return total === 1 ? `Yak fixed ${whose} comment` : `Yak fixed ${count === total ? `all ${count}` : count} of ${whose} comments`;
}

export const waitingWords = (count: number): string => `${plural(count, 'comment')} ${count === 1 ? 'waits' : 'wait'} for you`;
