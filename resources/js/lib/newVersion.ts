/**
 * Where the page is with a new version of Yak. `card` asks the person to reload, `pill` is the card folded away after
 * "Later", and `reloading` waits for the browser to load the new version.
 */
export type NewVersionState = 'none' | 'card' | 'pill' | 'reloading';

export type NewVersionEvent = 'version-changed' | 'hidden' | 'later' | 'reload' | 'reload-stalled';

/** Set just before a reload that the person asked for, so the next page can say it is on the latest version. */
export const RELOADED_KEY = 'yak:reloaded-for-version';

/** When the tab last reloaded by itself. A tab reloads by itself at most once a minute, so a broken deploy cannot loop it. */
export const AUTO_RELOADED_AT_KEY = 'yak:auto-reloaded-at';
export const AUTO_RELOAD_WINDOW_MS = 60_000;

/** A reload that has not left the page by then (offline, say) gives the person the pill back to try again. */
export const RELOAD_STALL_MS = 10_000;

export type TextFieldSnapshot = { tagName: string; type: string; value: string; text: string; isContentEditable: boolean; isInThreadComposer: boolean };

// A chosen file counts too: a file input's value is its file name.
const HELD_INPUT_TYPES = ['text', 'search', 'email', 'url', 'number', 'tel', 'file'];

/**
 * True when a field holds text that a reload would lose. The thread composer saves its draft on the server, so it does
 * not count.
 */
export function holdsUnsavedText(field: TextFieldSnapshot): boolean {
    if (field.isInThreadComposer) {
        return false;
    }

    const tagName = field.tagName.toLowerCase();

    if (tagName === 'textarea') {
        return field.value.trim() !== '';
    }

    if (tagName === 'input') {
        return HELD_INPUT_TYPES.includes(field.type) && field.value.trim() !== '';
    }

    return field.isContentEditable && field.text.trim() !== '';
}

/**
 * A hidden tab has nobody to interrupt, so it reloads at once (after a save in flight), unless it already reloaded by
 * itself in the last minute, or a field holds text a reload would lose: then it shows the card like a visible one. A visible one shows the card and reloads when
 * the person says so or leaves the tab.
 */
export function nextNewVersionAction(input: { state: NewVersionState; event: NewVersionEvent; isHidden: boolean; hasMutationsInFlight: boolean; hasAutoReloadedRecently: boolean; hasUnsavedText?: boolean }): { state: NewVersionState; reload: 'now' | 'when-idle' | 'no' } {
    const { state, event, isHidden, hasMutationsInFlight, hasUnsavedText = false } = input;
    // A reload that would lose typed text is held back like one that already happened a minute ago.
    const hasAutoReloadedRecently = input.hasAutoReloadedRecently || hasUnsavedText;
    const reloading = { state: 'reloading' as const, reload: hasMutationsInFlight ? ('when-idle' as const) : ('now' as const) };
    const unchanged = { state, reload: 'no' as const };
    const isShown = state === 'card' || state === 'pill';

    if (state === 'reloading') {
        return event === 'reload-stalled' ? { state: 'pill', reload: 'no' } : unchanged;
    }

    if (event === 'version-changed') {
        if (state !== 'none') {
            return unchanged;
        }

        return isHidden && !hasAutoReloadedRecently ? reloading : { state: 'card', reload: 'no' };
    }

    if (event === 'hidden') {
        return isShown && !hasAutoReloadedRecently ? reloading : unchanged;
    }

    if (event === 'later') {
        return state === 'card' ? { state: 'pill', reload: 'no' } : unchanged;
    }

    if (event === 'reload') {
        return isShown ? reloading : unchanged;
    }

    return unchanged;
}

/**
 * True when a reload would lose something the person made: text in a field outside the thread composer, or files
 * attached in the thread composer (they live only in the page until the message is sent).
 */
export function holdsUnsavedWork(fields: TextFieldSnapshot[], hasDraftAttachments: boolean): boolean {
    return hasDraftAttachments || fields.some(holdsUnsavedText);
}
