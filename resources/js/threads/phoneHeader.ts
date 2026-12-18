import type { BoardRow, BoardRowState, PullRequestLink } from '@/types/redesign';
import type { ThreadProgress } from '@/types/threads';

export type HeaderPillTone = 'ok' | 'warn' | 'fail' | 'info' | 'accent' | 'merged' | 'neutral';

export type HeaderPill = { label: string; tone: HeaderPillTone };

export type HeaderPillInput = {
    /** The header status of a notice (token problem, usage limit, rebuild, waiting); these outrank everything else. */
    noticeStatus: { label: string; tone: 'info' | 'warn' | 'fail' } | null;
    isClosed: boolean;
    /** The thread waits for a repository to be picked; it has no sandbox, branch or work yet. */
    isWaitingForRepository?: boolean;
    isLegacy: boolean;
    /** Questions of this thread and its sub-threads that wait for the viewer. */
    questionCount?: number;
    /** What else the thread itself asks the viewer, such as "Sign in to Tracker". */
    ownRequest?: string | null;
    /** The first name of another person whom an open question is for. */
    asksPerson?: string | null;
    isHeldForCoOwner: boolean;
    /** The brief of this public sub-thread waits for a person to send it. */
    isWaitingForReview?: boolean;
    isWorking: boolean;
    /** The rows of the board, so a main thread speaks for its sub-threads. */
    rows?: Pick<BoardRow, 'name' | 'state' | 'stateText'>[];
    /** The plan waits for somebody to start it. */
    isWaitingForStart?: boolean;
    /** The thread's only pull request, where the header has no button that names it. */
    pullRequest: { number: number; state: 'open' | 'merged' | 'closed' } | null;
    /** Every pull request of the thread and its sub-threads, or its only one. */
    familyPullRequests?: Pick<PullRequestLink, 'state'>[];
    /** The thread stopped by itself and shows the stop card. */
    isStopped: boolean;
    /** The last request failed, which the thread list calls "Failed" too; other stopped work was cancelled or is held. */
    hasFailed?: boolean;
    /** The thread works, but a Yak update holds its jobs back. */
    isPausedForUpdate?: boolean;
    /** The label of the failed progress step, such as "CI failed"; a step that only names the work, such as "Working", is not a reason. */
    failedStepLabel: string | null;
};

const PULL_REQUEST_STATE_LABELS = { open: 'Open', merged: 'Merged', closed: 'Closed' } as const;
const PULL_REQUEST_STATE_TONES = { open: 'ok', merged: 'merged', closed: 'neutral' } as const;

/**
 * The one state pill of the header, for the thread with all its sub-threads: what stops it first, then what waits for a
 * person, then what runs, then what is ready. Null when there is nothing to say.
 */
export function headerPill(input: HeaderPillInput): HeaderPill | null {
    const { noticeStatus, questionCount = 0, ownRequest = null, rows = [], familyPullRequests = [], pullRequest } = input;
    const count = (...states: BoardRowState[]): number => rows.filter((row) => states.includes(row.state)).length;

    if (noticeStatus !== null) {
        return noticeStatus;
    }
    if (input.isClosed || input.isLegacy) {
        return familyPullRequests.length > 0 && familyPullRequests.every(({ state }) => state === 'merged') ? { label: 'Merged', tone: 'merged' } : { label: 'Closed', tone: 'neutral' };
    }
    if (input.isWaitingForRepository === true) {
        return { label: 'No repository yet', tone: 'warn' };
    }
    if (questionCount > 0) {
        return { label: `${questionCount} ${questionCount === 1 ? 'question' : 'questions'}`, tone: 'accent' };
    }
    if (ownRequest !== null) {
        return { label: ownRequest, tone: 'accent' };
    }

    if (input.isWaitingForReview === true) {
        return { label: 'Needs review', tone: 'accent' };
    }

    const needy = rows.filter((row) => row.state === 'needs_you');

    if (needy.length > 0) {
        return { label: needy.length > 1 ? `${needy.length} need you` : needy[0].stateText === 'Asks you' ? `${needy[0].name} asks you` : `${needy[0].name}: ${needy[0].stateText}`, tone: 'accent' };
    }
    if (input.isWaitingForStart === true) {
        return { label: 'Plan ready', tone: 'accent' };
    }
    if (input.isHeldForCoOwner) {
        return { label: 'PR held for a co-owner', tone: 'warn' };
    }
    if (input.isPausedForUpdate === true) {
        return { label: 'Paused for update', tone: 'warn' };
    }
    if (!input.isWorking && count('failed') > 0) {
        return { label: `${count('failed')} failed`, tone: 'fail' };
    }
    if (input.isWorking || count('starting', 'working') > 0) {
        return { label: 'Working', tone: 'info' };
    }
    if (count('checks') > 0) {
        return { label: 'Checks running', tone: 'info' };
    }
    if (input.asksPerson != null) {
        return { label: `Asks ${input.asksPerson}`, tone: 'neutral' };
    }
    if (count('waiting') > 0) {
        return { label: 'Waiting', tone: 'neutral' };
    }
    if (count('ready') > 0) {
        return { label: 'Ready for review', tone: 'ok' };
    }
    if (input.isStopped) {
        const step = input.failedStepLabel?.endsWith('failed') === true ? input.failedStepLabel : null;

        return { label: input.hasFailed === true ? (step ?? 'Failed') : step === null ? 'Stopped' : `Stopped, ${step}`, tone: 'fail' };
    }
    if (pullRequest !== null) {
        return { label: `#${pullRequest.number} ${PULL_REQUEST_STATE_LABELS[pullRequest.state]}`, tone: PULL_REQUEST_STATE_TONES[pullRequest.state] };
    }
    if (rows.length > 0 && count('merged') === rows.length) {
        return { label: 'Merged', tone: 'merged' };
    }

    return null;
}

/** The progress step label without its attempt count: "CI failed, 2 of 2" becomes "CI failed". */
export function failedStepReason(label: string | null): string | null {
    return label === null ? null : label.replace(/,?\s*\d+ of \d+$/, '');
}

/** The phone progress row shows only while work runs or after it stopped; a finished thread and one waiting for a person do not need it. */
export function isProgressShownOnPhone(requestStatusKey: string): boolean {
    return requestStatusKey === 'working' || requestStatusKey === 'stopped';
}

/** Index of the step the row centres on: the failed step, else the current step, else the last finished one. */
export function progressFocusIndex(states: string[]): number {
    const failed = states.lastIndexOf('failed');

    if (failed !== -1) {
        return failed;
    }

    const current = states.lastIndexOf('current');

    return current !== -1 ? current : Math.max(0, states.lastIndexOf('done'));
}

/** A phone shows two steps before the focused one and one after it. */
export function isStepNearFocus(index: number, focusIndex: number): boolean {
    return index >= focusIndex - 2 && index <= focusIndex + 1;
}

/**
 * The steps of a thread that stopped. Work that stopped before its first push failed at the step it was in, so nothing
 * still reads as in progress. Null when no step failed: green steps beside "Stopped" say nothing about the reason.
 */
export function withStoppedStep(progress: ThreadProgress | null, requestStatusKey: string): ThreadProgress | null {
    if (progress === null || requestStatusKey !== 'stopped') {
        return progress;
    }

    const steps = progress.steps.map((step) => (step.key === 'working' && step.state === 'current' ? { ...step, state: 'failed' as const } : step));

    return steps.some((step) => step.state === 'failed') ? { ...progress, steps } : null;
}
