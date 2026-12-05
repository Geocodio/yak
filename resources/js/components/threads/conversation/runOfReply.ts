import type { ThreadRunSummary } from '@/types/threads';

/**
 * The run a reply belongs to: the first run whose answer reaches its sequence. A reply past the last known boundary
 * belongs to the run that is still active, because a running run's boundary only moves when its turn state changes.
 */
export function runOfReply(runs: ThreadRunSummary[], sequence: number): ThreadRunSummary | undefined {
    const ended = runs.find((candidate) => sequence <= candidate.afterSequence);

    return ended ?? runs.filter((candidate) => candidate.isActive).at(-1);
}
