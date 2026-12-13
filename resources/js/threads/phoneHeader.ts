import type { BoardRowState, PullRequestLink } from '@/types/redesign';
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
    /** Questions of this thread and its sub-threads that wait for a person. */
    questionCount?: number;
    isHeldForCoOwner: boolean;
    isWorking: boolean;
    /** The states of the rows of the board, so a main thread speaks for its sub-threads. */
    rowStates?: BoardRowState[];
    /** The plan waits for somebody to start it. */
    isWaitingForStart?: boolean;
    /** The thread's only pull request, where the header has no button that names it. */
    pullRequest: { number: number; state: 'open' | 'merged' | 'closed' } | null;
    /** Every pull request of the thread and its sub-threads, or its only one. */
    familyPullRequests?: Pick<PullRequestLink, 'state'>[];
    /** The thread stopped by itself and shows the stop card. */
    isStopped: boolean;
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
    const { noticeStatus, questionCount = 0, rowStates = [], familyPullRequests = [], pullRequest } = input;
    const count = (...states: BoardRowState[]): number => rowStates.filter((state) => states.includes(state)).length;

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
    if (input.isWaitingForStart === true) {
        return { label: 'Plan ready', tone: 'accent' };
    }
    if (input.isHeldForCoOwner) {
        return { label: 'PR held for a co-owner', tone: 'warn' };
    }
    if (!input.isWorking && count('failed') > 0) {
        return { label: `${count('failed')} failed`, tone: 'fail' };
    }
    if (input.isWorking || count('starting', 'waiting', 'working') > 0) {
        return { label: 'Working', tone: 'info' };
    }
    if (count('checks') > 0) {
        return { label: 'Checks running', tone: 'info' };
    }
    if (count('ready') > 0) {
        return { label: 'Ready for review', tone: 'ok' };
    }
    if (input.isStopped) {
        return { label: input.failedStepLabel?.endsWith('failed') !== true ? 'Stopped' : `Stopped, ${input.failedStepLabel}`, tone: 'fail' };
    }
    if (pullRequest !== null) {
        return { label: `#${pullRequest.number} ${PULL_REQUEST_STATE_LABELS[pullRequest.state]}`, tone: PULL_REQUEST_STATE_TONES[pullRequest.state] };
    }
    if (rowStates.length > 0 && count('merged') === rowStates.length) {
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
