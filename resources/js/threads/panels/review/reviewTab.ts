import { clockTime, skipText } from '../../../components/threads/reviews/reviewWords.ts';
import type { PullRequestReview, ReviewItemState, ReviewTab, ReviewTabCommit, ReviewTabItem, ReviewTabRound, ThreadReviews } from '@/types/reviews';

/**
 * The rules of the Review tab, the review bar and the Overview's status line, apart from the components so they are
 * tested on their own. Everything reads one pull request at a time: its live review row, what the tab knows of it, and
 * whether Yak is addressing feedback right now.
 */
export type ReviewView = {
    review: PullRequestReview;
    tab: ReviewTab;
    isAddressing: boolean;
    /** How many items Address would take on; 0 when the person cannot address this pull request. */
    addressable: number;
};

/** One view per pull request that has a tab, in the order of the review rows. */
export function viewsOf(reviews: ThreadReviews | undefined): ReviewView[] {
    return (reviews?.pullRequests ?? []).flatMap((review) => {
        const tab = reviews?.tabs?.find((candidate) => candidate.url === review.pullRequest.url);
        const entry = reviews?.address?.pullRequests.find((candidate) => candidate.url === review.pullRequest.url);

        return tab === undefined ? [] : [{ review, tab, isAddressing: reviews?.address?.isAddressing ?? false, addressable: entry?.canAddress === true ? entry.openItems : 0 }];
    });
}

export type Phase = 'closed' | 'none' | 'off' | 'queued' | 'reviewing' | 'stopped' | 'held' | 'deep_running' | 'stale' | 'decide' | 'working' | 'before' | 'waiting' | 'ready';

export type Tone = 'accent' | 'info' | 'ok' | 'warn' | 'fail' | 'muted';

/** The one mark in a queue row's icon column. */
export type Mark = 'decide' | 'idle' | 'ring' | 'check' | 'dash' | 'warn';

const SETTLED: ReviewItemState[] = ['confirmed', 'decided', 'left', 'wont_fix', 'withdrawn'];
const IN_HAND: ReviewItemState[] = ['queued', 'fixing', 'fixed'];

export type Counts = { total: number; decide: number; open: number; fixing: number; held: number; settled: number; yak: number };

export function countsOf(items: ReviewTabItem[]): Counts {
    const count = (states: ReviewItemState[]) => items.filter((item) => states.includes(item.state)).length;
    const decide = count(['decide']);

    return { total: items.length, decide, open: count(['open']), fixing: count(IN_HAND), held: count(['held']), settled: count(SETTLED), yak: items.length - decide };
}

const STATUS: Record<ReviewItemState, { mark: Mark; words: string; tone: Tone }> = {
    decide: { mark: 'decide', words: 'Needs your decision', tone: 'accent' },
    open: { mark: 'idle', words: 'Yak can fix this', tone: 'muted' },
    queued: { mark: 'ring', words: 'Queued for Yak', tone: 'info' },
    fixing: { mark: 'ring', words: 'Fixing', tone: 'info' },
    fixed: { mark: 'ring', words: 'Fixed, check pending', tone: 'info' },
    confirmed: { mark: 'check', words: 'Fixed and confirmed', tone: 'muted' },
    decided: { mark: 'check', words: 'Decided', tone: 'muted' },
    left: { mark: 'dash', words: 'Left as is', tone: 'muted' },
    wont_fix: { mark: 'dash', words: "Won't fix", tone: 'muted' },
    withdrawn: { mark: 'dash', words: 'Withdrawn', tone: 'muted' },
    held: { mark: 'warn', words: "Held: the fix didn't pass", tone: 'warn' },
};

/** The one status signal of an item: a mark and a few words. */
export function statusOf(item: Pick<ReviewTabItem, 'state'>, isQuick = false): { mark: Mark; words: string; tone: Tone } {
    return item.state === 'open' && isQuick ? { ...STATUS.open, words: 'Suggested fix' } : STATUS[item.state];
}

/** Items that need the person first; then everything Yak handles, the work in hand first and the settled ones last. */
export function queueOf(items: ReviewTabItem[]): { needsYou: ReviewTabItem[]; yak: ReviewTabItem[] } {
    const rank = (item: ReviewTabItem) => (IN_HAND.includes(item.state) ? 0 : item.state === 'open' || item.state === 'held' ? 1 : 2);

    return {
        needsYou: items.filter((item) => item.state === 'decide'),
        yak: items.filter((item) => item.state !== 'decide').sort((a, b) => rank(a) - rank(b)),
    };
}

/** The one line under the folded "Yak is handling" group. */
export function yakGroupText(phase: Phase, counts: Counts): { title: string; sub: string } {
    const title = phase === 'before' ? `Yak can handle ${counts.yak}` : phase === 'ready' || phase === 'waiting' ? `Yak handled ${counts.yak}` : `Yak is handling ${counts.yak}`;
    const sub = [
        counts.fixing > 0 ? `${counts.fixing} being fixed` : null,
        counts.held > 0 ? `${counts.held} held` : null,
        counts.settled > 0 ? `${counts.settled} settled` : null,
        counts.open > 0 ? `${counts.open} not started` : null,
    ].filter((part) => part !== null).join(' · ');

    return { title, sub };
}

export type ReadyCheck = { key: string; isDone: boolean; text: string; aux: string };

/** The ready-to-merge list: every item settled, fixes confirmed, teammates' approvals, checks. */
export function readyChecks(view: ReviewView): ReadyCheck[] {
    const { review, tab } = view;
    const counts = countsOf(tab.items);
    const latest = [...tab.rounds].reverse().find((round) => round.kind === 'round');
    const checks: ReadyCheck[] = [
        { key: 'items', isDone: counts.settled === counts.total, text: 'Every item settled', aux: `${counts.settled} of ${counts.total}` },
        { key: 'confirmed', isDone: counts.fixing === 0 && !review.isBehindHead && review.state === 'reviewed', text: 'Fixes confirmed by Yak', aux: latest === undefined ? '' : `round ${latest.number}` },
    ];

    review.teammates.forEach((teammate) => {
        if (teammate.state === 'approved') {
            checks.push({ key: `teammate-${teammate.login}`, isDone: true, text: `${teammate.login} approved`, aux: 'on GitHub' });
        } else if (teammate.state === 'requested' || teammate.state === 'changes_requested') {
            checks.push({ key: `teammate-${teammate.login}`, isDone: false, text: `Waiting for ${teammate.login}'s review`, aux: teammate.state === 'requested' ? 'requested' : 'asked for changes' });
        }
    });

    if (tab.checks.state !== 'none') {
        const aux = tab.checks.total > 0 ? `${tab.checks.passed} of ${tab.checks.total}` : '';
        checks.push({ key: 'checks', isDone: tab.checks.state === 'passed', text: tab.checks.state === 'passed' ? 'Checks passed' : tab.checks.state === 'running' ? 'Checks running' : 'Checks failed', aux });
    }

    return checks;
}

export function phaseOf(view: ReviewView): Phase {
    const { review, tab, isAddressing } = view;
    const counts = countsOf(tab.items);

    if (review.pullRequest.state !== 'open') {
        return 'closed';
    }

    switch (review.state) {
        case 'off':
        case 'skipped':
            return 'off';
        case 'none':
            return 'none';
        case 'queued':
            return 'queued';
        case 'reviewing':
            return 'reviewing';
        case 'failed':
            return 'stopped';
        case 'deep_held':
            return counts.decide > 0 ? 'decide' : 'held';
        case 'stale':
            return counts.decide > 0 ? 'decide' : 'stale';
        default:
            break;
    }

    if (counts.decide > 0) {
        return 'decide';
    }

    if (isAddressing || counts.fixing > 0) {
        return 'working';
    }

    if (review.state === 'deep_running') {
        return 'deep_running';
    }

    if (counts.open > 0 || counts.held > 0) {
        return 'before';
    }

    return readyChecks(view).every((check) => check.isDone) ? 'ready' : 'waiting';
}

function plural(count: number, one: string, many = `${one}s`): string {
    return `${count} ${count === 1 ? one : many}`;
}

function nextRound(view: ReviewView): number {
    return view.review.round + 1;
}

function firstWaiting(view: ReviewView): string | null {
    return readyChecks(view).find((check) => !check.isDone)?.text ?? null;
}

/** The Review tab's headline and its one quiet sub-line. */
export function headlineOf(view: ReviewView): { title: string; sub: string; tone: Tone } {
    const { review } = view;
    const counts = countsOf(view.tab.items);
    const verdict = review.verdict ?? 'Reviewed';

    switch (phaseOf(view)) {
        case 'closed':
            return { title: review.pullRequest.state === 'merged' ? 'Merged' : 'Closed', sub: [counts.total > 0 ? `${plural(counts.settled, 'item')} settled` : null, review.round > 0 ? plural(view.tab.rounds.filter((entry) => entry.kind === 'round').length, 'round') : 'Not reviewed'].filter(Boolean).join(' · '), tone: 'muted' };
        case 'off':
            return { title: 'Not reviewed', sub: review.state === 'off' ? 'Reviews are off for this repository' : skipText(review.skip?.code ?? '', review.skip?.reason ?? 'not reviewed'), tone: 'muted' };
        case 'none':
            return { title: 'Not reviewed yet', sub: 'Yak reviews the pull request once it is open', tone: 'muted' };
        case 'queued':
            return { title: 'Review queued', sub: 'Nothing needs you', tone: 'muted' };
        case 'reviewing':
            return { title: review.round === 0 ? `Yak is reviewing #${review.pullRequest.number}` : `Round ${nextRound(view)} is checking Yak's fixes`, sub: review.startedAt === null ? 'Nothing needs you' : `Started ${clockTime(review.startedAt)}`, tone: 'info' };
        case 'stopped':
            return review.failure?.kind === 'usage_limit'
                ? { title: 'Stopped at the usage limit', sub: review.failure.resetsAt === null ? "Yak won't retry on its own" : `Resets at ${clockTime(review.failure.resetsAt)}`, tone: 'warn' }
                : { title: 'Review failed', sub: 'Nothing was lost', tone: 'fail' };
        case 'held':
            return { title: review.deep?.percent !== null && review.deep?.percent !== undefined ? `Deep review held at ${review.deep.percent}%` : 'Deep review held', sub: review.deep?.heldUntil ? `What it proved is kept · starts at ${clockTime(review.deep.heldUntil)}` : 'What it proved is kept', tone: 'warn' };
        case 'deep_running':
            return { title: 'Deep review is running', sub: `${plural(counts.total, 'item')} so far · Nothing needs you`, tone: 'info' };
        case 'stale':
            return { title: 'Out of date', sub: review.round > 0 ? `New commits since round ${review.round}` : 'New commits since the review', tone: 'muted' };
        case 'decide':
            return { title: `${plural(counts.decide, 'decision')} need${counts.decide === 1 ? 's' : ''} you`, sub: [counts.yak > 0 ? `Yak is handling the other ${counts.yak}` : null, verdict].filter(Boolean).join(' · '), tone: 'accent' };
        case 'working':
            return { title: 'Nothing needs you', sub: [`Yak is fixing ${plural(counts.fixing, 'item')}`, counts.settled > 0 ? `${counts.settled} settled` : null].filter(Boolean).join(' · '), tone: 'info' };
        case 'before':
            return { title: `Review found ${plural(counts.total, 'item')}`, sub: [verdict, review.tier === null ? null : `${review.tier.level === 'quick' ? 'Quick' : 'Careful'} review`].filter(Boolean).join(' · '), tone: 'accent' };
        case 'waiting':
            return counts.total === 0 ? { title: 'Looks good', sub: ['Nothing to fix', firstWaiting(view)].filter(Boolean).join(' · '), tone: 'ok' } : { title: 'Every item settled', sub: firstWaiting(view) ?? '', tone: 'muted' };
        case 'ready':
            if (counts.total === 0) {
                return { title: 'Looks good', sub: `Nothing to fix · round ${review.round}`, tone: 'ok' };
            }

            return { title: 'Ready to merge', sub: [verdict, ...review.teammates.filter((teammate) => teammate.state === 'approved').map((teammate) => `${teammate.login} approved`), view.tab.checks.state === 'passed' ? 'checks passed' : null].filter(Boolean).join(' · '), tone: 'ok' };
    }
}

export type BarAction = { kind: 'address'; label: string } | { kind: 'answer'; label: string } | { kind: 'apply'; label: string } | { kind: 'retry'; label: string; disabledUntil: string | null } | { kind: 'review_again'; label: string } | { kind: 'merge'; label: string };

/** The review bar: one sentence (its lead in bold), one quiet line, and at most one primary action. */
export function barOf(view: ReviewView, now: number = Date.now()): { lead: string; rest: string; sub: string; tone: Tone; action: BarAction | null; isTinted: boolean } {
    const { review } = view;
    const counts = countsOf(view.tab.items);
    const phase = phaseOf(view);
    const isQuick = review.tier?.level === 'quick';

    switch (phase) {
        case 'decide':
            return { lead: `${plural(counts.decide, 'decision')} need${counts.decide === 1 ? 's' : ''} you.`, rest: counts.yak > 0 ? `Yak is handling the other ${counts.yak}.` : '', sub: `Round ${nextRound(view)} starts by itself once the fixes are pushed`, tone: 'accent', action: { kind: 'answer', label: `Answer ${plural(counts.decide, 'decision')}` }, isTinted: false };
        case 'before': {
            const action: BarAction | null = view.addressable === 0 ? null : isQuick ? { kind: 'apply', label: 'Apply' } : { kind: 'address', label: `Address ${plural(view.addressable, 'item')}` };

            return { lead: `Review found ${plural(counts.total, 'item')}.`, rest: isQuick ? 'Small fixes, safe to apply in one turn.' : 'Yak fixes what the code settles and asks you the rest.', sub: [review.verdict, review.tier === null ? null : `${isQuick ? 'Quick' : 'Careful'} review`].filter(Boolean).join(' · '), tone: 'accent', action, isTinted: false };
        }
        case 'working':
            return { lead: 'Nothing needs you.', rest: `Yak is fixing ${plural(counts.fixing, 'item')}; round ${nextRound(view)} checks them next.`, sub: counts.settled > 0 ? `${counts.settled} already settled` : '', tone: 'info', action: null, isTinted: false };
        case 'queued':
            return { lead: review.round === 0 ? `Review of #${review.pullRequest.number} queued.` : `Round ${nextRound(view)} queued.`, rest: '', sub: '', tone: 'muted', action: null, isTinted: false };
        case 'reviewing':
            return { lead: review.round === 0 ? `Yak is reviewing #${review.pullRequest.number}.` : `Round ${nextRound(view)} is checking Yak's fixes.`, rest: '', sub: review.startedAt === null ? 'Nothing needs you' : `Started ${clockTime(review.startedAt)}`, tone: 'info', action: null, isTinted: false };
        case 'deep_running':
            return { lead: 'Deep review is running.', rest: 'It proves findings before anyone acts on them.', sub: 'Nothing needs you', tone: 'info', action: null, isTinted: false };
        case 'stopped': {
            if (review.failure?.kind === 'usage_limit') {
                const resetsAt = review.failure.resetsAt;
                const isLocked = resetsAt !== null && Date.parse(resetsAt) > now;

                return { lead: 'Review stopped at the usage limit.', rest: '', sub: resetsAt === null ? "Yak won't retry on its own." : '', tone: 'warn', action: review.canRequestReview ? { kind: 'retry', label: isLocked ? `Retry at ${clockTime(resetsAt)}` : 'Retry review', disabledUntil: isLocked ? resetsAt : null } : null, isTinted: true };
            }

            return { lead: `Review of #${review.pullRequest.number} failed.`, rest: '', sub: '', tone: 'fail', action: review.canRequestReview ? { kind: 'retry', label: 'Retry review', disabledUntil: null } : null, isTinted: true };
        }
        case 'held':
            return { lead: headlineOf(view).title + '.', rest: '', sub: review.deep?.heldUntil ? `Starts by itself at ${clockTime(review.deep.heldUntil)}` : 'It starts by itself once the account has room', tone: 'warn', action: null, isTinted: true };
        case 'stale':
            return { lead: 'New commits since the review.', rest: '', sub: '', tone: 'muted', action: review.canRequestReview ? { kind: 'review_again', label: 'Review again' } : null, isTinted: false };
        case 'ready':
            if (counts.total === 0) {
                return { lead: 'Looks good.', rest: view.tab.checks.state === 'passed' ? 'Nothing to fix, checks passed.' : 'Nothing to fix.', sub: '', tone: 'ok', action: { kind: 'merge', label: 'Merge' }, isTinted: true };
            }

            return { lead: 'Ready to merge.', rest: [counts.total > 0 ? `All ${plural(counts.total, 'item')} settled` : null, counts.total > 0 ? 'fixes confirmed' : 'nothing to fix', ...review.teammates.filter((teammate) => teammate.state === 'approved').map((teammate) => `${teammate.login} approved`), view.tab.checks.state === 'passed' ? 'checks passed' : null].filter(Boolean).join(', ') + '.', sub: plural(view.tab.rounds.filter((round) => round.kind === 'round').length, 'review round'), tone: 'ok', action: { kind: 'merge', label: 'Merge' }, isTinted: true };
        case 'waiting':
            return { lead: "Yak's review is clean.", rest: firstWaiting(view) === null ? '' : `${firstWaiting(view)}.`, sub: '', tone: 'muted', action: null, isTinted: false };
        default:
            return { lead: '', rest: '', sub: '', tone: 'muted', action: null, isTinted: false };
    }
}

/** Whether the thread's review bar shows for this pull request at all. */
export function hasBar(view: ReviewView): boolean {
    return !['none', 'off', 'closed'].includes(phaseOf(view)) && view.review.isPrimary;
}

const PHASE_ORDER: Phase[] = ['decide', 'stopped', 'before', 'stale', 'held', 'working', 'reviewing', 'queued', 'deep_running', 'waiting', 'ready', 'none', 'off', 'closed'];

/** The pull request the bar speaks about on a thread with several: the one that needs the person most. */
export function focusOf(views: ReviewView[]): ReviewView | null {
    const shown = views.filter(hasBar);

    return shown.sort((a, b) => PHASE_ORDER.indexOf(phaseOf(a)) - PHASE_ORDER.indexOf(phaseOf(b)))[0] ?? null;
}

/** The Overview's line for a pull request: a dot and a few words. */
export function statusLineOf(view: ReviewView): { words: string; tone: Tone } {
    const counts = countsOf(view.tab.items);
    const { review } = view;

    switch (phaseOf(view)) {
        case 'decide':
            return { words: `${plural(counts.decide, 'decision')} need${counts.decide === 1 ? 's' : ''} you`, tone: 'accent' };
        case 'before':
            return { words: `${plural(counts.total, 'item')}, not started`, tone: 'muted' };
        case 'working':
            return { words: `Yak is fixing ${counts.fixing}`, tone: 'info' };
        case 'reviewing':
            return { words: review.round === 0 ? 'Reviewing' : `Round ${nextRound(view)} is checking`, tone: 'info' };
        case 'queued':
            return { words: 'Review queued', tone: 'muted' };
        case 'deep_running':
            return { words: 'Deep review running', tone: 'info' };
        case 'stopped':
            return review.failure?.kind === 'usage_limit' && review.failure.resetsAt !== null ? { words: `Stopped until ${clockTime(review.failure.resetsAt)}`, tone: 'warn' } : { words: 'Review failed', tone: 'fail' };
        case 'held':
            return { words: review.deep?.percent ? `Held at ${review.deep.percent}%` : 'Deep review held', tone: 'warn' };
        case 'stale':
            return { words: 'Out of date', tone: 'muted' };
        case 'ready':
            return { words: counts.total === 0 ? 'Looks good' : 'Ready to merge', tone: 'ok' };
        case 'waiting':
            return { words: firstWaiting(view) ?? 'Looks good', tone: 'ok' };
        case 'off':
            return { words: review.state === 'off' ? 'Reviews off' : review.pullRequest.isDraft || review.skip?.code === 'draft' ? 'Waits for ready for review' : `Skipped · ${SKIP_WORDS[review.skip?.code ?? ''] ?? 'not reviewed'}`, tone: 'muted' };
        case 'none':
            return { words: review.pullRequest.isDraft ? 'Waits for ready for review' : 'Not reviewed yet', tone: 'muted' };
        case 'closed':
            return { words: review.pullRequest.state === 'merged' ? 'Merged' : 'Closed', tone: 'muted' };
    }
}

const SKIP_WORDS: Record<string, string> = { fork: 'fork', author_not_allowed: 'outside author', bot_in_public_repository: 'bot', yak_authored_self_review_off: 'self-review off', repository_inactive: 'repository inactive' };

export type TabEmpty = { art: 'mascot' | 'off' | 'draft'; title: string; sub: string; tip: { title: string; text: string }; turnOn: { label: string; url: string } | null };

const SKIP_TITLES: Record<string, string> = {
    fork: 'opened from a fork',
    author_not_allowed: 'opened by someone outside the team',
    bot_in_public_repository: 'opened by a bot in a public repository',
    repository_inactive: 'the repository is not active in Yak',
};

/** What the Review tab says while there is no review to show: queued, reviews off, a draft, or a skipped pull request. */
export function emptyOf(view: ReviewView): TabEmpty | null {
    const { review } = view;
    const number = `#${review.pullRequest.number}`;
    const phase = phaseOf(view);
    const isDraft = review.pullRequest.isDraft || review.skip?.code === 'draft';

    if (phase === 'queued' && view.tab.rounds.length === 0) {
        return { art: 'mascot', title: 'Review starts in a moment', sub: `Yak reviews ${number} as soon as it's free.`, tip: { title: 'Queued', text: 'Waiting for a free slot on the account. Nothing needs you.' }, turnOn: null };
    }

    if (review.state === 'off' && phase === 'off') {
        return { art: 'off', title: `Reviews are off for ${review.pullRequest.repo.split('/').pop()}`, sub: '', tip: { title: 'Reviews are off', text: 'Set per repository in Settings. “Review this PR once” doesn’t change the setting.' }, turnOn: review.settingsUrl === null ? null : { label: 'Turn on reviews', url: review.settingsUrl } };
    }

    if ((phase === 'off' || phase === 'none') && isDraft) {
        return { art: 'draft', title: `Review starts when ${number} is ready`, sub: '', tip: { title: 'Drafts aren’t reviewed', text: 'The review starts by itself when the pull request is marked ready.' }, turnOn: null };
    }

    if (phase !== 'off') {
        return null;
    }

    if (review.skip?.code === 'yak_authored_self_review_off') {
        return { art: 'mascot', title: `Not reviewed: Yak opened ${number}`, sub: '', tip: { title: 'Self-review is off', text: 'Yak opened this pull request, and Yak is set not to review its own pull requests.' }, turnOn: review.settingsUrl === null ? null : { label: 'Turn on self-review', url: review.settingsUrl } };
    }

    return { art: 'off', title: `Not reviewed: ${SKIP_TITLES[review.skip?.code ?? ''] ?? review.skip?.reason ?? 'skipped'}`, sub: '', tip: { title: 'Why skipped', text: 'Pull requests from forks, or by authors outside the team, are not reviewed on their own. Anyone with write access can start one.' }, turnOn: null };
}

/** The dock tab's badge: how many decisions need the person, or a check when every pull request is ready. */
export function tabBadgeOf(views: ReviewView[]): { kind: 'count'; count: number } | { kind: 'ready' } | { kind: 'alert' } | null {
    const decide = views.reduce((sum, view) => sum + countsOf(view.tab.items).decide, 0);

    if (decide > 0) {
        return { kind: 'count', count: decide };
    }

    const phases = views.map(phaseOf);

    if (phases.some((phase) => phase === 'stopped' || phase === 'held')) {
        return { kind: 'alert' };
    }

    return phases.length > 0 && phases.every((phase) => phase === 'ready') ? { kind: 'ready' } : null;
}

export type MeterSegment = { key: 'settled' | 'fixing' | 'decide' | 'held' | 'open'; count: number; label: string };

/** The thin progress meter, in reading order; empty parts are left out. */
export function meterOf(items: ReviewTabItem[]): MeterSegment[] {
    const counts = countsOf(items);

    return ([
        { key: 'settled', count: counts.settled, label: 'Settled' },
        { key: 'fixing', count: counts.fixing, label: 'Yak is fixing' },
        { key: 'decide', count: counts.decide, label: 'Need your decision' },
        { key: 'held', count: counts.held, label: 'Held' },
        { key: 'open', count: counts.open, label: 'Not started' },
    ] satisfies MeterSegment[]).filter((segment) => segment.count > 0);
}

export type TimelineNode = { type: 'node'; key: string; label: string; dot: 'done' | 'cur' | 'ok' | 'run' | 'warn' | 'fail' | 'fut'; isCurrent: boolean; round: ReviewTabRound | null };
export type TimelineLink = { type: 'link'; key: string; style: 'done' | 'fut' | 'prog' | 'warn'; tip: { title: string; sub: string } | null; compare: { from: string; to: string } | null };

/** The commits Yak pushed after one round and up to the next. */
export function commitsBetween(commits: ReviewTabCommit[], from: ReviewTabRound, to: ReviewTabRound | null): ReviewTabCommit[] {
    return commits.filter((commit) => commit.at > from.at && (to === null || commit.at <= to.at));
}

function roundLabel(round: ReviewTabRound, review: PullRequestReview): string {
    if (round.kind === 'deep') {
        return round.state === 'held' && review.deep?.percent ? `Deep review · ${review.deep.percent}%` : 'Deep review';
    }

    return `Round ${round.number}`;
}

/** The one-line round timeline: finished rounds, the current one, and what comes next. */
export function timelineOf(view: ReviewView): (TimelineNode | TimelineLink)[] {
    const { review, tab } = view;
    const phase = phaseOf(view);
    const rounds = tab.rounds;
    const parts: (TimelineNode | TimelineLink)[] = [];
    const last = rounds.length - 1;
    const hasNext = ['decide', 'working', 'before', 'stale', 'reviewing', 'stopped'].includes(phase) && rounds.length > 0;

    if (rounds.length === 0 && phase === 'queued') {
        return [{ type: 'node', key: 'next', label: 'Round 1', dot: 'fut', isCurrent: false, round: null }];
    }

    rounds.forEach((round, index) => {
        if (index > 0) {
            const before = rounds[index - 1];
            const commits = commitsBetween(tab.commits, before, round);
            parts.push({
                type: 'link',
                key: `link-${round.key}`,
                style: 'done',
                tip: commits.length > 0 ? { title: `${plural(commits.length, 'commit')} by Yak`, sub: `Between ${roundLabel(before, review).toLowerCase()} and ${roundLabel(round, review).toLowerCase()}` } : null,
                compare: commits.length > 0 && round.kind === 'round' ? { from: before.key, to: round.key } : null,
            });
        }

        const isCurrent = index === last && !hasNext;
        const dot = round.state === 'running' ? 'run' : round.state === 'held' ? 'warn' : round.state === 'failed' ? 'fail' : isCurrent ? (phase === 'ready' ? 'ok' : 'cur') : 'done';
        parts.push({ type: 'node', key: round.key, label: roundLabel(round, review), dot, isCurrent: isCurrent || round.state === 'running' || round.state === 'held', round });
    });

    if (!hasNext) {
        return parts;
    }

    const next = `Round ${nextRound(view)}`;
    const lastRound = rounds[last];
    const pushed = commitsBetween(tab.commits, lastRound, null).length;

    if (phase === 'reviewing' || phase === 'stopped') {
        parts.push({ type: 'link', key: 'link-next', style: 'done', tip: pushed > 0 ? { title: `${plural(pushed, 'commit')} by Yak`, sub: `Since ${roundLabel(lastRound, review).toLowerCase()}` } : null, compare: null });
        parts.push({ type: 'node', key: 'next', label: phase === 'reviewing' ? `${next} · checking` : `${next} · stopped`, dot: phase === 'reviewing' ? 'run' : review.failure?.kind === 'usage_limit' ? 'warn' : 'fail', isCurrent: true, round: null });
    } else if (phase === 'stale') {
        parts.push({ type: 'link', key: 'link-next', style: 'warn', tip: { title: 'New commits', sub: 'Pushed after the review' }, compare: null });
        parts.push({ type: 'node', key: 'next', label: 'Review again', dot: 'fut', isCurrent: false, round: null });
    } else if (phase === 'before') {
        parts.push({ type: 'link', key: 'link-next', style: 'fut', tip: { title: 'Not started', sub: 'Starts when you address the review' }, compare: null });
        parts.push({ type: 'node', key: 'next', label: next, dot: 'fut', isCurrent: false, round: null });
    } else {
        parts.push({ type: 'link', key: 'link-next', style: 'prog', tip: { title: 'Yak is fixing', sub: `${next} starts by itself once the fixes are pushed` }, compare: null });
        parts.push({ type: 'node', key: 'next', label: next, dot: 'fut', isCurrent: false, round: null });
    }

    return parts;
}

/** What a round did, in one line for the round table and the node's tooltip. */
export function roundOutcome(round: ReviewTabRound): string {
    const { counts } = round;

    if (round.kind === 'deep') {
        if (round.state === 'held') {
            return 'held';
        }
        if (round.state === 'running') {
            return 'running';
        }

        return [counts.proved > 0 ? `${counts.proved} proved` : null, counts.found > 0 ? `${counts.found} new` : null, counts.withdrawn > 0 ? `${counts.withdrawn} withdrawn` : null].filter(Boolean).join(' · ') || 'nothing new';
    }

    if (round.number > 1) {
        return [counts.confirmed > 0 ? `${counts.confirmed} confirmed` : null, counts.found > 0 ? `${counts.found} new` : null].filter(Boolean).join(' · ') || 'Clean';
    }

    return counts.found === 0 ? 'Clean' : `${counts.found} found`;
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

/** The message that asks Yak to act on one item, as the person's own message. */
export function itemMessage(kind: 'fix' | 'fix_anyway' | 'dont_fix', item: Pick<ReviewTabItem, 'key' | 'file' | 'line' | 'sentence'>, note = ''): string {
    const place = item.file === null ? item.key : `${item.key} (${item.file}${item.line === null ? '' : `:${item.line}`})`;
    const extra = note.trim() === '' ? '' : ` ${note.trim()}`;

    switch (kind) {
        case 'fix':
            return `Fix ${place}: ${item.sentence}${extra}`;
        case 'fix_anyway':
            return `Fix ${place} anyway: ${item.sentence}${extra}`;
        case 'dont_fix':
            return `Don't fix ${place}; mark it won't fix and reply on GitHub.${extra}`;
    }
}
