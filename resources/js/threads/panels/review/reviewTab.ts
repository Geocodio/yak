import { fixesOf, isElsewhere, type ReviewStatus, type ReviewStatusKey } from '../../reviewStatus.ts';
import type { AddressQuestions, AddressStep, PullRequestReview, ReviewTab, ReviewTabCommit, ReviewTabItem, ReviewTabRound, ThreadReviews } from '@/types/reviews';

/**
 * The rules of the Review tab and the review bar, apart from the components so they are tested on their own. Where a
 * review stands comes from the server as its `status`; these rules only say what a person sees and can press for it.
 */
export type ReviewView = { review: PullRequestReview; tab: ReviewTab; status: ReviewStatus };

/** One view per pull request that has a tab, in the order of the review rows. */
export function viewsOf(reviews: ThreadReviews | undefined): ReviewView[] {
    return (reviews?.pullRequests ?? []).flatMap((review) => {
        const tab = reviews?.tabs?.find((candidate) => candidate.url === review.pullRequest.url);

        return tab === undefined ? [] : [{ review, tab, status: review.status }];
    });
}

/** Whether the thread's review bar shows for this pull request at all. */
export function hasBar(view: ReviewView): boolean {
    return !['merged', 'closed', 'off', 'skipped'].includes(view.status.key) && view.review.isPrimary;
}

/** A finished review with something that only a person can clear stands with what needs the person. */
const rankOf = ({ status }: ReviewView): number => (status.key === 'reviewed' && status.tone === 'you' ? KEY_ORDER.indexOf('blocked') : KEY_ORDER.indexOf(status.key));

const KEY_ORDER: ReviewStatusKey[] = ['needs_you', 'reply', 'failed', 'blocked', 'paused', 'unreviewed_commits', 'resolving', 'fixing', 'checking', 'reviewing', 'deep_waiting', 'not_reviewed', 'reviewed', 'ready', 'skipped', 'off', 'closed', 'merged'];

/** The pull request that needs the person most, on a thread with several. */
export function focusOf(views: ReviewView[]): ReviewView | null {
    return [...views].sort((a, b) => rankOf(a) - rankOf(b))[0] ?? null;
}

/** How many questions, failed fixes and replies wait for the person in this thread, over every pull request. */
export function needsCount(views: ReviewView[]): number {
    return views.reduce((sum, { status }) => sum + (status.tone === 'idle' || isElsewhere(status) ? 0 : status.counts.questions + status.counts.stuck + status.counts.replies), 0);
}

/** The dock tab's badge: how much waits for the person, or a check when every pull request is ready. */
export function tabBadgeOf(views: ReviewView[]): { kind: 'count'; count: number } | { kind: 'ready' } | { kind: 'alert' } | null {
    const count = needsCount(views);

    if (count > 0) {
        return { kind: 'count', count };
    }

    if (views.some((view) => view.status.tone === 'you' && !isElsewhere(view.status))) {
        return { kind: 'alert' };
    }

    return views.length > 0 && views.every((view) => view.status.key === 'ready') ? { kind: 'ready' } : null;
}

export type ItemGroup = 'questions' | 'needs_you' | 'progress' | 'choices' | 'done';

/** The one mark in an item row's icon column. */
export type Mark = 'dot' | 'ring' | 'spin' | 'check' | 'dash';

/** What an item row says: its mark, at most one word, and the group it stands in. */
export function itemView(item: Pick<ReviewTabItem, 'state' | 'request' | 'choice' | 'reply' | 'source'>, status: ReviewStatus): { group: ItemGroup; mark: Mark; tone: ReviewStatus['tone']; word: string } {
    if (item.state === 'decide') {
        return { group: 'questions', mark: 'dot', tone: 'you', word: '' };
    }

    if (item.request !== null && item.state !== 'fixing') {
        return { group: 'progress', mark: 'ring', tone: 'idle', word: 'Queued' };
    }

    // While Yak works, its own finish posts the replies on what it fixed.
    if (isReplyWaiting(item) && status.tone !== 'work') {
        return { group: 'needs_you', mark: 'dot', tone: 'you', word: 'Reply' };
    }

    switch (item.state) {
        case 'held': return { group: 'needs_you', mark: 'dot', tone: 'you', word: '' };
        case 'fixing': return { group: 'progress', mark: 'spin', tone: 'work', word: item.request?.kind === 'revert' ? 'Reverting' : 'Fixing' };
        case 'queued': return { group: 'progress', mark: 'ring', tone: 'idle', word: 'Next' };
        case 'open': return { group: 'progress', mark: 'ring', tone: 'idle', word: status.tone === 'work' ? 'Next' : 'Not fixed' };
        case 'fixed':
            // Yak checks its own findings again. A teammate's comment is done once the reply with the commit is posted.
            if (item.source === 'teammate' && item.reply?.status === 'posted') {
                return { group: item.choice === null ? 'done' : 'choices', mark: 'check', tone: 'good', word: 'Fixed' };
            }

            return { group: 'progress', mark: 'check', tone: 'work', word: 'Fixed' };
        case 'wont_fix': return isReplyWaiting(item) ? { group: 'needs_you', mark: 'dot', tone: 'you', word: 'Reply' } : { group: 'done', mark: 'dash', tone: 'idle', word: "Won't fix" };
        case 'left': return { group: item.choice === null ? 'done' : 'choices', mark: 'dash', tone: 'idle', word: 'Left as is' };
        case 'already_fine': return { group: 'done', mark: 'check', tone: 'good', word: 'Already fine' };
        case 'confirmed': return { group: item.choice === null ? 'done' : 'choices', mark: 'check', tone: 'good', word: 'Fixed' };
        case 'withdrawn': return { group: 'done', mark: 'dash', tone: 'idle', word: 'Withdrawn' };
        default: return { group: item.choice === null ? 'done' : 'choices', mark: 'check', tone: 'good', word: '' };
    }
}

/** The first name of a teammate who uses Yak, else the login. */
export function nameOf({ teammates }: Pick<PullRequestReview, 'teammates'>, login: string): string {
    return teammates.find((teammate) => teammate.login.toLowerCase() === login.toLowerCase())?.name ?? login;
}

/** A reply to a teammate that waits for a person to post it. One on Yak's own finding posts by itself. */
export function isReplyWaiting(item: Pick<ReviewTabItem, 'reply' | 'source'>): boolean {
    return item.source === 'teammate' && item.reply !== null && ['ready', 'failed'].includes(item.reply.status);
}

const GROUP_TITLES: Record<ItemGroup, string> = { questions: 'Questions', needs_you: 'Needs you', progress: 'In progress', choices: "Yak's choices", done: 'Done' };

/** The list of items in its groups; empty groups are left out, and what Yak fixes now leads the work in progress. */
export function groupsOf(items: ReviewTabItem[], status: ReviewStatus): { key: ItemGroup; title: string; items: ReviewTabItem[] }[] {
    const rank = (item: ReviewTabItem) => (item.state === 'fixing' ? 0 : item.state === 'fixed' ? 2 : 1);

    return (Object.keys(GROUP_TITLES) as ItemGroup[]).flatMap((key) => {
        const members = items.filter((item) => itemView(item, status).group === key);

        if (key === 'progress') {
            members.sort((a, b) => rank(a) - rank(b));
        }

        const open = members.filter((item) => item.state === 'open' && item.request === null).length;
        const title = key !== 'progress' || status.tone === 'work' || open === 0 ? GROUP_TITLES[key] : open === members.length ? 'Not fixed' : 'Not finished';

        return members.length === 0 ? [] : [{ key, title, items: members }];
    });
}

/** What an item looks like the moment a person presses something, before the server answers. */
export function pressed(item: ReviewTabItem, action: ItemAction, option: string | null, byName: string): Pick<ReviewTabItem, 'state' | 'request'> {
    switch (action) {
        case 'dismiss':
            return { state: 'wont_fix', request: null };
        case 'undo':
            return { state: item.state !== 'queued' ? item.state : item.sha === null ? 'open' : 'confirmed', request: null };
        default:
            return { state: item.state, request: { kind: action === 'revert' || action === 'option' ? action : 'fix', option, byName, canUndo: true } };
    }
}

export type ItemAction = 'fix' | 'dismiss' | 'retry' | 'option' | 'revert' | 'undo';
export type LoopAction = 'fix_all' | 'continue' | 'review';
export type StatusAction = { kind: 'select'; label: string; select: string } | { kind: 'thread'; label: string; threadId: string } | { kind: 'loop'; label: string; action: LoopAction; isDisabled: boolean } | { kind: 'once' } | { kind: 'merge' }
    | { kind: 'assign'; label: string } | { kind: 'ask_to_fix'; label: string } | { kind: 'open_fix'; label: string; url: string; isPullRequest: boolean } | { kind: 'change'; label: string; action: 'ready' | 'update-branch' } | { kind: 'github' };

/** Opens the one fix that covers every failed check. */
function openFix(status: ReviewStatus): Extract<StatusAction, { kind: 'open_fix' }> | null {
    const fixes = fixesOf(status);
    const [fix] = fixes ?? [];

    return fixes?.length !== 1 || fix.url === null || fix.state === 'merged' ? null : { kind: 'open_fix', label: fix.number === null ? 'Open thread' : `Open #${fix.number}`, url: fix.url, isPullRequest: fix.number !== null };
}

/** Lets Yak fix the failed checks in this thread; nothing to press while it updates the branch with a merged fix. */
function fixHere({ review, status }: Pick<ReviewView, 'review' | 'status'>): Extract<StatusAction, { kind: 'ask_to_fix' }> | null {
    const fixes = fixesOf(status);

    if (!review.canAskToFix || fixes?.every(({ state }) => state === 'merged') === true) {
        return null;
    }

    return { kind: 'ask_to_fix', label: fixes !== null ? 'Fix here anyway' : status.blockers.some(({ fix }) => fix !== undefined) ? 'Ask Yak to fix the rest' : 'Ask Yak to fix' };
}

/** The quiet second button beside the one that opens the fix. */
export function fixAnyway(view: ReviewView): Extract<StatusAction, { kind: 'ask_to_fix' }> | null {
    return view.status.key === 'reviewed' && openFix(view.status) !== null ? fixHere(view) : null;
}

/** What a person can do about the first thing that stands before the merge. */
function blockerAction({ review, status }: ReviewView): StatusAction | null {
    switch (status.blockers[0]?.kind) {
        case 'checks': return openFix(status) ?? fixHere({ review, status });
        case 'conflict': return review.canAskToFix ? { kind: 'ask_to_fix', label: 'Ask Yak to fix' } : null;
        case 'draft': return { kind: 'change', label: 'Mark ready', action: 'ready' };
        case 'behind': return { kind: 'change', label: 'Update branch', action: 'update-branch' };
        case 'teammate': return { kind: 'assign', label: status.people.isAsked ? 'Change' : 'Ask again' };
        case 'approval': return status.people.canAssign ? { kind: 'assign', label: 'Assign' } : { kind: 'github' };
        case 'github': return { kind: 'github' };
        default: return null;
    }
}

/** The first question that waits for an answer. */
export function questionOf({ tab }: Pick<ReviewView, 'tab'>): ReviewTabItem | undefined {
    return tab.items.find((item) => item.state === 'decide');
}

/** The item of a key, also when a later review raised the same problem again. */
export function itemOf(items: ReviewTabItem[], key: string | null): ReviewTabItem | undefined {
    return key === null ? undefined : (items.find((item) => item.key === key) ?? items.find((item) => item.earlierKeys.includes(key)));
}

/** The items that Yak stopped at. */
export function notFixedItems({ tab, status }: Pick<ReviewView, 'tab' | 'status'>): ReviewTabItem[] {
    return status.key !== 'needs_you' || status.stop === null ? [] : tab.items.filter((item) => ['open', 'queued', 'held'].includes(item.state) && item.request === null);
}

/** Why an item is not fixed, in one line. */
export function notFixedReason({ tries, foundIn }: Pick<ReviewTabItem, 'tries' | 'foundIn'>): string {
    const last = tries[tries.length - 1];
    const fixes = tries.filter((entry) => entry.outcome === 'fixed').length;

    switch (last?.outcome) {
        case undefined: return `${foundIn.kind === 'deep' ? 'Found by the deep review. ' : foundIn.kind === 'round' && (foundIn.round ?? 1) > 1 ? `New in round ${foundIn.round}. ` : ''}Not tried yet.`;
        case 'fixed': return `Fixed ${fixes === 1 ? 'once' : fixes === 2 ? 'twice' : `${fixes} times`}. ${last.review ?? 'The review found it again.'}`;
        case 'failed': return last.what ?? 'The fix failed.';
        case 'not_pushed': return 'The fix is not on GitHub.';
        default: return last.what ?? 'Yak left it as it is.';
    }
}

/** Lets Yak go on with the items it stopped at. Beside an open question it is the second button. */
export function keepFixing({ review, status }: ReviewView): Extract<StatusAction, { kind: 'loop' }> | null {
    return status.key !== 'needs_you' || status.stop === null || !review.isPrimary || isElsewhere(status) ? null : { kind: 'loop', label: status.stop.reason === 'rounds' ? 'Keep fixing' : 'Try again', action: 'fix_all', isDisabled: false };
}

/**
 * The one thing a person can do about a status, the same on the bar and in the Review tab; null when nothing is asked.
 * The review loop takes presses only from the thread that owns the pull request.
 */
export function actionOf(view: ReviewView, now: number): StatusAction | null {
    const { review, tab, status } = view;
    const needs = tab.items.filter((item) => itemView(item, status).group === 'needs_you');
    const question = questionOf(view);
    const answer = (): StatusAction | null => (question?.question?.threadId == null ? select('Answer', question) : { kind: 'thread', label: 'Answer', threadId: question.question.threadId });
    const select = (label: string, item: ReviewTabItem | undefined): StatusAction | null => (item === undefined ? null : { kind: 'select', label, select: item.key });
    const loop = (action: LoopAction, label: string, isDisabled = false): StatusAction | null => (review.isPrimary ? { kind: 'loop', label, action, isDisabled } : null);

    switch (status.key) {
        case 'reviewing':
        case 'fixing':
        case 'checking': return status.hasOpenQuestion ? answer() : null;
        case 'needs_you':
            if (question !== undefined) {
                return answer();
            }

            // With a question counted, going on is already the second button.
            return status.counts.questions > 0 && keepFixing(view) !== null ? null : (keepFixing(view) ?? select('Open', needs[0]));
        case 'reply': return select('Read reply', needs.find(isReplyWaiting));
        // Only a stop by a person, or feedback nobody started on, can be started here.
        case 'blocked': return status.reason === null || status.reason.startsWith('Stopped by') ? loop('fix_all', status.counts.toFix === 1 ? 'Fix it' : `Fix all ${status.counts.toFix}`) : null;
        case 'paused': return loop('continue', 'Continue', status.at !== null && Date.parse(status.at) > now);
        case 'failed': return loop('review', 'Retry');
        case 'unreviewed_commits':
        case 'not_reviewed': return loop('review', 'Review now');
        case 'skipped':
        case 'off': return review.canReviewOnce || review.reviewOnce?.status === 'pending' ? { kind: 'once' } : null;
        case 'ready': return { kind: 'merge' };
        case 'reviewed': return blockerAction(view);
        default: return null;
    }
}

/** The steps still asked or sent, in the card's order; a withdrawn one is gone. */
export function shownSteps(questions: AddressQuestions | null | undefined): AddressStep[] {
    return (questions?.steps ?? []).filter((step) => step.removedReason === null);
}

/** The next step without a sent answer after this one, from the top again after the last. */
export function nextOpenStep(steps: AddressStep[], afterId: string): AddressStep | null {
    const index = steps.findIndex((step) => step.id === afterId);

    return [...steps.slice(index + 1), ...steps.slice(0, Math.max(0, index))].find((step) => !step.isSent) ?? null;
}

function plural(count: number, one: string, many = `${one}s`): string {
    return `${count} ${count === 1 ? one : many}`;
}

/** The commits Yak pushed after one round and up to the next. */
export function commitsBetween(commits: ReviewTabCommit[], from: ReviewTabRound, to: ReviewTabRound | null): ReviewTabCommit[] {
    return commits.filter((commit) => commit.at > from.at && (to === null || commit.at <= to.at));
}

/** The full sentence of what a round found, for its tooltip and its view. */
export function roundSentence(round: ReviewTabRound): string {
    const { counts } = round;

    if (round.kind === 'deep') {
        return round.state === 'done'
            ? `Proved ${plural(counts.proved, 'finding')}, added ${counts.found} and withdrew ${counts.withdrawn}.`
            : round.state === 'held'
              ? 'Held: it waits for the usage limit. What it proved so far is in the list.'
              : round.state === 'failed'
                ? "Didn't finish. The fast review stands."
                : 'Proving the findings with a test or a trace.';
    }

    const kinds = [
        counts.mustFix > 0 ? `${counts.mustFix} must fix` : null,
        counts.shouldFix > 0 ? `${counts.shouldFix} should fix` : null,
        counts.nits > 0 ? plural(counts.nits, 'nit') : null,
        counts.questions > 0 ? plural(counts.questions, 'question') : null,
    ].filter(Boolean);
    const found = counts.found === 0 ? 'Found nothing to fix.' : `Found ${plural(counts.found, 'item')}: ${kinds.join(', ')}.`;

    return round.number > 1 && counts.confirmed > 0 ? `Confirmed ${plural(counts.confirmed, 'fix', 'fixes')}. ${found}` : found;
}

export type ExcerptLine = { number: number; text: string; isAdded: boolean };

/** A few lines of the new side of a unified diff around one line, or null when the patch does not reach it. */
export function excerptFromPatch(patch: string | null, line: number, around = 2): ExcerptLine[] | null {
    if (patch === null) {
        return null;
    }

    const lines: ExcerptLine[] = [];
    let next = 0;

    patch.split('\n').forEach((raw) => {
        const hunk = raw.match(/^@@ -\d+(?:,\d+)? \+(\d+)(?:,\d+)? @@/);

        if (hunk !== null) {
            next = Number(hunk[1]);

            return;
        }

        if (next === 0 || raw.startsWith('-') || raw.startsWith('\\')) {
            return;
        }

        if (raw.startsWith('+') || raw.startsWith(' ') || raw === '') {
            lines.push({ number: next, text: raw.slice(1), isAdded: raw.startsWith('+') });
            next += 1;
        }
    });

    const shown = lines.filter((entry) => Math.abs(entry.number - line) <= around);

    return shown.some((entry) => entry.number === line) ? shown : null;
}
