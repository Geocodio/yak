/** On macOS the window hides when it is closed and shows again on activate; a quitting app closes it for real. */
export function decideWindowClose(isQuitting: boolean, platform: string): 'hide' | 'close' {
    return platform === 'darwin' && !isQuitting ? 'hide' : 'close';
}

/** A window that was closed for real while the app is not quitting cannot be shown again, so the app quits. */
export function decideShowWindow(isDestroyed: boolean): 'show' | 'quit' {
    return isDestroyed ? 'quit' : 'show';
}

export type InstallationsState = 'pending' | 'ready' | 'unavailable';

/**
 * Whether the main window has a reason to be on screen: an installation to show, or an error the person must see.
 * With no installation only Yak Quick's connect window shows; before the first answer nothing does.
 */
export function decideWindowVisibility(options: { installationsState: InstallationsState; count: number }): 'hidden-connect' | 'show' | 'wait' {
    if (options.installationsState === 'pending') return 'wait';
    if (options.installationsState === 'unavailable') return 'show';
    return options.count > 0 ? 'show' : 'hidden-connect';
}

/** Remembers that the app is quitting, so closing the window then closes it for real. */
export class QuitGuard {
    private isQuitting = false;

    /** `flush` writes the last change of the window; it runs once the flag is set. */
    constructor(private readonly flush: () => void) {}

    prepareToQuit(): void {
        this.isQuitting = true;
        this.flush();
    }

    /** The quit was called off, so closing the window hides it again. */
    cancelQuit(): void {
        this.isQuitting = false;
    }

    closeDecision(platform: string): 'hide' | 'close' {
        return decideWindowClose(this.isQuitting, platform);
    }
}

/** The installer closes every window before before-quit fires, so the app is marked as quitting before it runs. */
export async function restartToUpdate(options: {
    isAllowed: boolean;
    guard: QuitGuard;
    prepareUpdateInstall: () => Promise<void>;
    restart: () => void;
    /** Checked again after the preparation; false skips the restart. */
    isStillAllowed?: () => boolean;
}): Promise<void> {
    if (!options.isAllowed) return;
    options.guard.prepareToQuit();
    await options.prepareUpdateInstall();
    if (options.isStillAllowed?.() === false) {
        options.guard.cancelQuit();
        return;
    }
    options.restart();
}
