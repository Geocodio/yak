
/** The steps of preparing a message, in the order the job reaches them. */
export const SEND_STEPS = ['Waking the sandbox', 'Preparing GitHub access', 'Starting the turn'] as const;

/** A sandbox that is already awake skips the first step in under a second, so the list waits this long before it shows. */
export const STEP_LIST_AFTER_MS = 400;

export type StepState = 'done' | 'current' | 'upcoming';

/** The state of each step: the run's message names the current one, and a run that has not named one is on the first. */
export function stepStates(message: string | null): StepState[] {
    const named = SEND_STEPS.findIndex((step) => step === message);
    const current = named === -1 ? 0 : named;

    return SEND_STEPS.map((_, index): StepState => (index < current ? 'done' : index === current ? 'current' : 'upcoming'));
}

export function isStepListShown(startedAt: string, now: number): boolean {
    return now - new Date(startedAt).getTime() >= STEP_LIST_AFTER_MS;
}

