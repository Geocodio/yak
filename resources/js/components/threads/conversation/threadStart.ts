import type { SetupStep, ThreadEventState } from '@/types/thread-events';

export type SetupStepState = 'done' | 'current' | 'upcoming';

export type SetupStepView = { key: SetupStep; label: string; state: SetupStepState; durationMs: number | null };

export type ThreadSetup = {
    steps: SetupStepView[];
    /** The label of the step in progress; null once Claude answered. */
    current: string | null;
    startedAt: string | null;
    /** How long the setup took, from the sandbox step to Claude's first line; null while it runs or when the events do not say. */
    readyMs: number | null;
    /** The thread's own branch, once the checkout named it. */
    branch: string | null;
};

const ORDER: SetupStep[] = ['sandbox', 'checkout', 'agent'];

/** A request sent this long before the sandbox step counts as the start of the setup; an older one waited for something else first. */
const REQUEST_START_WINDOW_MS = 30_000;

function stepLabels(base: string | null, branch: string | null): Record<SetupStep, { current: string; done: string }> {
    return {
        sandbox: { current: 'Starting a sandbox', done: 'Sandbox ready' },
        checkout: { current: base === null ? 'Checking out the code' : `Checking out ${base}`, done: branch === null ? 'Code checked out' : `On ${branch}` },
        agent: { current: 'Claude is reading your request', done: 'Claude answered' },
    };
}

/**
 * The setup of a thread's first turn: which step runs and which are done. The server marks the start of each step;
 * without its events the request tells: unread, the sandbox is starting; read, Claude has it. A retried setup starts
 * again at its last sandbox step.
 */
export function threadSetup({ events, requestSentAt, isRequestRead, isAnswered, answeredAt, fallbackBranch }: {
    events: ThreadEventState['setup'];
    requestSentAt: string | null;
    isRequestRead: boolean;
    /** Claude has written its first line; `answeredAt` is when, if the feed says. */
    isAnswered: boolean;
    answeredAt: string | null;
    fallbackBranch: string | null;
}): ThreadSetup {
    const lastStart = events.map((event) => event.data.step).lastIndexOf('sandbox');
    const attempt = lastStart === -1 ? [] : events.slice(lastStart);
    const latest = (step: SetupStep) => [...attempt].reverse().find((event) => event.data.step === step);
    const startOf = (step: SetupStep): string | null => latest(step)?.at ?? null;
    const base = latest('checkout')?.data.branch ?? null;
    const branch = latest('agent')?.data.branch ?? fallbackBranch;
    const labels = stepLabels(base, branch);
    // A workspace checks nothing out: once Claude has the request without a checkout, there is no such step.
    const order = latest('agent') !== undefined && latest('checkout') === undefined ? ORDER.filter((step) => step !== 'checkout') : ORDER;
    const reached = attempt.length === 0 ? (isRequestRead ? order.length - 1 : 0) : Math.max(...attempt.map((event) => order.indexOf(event.data.step)));
    const currentIndex = isAnswered ? order.length : reached;
    const sandboxAt = startOf('sandbox');
    const sentMs = requestSentAt === null ? Number.NaN : Date.parse(requestSentAt);
    // The clock starts with the request when the sandbox step followed it closely; the ready time measures the setup itself.
    const startedAt = sandboxAt === null ? requestSentAt : sentMs <= Date.parse(sandboxAt) && Date.parse(sandboxAt) - sentMs < REQUEST_START_WINDOW_MS ? requestSentAt : sandboxAt;

    const steps = order.map((key, index): SetupStepView => {
        const state: SetupStepState = index < currentIndex ? 'done' : index === currentIndex ? 'current' : 'upcoming';
        const began = startOf(key);
        const ended = index + 1 < order.length ? startOf(order[index + 1]) : answeredAt;

        return { key, label: labels[key][state === 'done' ? 'done' : 'current'], state, durationMs: state === 'done' && began !== null && ended !== null ? Math.max(0, Date.parse(ended) - Date.parse(began)) : null };
    });

    return {
        steps,
        current: isAnswered ? null : labels[order[currentIndex]].current,
        startedAt,
        readyMs: answeredAt !== null && sandboxAt !== null ? Math.max(0, Date.parse(answeredAt) - Date.parse(sandboxAt)) : null,
        branch,
    };
}

/** A message sent less than this ago shows no row yet, so a fast start never flashes one. */
export const WAITING_ROW_AFTER_SENT_MS = 500;

export type WaitingView = { kind: 'setup' } | { kind: 'sent'; since: string | null } | { kind: 'queued' | 'waking' | 'thinking'; since: string | null } | null;

/**
 * What says that Yak has the message before anything else shows:
 * - the setup band while the thread's first turn starts and Claude has said nothing yet;
 * - "Queued" only while a turn that began before the message still runs;
 * - nothing in the first moment after a message was sent;
 * - "Waking the sandbox" when a reply waits on a sleeping sandbox;
 * - "Thinking…" while the turn runs with no live step on screen.
 * Cards that explain a real wait (no account slot, no sandbox capacity) and sending rows speak for themselves.
 */
export function waitingView({ hasEntries, pending, hasAnswer, isOpeningRequest = true, working, isQueued, otherwiseShown, isLive, runningSince, sandboxState, lastPersonSentAt, now }: {
    hasEntries: boolean;
    /** The person's unread message when it is the newest entry. */
    pending: { sentAt: string | null } | null;
    /** Claude has written something in this thread. */
    hasAnswer: boolean;
    /** The person has sent only the opening request, so a wait is the thread's first setup. */
    isOpeningRequest?: boolean;
    working: boolean;
    isQueued: boolean;
    otherwiseShown: boolean;
    /** A live step, a streaming block or a running tool is on screen. */
    isLive: boolean;
    /** When the active turn began; null with none. */
    runningSince: string | null;
    sandboxState: string | null;
    lastPersonSentAt: string | null;
    now: number;
}): WaitingView {
    if (otherwiseShown || !hasEntries) {
        return null;
    }
    if (!hasAnswer && isOpeningRequest && (pending !== null || working || isQueued)) {
        return { kind: 'setup' };
    }
    if (pending !== null) {
        const sent = pending.sentAt === null ? Number.NaN : Date.parse(pending.sentAt);

        if (runningSince !== null && Date.parse(runningSince) < sent) {
            return { kind: 'queued', since: pending.sentAt };
        }
        // A send time ahead of this computer's clock says nothing about the wait, so only a real first moment is quiet.
        if (now >= sent && now - sent < WAITING_ROW_AFTER_SENT_MS) {
            return { kind: 'sent', since: pending.sentAt };
        }

        return { kind: sandboxState !== null && sandboxState !== 'running' ? 'waking' : 'thinking', since: pending.sentAt };
    }
    if (isQueued && !working) {
        return { kind: 'thinking', since: null };
    }
    if (!working || isLive) {
        return null;
    }

    return { kind: 'thinking', since: lastPersonSentAt };
}

/** "9.6 s" under a minute, "1m 12s" above. */
export function setupSeconds(milliseconds: number): string {
    const seconds = milliseconds / 1000;

    return seconds < 60 ? `${seconds.toFixed(1)} s` : `${Math.floor(seconds / 60)}m ${String(Math.floor(seconds % 60)).padStart(2, '0')}s`;
}
