import type { CheckOutcome } from './updater';

/** The dialog that answers "Check for Updates…"; `restartButton` is the index of the button that installs, when there is one. */
export type UpdateCheckDialog = { message: string; detail: string; buttons: string[]; restartButton: number | null };

/** `null` means this copy has no updater: a development run or a build without a feed. */
export function describeCheckOutcome(outcome: CheckOutcome | null, currentVersion: string): UpdateCheckDialog {
    if (outcome === null) {
        return { message: 'This copy of Yak does not check for updates', detail: 'It was built without an update feed.', buttons: ['OK'], restartButton: null };
    }
    switch (outcome.kind) {
        case 'ready':
            return { message: `Yak ${outcome.version} is ready`, detail: 'Restart Yak to finish the update.', buttons: ['Restart to Update', 'Later'], restartButton: 0 };
        case 'downloading':
            return {
                message: `Yak ${outcome.version} is downloading`,
                detail: 'It installs when you quit Yak, or you can restart to update once it is ready.',
                buttons: ['OK'],
                restartButton: null,
            };
        case 'cannotInstall':
            return {
                message: `Yak ${outcome.version} cannot install from here`,
                detail: 'Move Yak to the Applications folder and open it from there to update.',
                buttons: ['OK'],
                restartButton: null,
            };
        case 'upToDate':
            return { message: 'Yak is up to date', detail: `Version ${currentVersion} is the newest version.`, buttons: ['OK'], restartButton: null };
        case 'failed':
            return { message: 'Yak could not check for updates', detail: 'Check your internet connection and try again.', buttons: ['OK'], restartButton: null };
    }
}

/** Runs a check the person asked for, shows what it found, and restarts when they choose to. */
export async function runUpdateCheck(deps: {
    checkNow: (() => Promise<CheckOutcome>) | null;
    currentVersion: string;
    showDialog: (dialog: UpdateCheckDialog) => Promise<number>;
    restartToUpdate: () => void;
}): Promise<void> {
    const outcome = deps.checkNow === null ? null : await deps.checkNow();
    const dialog = describeCheckOutcome(outcome, deps.currentVersion);
    const chosen = await deps.showDialog(dialog);
    if (dialog.restartButton !== null && chosen === dialog.restartButton) deps.restartToUpdate();
}
