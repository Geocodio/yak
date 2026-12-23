import type { SetupProps } from '@/types/shared';

export type SetupBarState = 'yak-account' | 'broken-account' | 'github-reconnect' | 'github-connect' | 'both' | 'teleport' | 'claude';

/** The neutral states and the prompt to reconnect GitHub can be dismissed; the others are about blocked work. */
export function isDismissible(state: SetupBarState): boolean {
    return state === 'github-reconnect' || state === 'both' || state === 'teleport' || state === 'claude';
}

/** The one bar to show, first match wins. A dismissed neutral state resolves to null, not to the next row. */
export function resolveSetupBar(setup: SetupProps | null, dismissed: string[], isDesktopSession = false): SetupBarState | null {
    if (setup === null) {
        return null;
    }

    let state: SetupBarState | null = null;

    // Without a GitHub account the person sees no repositories and no threads in them, so nothing else is worth a line.
    if (!isDesktopSession && !setup.hasLinkedGitHub) {
        state = 'github-connect';
    } else if (setup.needsYakAccount) {
        state = 'yak-account';
    } else if (setup.brokenAccount !== null) {
        state = 'broken-account';
    } else if (!isDesktopSession && setup.hasLinkedGitHub && !setup.opensPullRequestsAsYou) {
        state = 'github-reconnect';
    } else if (!setup.hasOwnAccount && !setup.hasDevice) {
        state = 'both';
    } else if (setup.hasOwnAccount && !setup.hasDevice) {
        state = 'teleport';
    } else if (!setup.hasOwnAccount && setup.hasDevice) {
        state = 'claude';
    }

    return state !== null && isDismissible(state) && dismissed.includes(state) ? null : state;
}
