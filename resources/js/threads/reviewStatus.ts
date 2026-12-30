export type ReviewStatusKey = 'merged' | 'closed' | 'off' | 'skipped' | 'reviewing' | 'resolving' | 'fixing' | 'checking' | 'deep_waiting' | 'paused' | 'failed' | 'needs_you' | 'reply' | 'blocked' | 'unreviewed_commits' | 'not_reviewed' | 'ready' | 'reviewed';

/** A fix that Yak makes in another thread for a failed check. Mirrors `KnownCiFixData`. `url` is null when the viewer may not open that thread. */
export type KnownCiFix = { state: 'working' | 'open' | 'merged'; number: number | null; url: string | null; /** Yak updates this branch once the fix merges. */ isAwaited: boolean };

/** Where the review of one pull request stands. Mirrors `ReviewStatusData`, which decides it; this file only words it. */
export type ReviewStatus = {
    key: ReviewStatusKey;
    /** idle: nothing to do now. work: Yak works. you: a person's turn. good: it can merge. */
    tone: 'idle' | 'work' | 'you' | 'good';
    counts: { done: number; total: number; questions: number; stuck: number; replies: number; toFix: number; newCommits: number; round: number; /** How many of the total had a fix before that did not work. */ retries: number; /** How many are a fix that a person wants reverted or made another way. */ asked: number };
    at: string | null;
    reason: string | null;
    /** What stands before the merge, the one to act on first. Each failed check is one, with its page on GitHub as `url`, and the `fix` that Yak makes for it in another thread. */
    blockers: { kind: 'checks' | 'conflict' | 'draft' | 'teammate' | 'approval' | 'behind' | 'github' | 'findings' | 'checks_running'; name: string | null; url?: string; fix?: KnownCiFix }[];
    /** Filled once Yak is done; names are first names of people who use Yak. */
    people: { approvedBy: string[]; isAsked: boolean; askedAt: string | null; approvalsNeeded: number | null; canAssign: boolean; replyTo: string[]; isDecline: boolean };
    hasOpenQuestion: boolean;
    /** Why Yak gave up on open items, on how many, and after how many rounds since a person last let it go on. */
    stop: { reason: 'returned' | 'rounds' | 'no_push' | 'failed'; count: number; rounds: number } | null;
};

const plural = (count: number, one: string, many = `${one}s`): string => `${count} ${count === 1 ? one : many}`;

/** Priya. Priya and Sam. Priya, Sam and Ana. */
export function namesOf(names: string[]): string {
    return names.length < 2 ? (names[0] ?? '') : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

/** Who still has to review, by name. */
export function waitingFor({ blockers }: Pick<ReviewStatus, 'blockers'>): string[] {
    return blockers.flatMap(({ kind, name }) => (kind === 'teammate' && name !== null ? [name] : []));
}

/** The failed checks to name beside "CI failed", and how many more there are. Empty when nobody knows which failed. */
export function failedChecks({ blockers }: Pick<ReviewStatus, 'blockers'>): { shown: { name: string; url: string }[]; more: number } {
    const failed = blockers.flatMap(({ kind, name, url }) => (kind === 'checks' && name !== null && url !== undefined ? [{ name, url }] : []));

    return { shown: failed.slice(0, 3), more: Math.max(0, failed.length - 3) };
}

/** The fixes of every failed check, each once; null when nobody fixes one of them. */
export function fixesOf({ blockers }: Pick<ReviewStatus, 'blockers'>): KnownCiFix[] | null {
    const checks = blockers.filter(({ kind }) => kind === 'checks');
    const fixes = checks.flatMap(({ fix }) => fix ?? []);

    return checks[0] !== blockers[0] || fixes.length === 0 || fixes.length < checks.length ? null : fixes.filter((fix, index) => fixes.findIndex(({ number, url }) => number === fix.number && url === fix.url) === index);
}

/** The title when Yak fixes every failed check in another thread. */
export function fixedElsewhereTitle(fixes: KnownCiFix[]): string {
    if (fixes.every(({ state }) => state === 'merged')) {
        return 'Updating this branch';
    }

    const numbers = fixes.flatMap(({ number }) => (number === null ? [] : [`#${number}`]));

    return numbers.length === fixes.length ? `Already fixed in ${namesOf(numbers)}` : fixes.length === 1 ? 'Yak is fixing this in another thread' : 'Yak is fixing these in other threads';
}

/** What stands between a person and the merge when Yak is done. */
function blockedTitle(status: ReviewStatus): string {
    const fixes = fixesOf(status);

    switch (status.blockers[0]?.kind) {
        case 'checks': return fixes === null ? 'CI failed' : fixedElsewhereTitle(fixes);
        case 'conflict': return 'Merge conflict';
        case 'draft': return 'Still a draft';
        case 'teammate': return `Waiting for ${namesOf(waitingFor(status))} to review`;
        case 'approval': return status.people.canAssign ? 'Assign a reviewer' : 'Approval needed';
        case 'behind': return 'Branch is behind';
        case 'github': return 'GitHub blocks the merge';
        case 'checks_running': return 'Waiting for CI';
        default: return 'Checked';
    }
}

/** What a stop with open items is about; `didNotWork` counts fixes that Yak tried and gave up on. */
function stopWords({ stop, counts }: ReviewStatus): { title: string; detail: string | null } {
    const left = `${stop?.count ?? 0} not fixed`;
    const didNotWork = (count: number): string => `${plural(count, 'fix', 'fixes')} did not work`;

    switch (stop?.reason) {
        case 'returned': return { title: `${plural(stop.count, 'fix needs', 'fixes need')} your call`, detail: counts.newCommits > 0 || counts.stuck > stop.count ? null : 'Everything else is fixed and checked' };
        case 'rounds': return { title: left, detail: `Stopped after ${plural(stop.rounds, 'round')}` };
        case 'no_push': return { title: `${plural(stop.count, 'fix is', 'fixes are')} not on GitHub`, detail: `Yak could not push ${stop.count === 1 ? 'it' : 'them'}` };
        case 'failed': return { title: 'Yak stopped while fixing', detail: left };
        default: return { title: didNotWork(counts.stuck), detail: 'Yak tried twice' };
    }
}

/** The open items beside a question: "8 not fixed after 3 rounds". */
function notFixed(status: ReviewStatus): string {
    const { stop } = status;

    switch (stop?.reason) {
        case 'rounds': return `${stop.count} not fixed after ${plural(stop.rounds, 'round')}`;
        case 'failed': return `${stop.count} not fixed`;
        default: return stopWords(status).title;
    }
}

/** Why Yak fixes after a later review: what is new, and what gets another try. */
function fixingWhy({ counts: { total, retries, asked, round } }: ReviewStatus): string | null {
    const added = total - retries - asked;
    const fresh = plural(added, 'new problem');

    if (retries === 0) {
        return round > 1 && added > 0 ? fresh : null;
    }

    return added > 0 ? `${fresh}, and another way for ${retries}` : 'trying another way, because the last fix did not work';
}

function title(status: ReviewStatus): string {
    const { key, counts, people } = status;

    switch (key) {
        case 'merged': return 'Merged';
        case 'closed': return 'Closed';
        case 'reviewing': return counts.newCommits > 0 ? 'Yak is checking the new commits' : 'Yak is checking it';
        case 'resolving': return 'Fixing a merge conflict';
        case 'fixing': return `Fixing ${Math.min(counts.done + 1, counts.total)} of ${counts.total}`;
        case 'checking': return 'Checking the fixes';
        case 'deep_waiting': return 'Deep check waits';
        case 'paused': return 'Paused at the usage limit';
        case 'failed': return 'Yak could not finish its check';
        case 'needs_you': return counts.questions > 0 ? `${plural(counts.questions, 'question')} for you` : stopWords(status).title;
        case 'reply': {
            const to = people.replyTo.length === 1 ? ` to ${people.replyTo[0]}` : '';

            return counts.replies === 1 ? `Check Yak's reply${to}` : `Check ${counts.replies} replies${to}`;
        }
        case 'blocked': return `${counts.toFix} to fix`;
        case 'unreviewed_commits': return 'New commits to check';
        case 'ready': return 'Ready to merge';
        case 'reviewed': return blockedTitle(status);
        default: return 'Not checked yet';
    }
}

/** Whether another thread works on the pull request, so nothing about it can be answered here. `ReviewStatusData` gives this reason. */
export function isElsewhere(status: ReviewStatus): boolean {
    return status.reason === 'In another thread';
}

/** When a reviewer was assigned: just now, the time of today, or the day. */
function assigned(at: string, time: (iso: string) => string): string {
    const age = Date.now() - Date.parse(at);

    return `Assigned ${age < 60_000 ? 'just now' : age < 12 * 3_600_000 ? time(at) : new Date(at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}`;
}

function blockedDetail({ blockers, people }: ReviewStatus, time: (iso: string) => string): string | null {
    switch (blockers[0]?.kind) {
        case 'teammate': return people.askedAt === null ? null : assigned(people.askedAt, time);
        case 'approval': return people.approvalsNeeded === null ? 'GitHub needs an approval' : `GitHub needs ${plural(people.approvalsNeeded, 'approval')}`;
        case 'findings': return 'Findings are still open';
        default: return null;
    }
}

function detail(status: ReviewStatus, time: (iso: string) => string): string | null {
    const { key, counts, at, reason, people } = status;

    if (isElsewhere(status)) {
        return reason;
    }

    const question = status.hasOpenQuestion && key !== 'needs_you' ? `${plural(counts.questions, 'question')} for you` : null;

    switch (key) {
        case 'fixing':
        case 'checking':
        case 'reviewing': return [counts.round > 0 ? `Round ${counts.round}` : null, key === 'fixing' ? fixingWhy(status) : null, question].filter(Boolean).join(' · ') || null;
        case 'deep_waiting': return at === null ? question : `Starts at ${time(at)}`;
        case 'paused': {
            const done = counts.total > 0 ? `${counts.done} of ${counts.total} fixed` : null;

            return at === null ? done : done === null ? `Resets at ${time(at)}` : `${done} · resets at ${time(at)}`;
        }
        case 'needs_you':
            if (counts.stuck > 0) {
                return counts.questions === 0 ? stopWords(status).detail : notFixed(status);
            }

            return counts.total > 0 && counts.done === counts.total ? 'Everything else is fixed and checked' : reason;
        case 'reply': return counts.replies === 1 && people.isDecline && people.replyTo.length === 1 ? `Yak does not want to make a change ${people.replyTo[0]} asked for` : null;
        case 'ready':
            if (people.approvedBy.length > 0) {
                return `Approved by ${namesOf(people.approvedBy)}`;
            }

            if (people.canAssign) {
                return 'No reviewer assigned';
            }

            return counts.total > 0 && counts.round > 0 ? `${plural(counts.total, 'item')} settled in ${plural(counts.round, 'round')}` : null;
        case 'unreviewed_commits': return at === null ? null : `Waiting for the thread to settle · Yak checks at ${time(at)}`;
        case 'reviewed': return blockedDetail(status, time);
        default: return reason;
    }
}

/** The title where there is little room: the pill in the header. */
export function chipText(status: ReviewStatus): string {
    if (status.key === 'reviewed' && status.blockers[0]?.kind === 'teammate') {
        return `Waiting for ${namesOf(waitingFor(status))}`;
    }

    if (status.key === 'reviewed' && status.tone === 'you' && status.blockers[0]?.kind === 'checks') {
        return 'CI failed';
    }

    return status.key === 'reply' && status.counts.replies === 1 && status.people.replyTo.length === 1 ? `Check a reply to ${status.people.replyTo[0]}` : title(status);
}

/** The words of a review status, the same on the header, the bar above the message box and the Feedback tab. */
export function reviewStatusText(status: ReviewStatus, time: (iso: string) => string): { title: string; detail: string | null } {
    return { title: title(status), detail: detail(status, time) };
}
