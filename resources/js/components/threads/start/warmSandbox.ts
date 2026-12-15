/** Milliseconds of quiet typing before the composer asks for a warm sandbox. */
export const WARM_DEBOUNCE_MS = 400;

/** How often the composer renews its lease while the tab is visible. The server's lease lasts 60 seconds. */
export const WARM_RENEW_MS = 20_000;

export type WarmComposer = {
    /** The chosen repository, or null when there is none to warm (none picked, or the workspace). */
    repo: string | null;
    hasText: boolean;
    isVisible: boolean;
    /** The thread is being sent or was sent: it takes the sandbox, so the composer lets go without a release. */
    isSent: boolean;
};

/**
 * - `change`: the text, the repository or the sending changed
 * - `tick`: the renewal timer fired
 * - `return`: the tab became visible again or the window took focus
 * - `leave`: the page or the composer goes away
 */
export type WarmEvent = 'change' | 'tick' | 'return' | 'leave';

/** `ask` starts or renews the lease for `repo`; `release` gives the sandbox back now; `forget` drops it without a word. */
export type WarmAction = 'ask' | 'release' | 'forget' | 'none';

/**
 * What the composer does with its warm sandbox. `held` is the repository it holds or asked a lease for, or null. A
 * `change` that asks is debounced by the caller, so a sandbox starts after a pause in typing, not on every key.
 */
export function warmAction(event: WarmEvent, composer: WarmComposer, held: string | null): WarmAction {
    if (composer.isSent) {
        return held === null ? 'none' : 'forget';
    }

    if (event === 'leave') {
        return held === null ? 'none' : 'release';
    }

    const isWanted = composer.repo !== null && composer.hasText;

    if (!isWanted) {
        return held === null ? 'none' : 'release';
    }

    if (!composer.isVisible) {
        return 'none';
    }

    if (event === 'change') {
        return held === composer.repo ? 'none' : 'ask';
    }

    // A renewal only keeps a lease the composer holds; coming back asks again, for the same sandbox or a new one.
    return event === 'tick' && held !== composer.repo ? 'none' : 'ask';
}
