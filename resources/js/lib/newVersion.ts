/**
 * Where the page is with a new version of Yak. `card` asks the person to reload, `pill` is the card folded away after
 * "Later", and `reloading` waits for the browser to load the new version.
 */
export type NewVersionState = 'none' | 'card' | 'pill' | 'reloading';

export type NewVersionEvent = 'version-changed' | 'hidden' | 'later' | 'reload';

/** Set just before a reload that the person asked for, so the next page can say it is on the latest version. */
export const RELOADED_KEY = 'yak:reloaded-for-version';

/**
 * A hidden tab has nobody to interrupt, so it reloads at once (after a save in flight). A visible one shows the card and
 * reloads when the person says so or leaves the tab.
 */
export function nextNewVersionAction(input: { state: NewVersionState; event: NewVersionEvent; isHidden: boolean; hasMutationsInFlight: boolean }): { state: NewVersionState; reload: 'now' | 'when-idle' | 'no' } {
    const { state, event, isHidden, hasMutationsInFlight } = input;
    const reloading = { state: 'reloading' as const, reload: hasMutationsInFlight ? ('when-idle' as const) : ('now' as const) };
    const unchanged = { state, reload: 'no' as const };
    const isShown = state === 'card' || state === 'pill';

    if (state === 'reloading') {
        return unchanged;
    }

    if (event === 'version-changed') {
        if (state !== 'none') {
            return unchanged;
        }

        return isHidden ? reloading : { state: 'card', reload: 'no' };
    }

    if (event === 'later') {
        return state === 'card' ? { state: 'pill', reload: 'no' } : unchanged;
    }

    // `hidden` and `reload` both reload a page that shows the card or the pill.
    return isShown ? reloading : unchanged;
}
