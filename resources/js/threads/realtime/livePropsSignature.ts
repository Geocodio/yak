import type { ThreadEventState } from '../../types/thread-events';

/** One string that changes whenever the turn or the thread state behind the page props changes. */
export function livePropsSignature(threadId: string, events: Pick<ThreadEventState, 'turn' | 'thread'> & { diffVersion?: number; holdVersion?: number; questionOpen?: boolean | null; decisions?: { data: { id: number; state: string; choice: string | null } }[] }): string {
    const { turn, thread, questionOpen, decisions = [], diffVersion = 0, holdVersion = 0 } = events;
    // The queue's pause and its rows change when a decision is raised or answered; a preference changes neither.
    const decisionKey = decisions.map(({ data }) => `${data.id}.${data.state}.${data.choice ?? ''}`).join(',');

    return [threadId, turn?.turnId, turn?.state, thread?.status, thread?.sandboxState, thread?.runnerState, thread?.blockedReason, thread?.pullRequestOpening, thread?.ownerSide, thread?.showKey, questionOpen, decisionKey, diffVersion, holdVersion].join('|');
}
