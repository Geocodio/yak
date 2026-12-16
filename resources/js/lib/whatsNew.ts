import type { NewVersionState } from './newVersion';

/** The "What's new" card waits a moment after the page loads, so it never lands in the middle of the first paint. */
export const WHATS_NEW_DELAY_MS = 2000;

/** The card yields to the changelog itself and to the card that asks for a reload. */
export function shouldShowWhatsNew(input: { hasPopout: boolean; hasWaited: boolean; isDismissed: boolean; isChangelogPage: boolean; newVersionState: NewVersionState }): boolean {
    return input.hasPopout && input.hasWaited && !input.isDismissed && !input.isChangelogPage && input.newVersionState === 'none';
}
