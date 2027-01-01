import type { CaseStep } from './types.ts';

export type Walk = { position: number; isDone: boolean; error: string | null };

export const walkStart: Walk = { position: 0, isDone: false, error: null };

/** What the page of a case has to do next: go to a path, take a step, look for the texts, or nothing. */
export type WalkTask = { kind: 'open'; path: string } | { kind: 'step'; id: number; step: CaseStep } | { kind: 'expect'; id: number } | { kind: 'none' };

/**
 * The next task at a position. The id of a step is its position, so an answer to an earlier page is known. A step that a
 * page change cut off never answers: the new page gets it again.
 */
export function nextTask(walk: Walk, steps: CaseStep[]): WalkTask {
    if (walk.isDone || walk.error !== null) {
        return { kind: 'none' };
    }

    const step = steps[walk.position];

    if (step === undefined) {
        return { kind: 'expect', id: walk.position };
    }

    return step.do === 'open' ? { kind: 'open', path: step.value ?? '/' } : { kind: 'step', id: walk.position, step };
}

export function withAnswer(walk: Walk, steps: CaseStep[], answer: { id: number; error: string | null }): Walk {
    if (walk.isDone || walk.error !== null || answer.id !== walk.position) {
        return walk;
    }

    if (answer.error !== null) {
        return { ...walk, error: answer.error };
    }

    return walk.position >= steps.length ? { ...walk, isDone: true } : { ...walk, position: walk.position + 1 };
}
