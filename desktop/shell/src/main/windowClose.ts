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
    private isQuitStartedByPerson = false;

    /** `flush` writes the last change of the window; it runs once the flag is set. */
    constructor(private readonly flush: () => void) {}

    prepareToQuit(): void {
        this.isQuitting = true;
        this.flush();
    }

    /** A quit that did not come from the idle install (Cmd+Q, the menu, the system); it is never called off. */
    quitStarted(): void {
        this.isQuitStartedByPerson = true;
        this.prepareToQuit();
    }

    /** The idle install was called off, so closing the window hides it again; a quit the person started stays. */
    get isQuitByPerson(): boolean {
        return this.isQuitStartedByPerson;
    }

    cancelQuit(): void {
        if (!this.isQuitStartedByPerson) this.isQuitting = false;
    }

    closeDecision(platform: string): 'hide' | 'close' {
        return decideWindowClose(this.isQuitting, platform);
    }
}

/** An install that has not quit the app after this long has failed. */
export const INSTALL_QUIT_TIMEOUT_MS = 60_000;

/** Runs the restart; `recover` runs when it throws or when the app is still running after a minute. */
export function startInstall(restart: () => void, recover: () => void): void {
    const timer = setTimeout(recover, INSTALL_QUIT_TIMEOUT_MS);
    try {
        restart();
    } catch (error) {
        clearTimeout(timer);
        recover();
        throw error;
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
    /** Runs when the install is called off or fails, to undo the preparation (Yak Quick runs again, the preparation is forgotten). */
    recover?: () => void;
}): Promise<void> {
    if (!options.isAllowed) return;
    options.guard.prepareToQuit();
    try {
        await options.prepareUpdateInstall();
    } catch (error) {
        options.guard.cancelQuit();
        options.recover?.();
        throw error;
    }
    if (options.isStillAllowed?.() === false) {
        options.guard.cancelQuit();
        options.recover?.();
        return;
    }
    startInstall(options.restart, () => {
        options.guard.cancelQuit();
        options.recover?.();
    });
}

/** An install of any kind (idle, "Restart to update", quit) needs the update downloaded and staged by Squirrel. */
export function isUpdateInstallable(options: { readyVersion: string | null; isUpdateStaged: boolean }): boolean {
    return options.readyVersion !== null && options.isUpdateStaged;
}

/** A quit with an update that Squirrel has staged prepares, then installs with quitAndInstall so the app relaunches; later quits go through.
 * A log out, restart or shut down always goes through: holding it would cancel it, and Squirrel installs the staged update on quit anyway. */
export function decideBeforeQuit(options: { isUpdateStaged: boolean; isUpdatePrepared: boolean; isSystemShuttingDown: boolean }): 'prepare-then-install' | 'quit' {
    return options.isUpdateStaged && !options.isUpdatePrepared && !options.isSystemShuttingDown ? 'prepare-then-install' : 'quit';
}

/** An install that failed or was called off: forget it and bring Yak Quick back; a quit the person started then ends in a real quit. */
export async function recoverFromInstall(options: {
    guard: QuitGuard;
    forget: (isQuitByPerson: boolean) => void;
    ensureQuickRunning: () => Promise<unknown>;
    quit: () => void;
}): Promise<void> {
    const isQuitByPerson = options.guard.isQuitByPerson;
    options.forget(isQuitByPerson);
    options.guard.cancelQuit();
    try {
        await options.ensureQuickRunning();
    } catch {
        // Yak Quick that cannot start is reported where it is used.
    }
    if (isQuitByPerson) options.quit();
}

const SHUTDOWN_WINDOW_MS = 30_000;

/** macOS sends no event when a log out is cancelled, so a shutdown only counts for 30 s. */
export class ShutdownFlag {
    private timer: ReturnType<typeof setTimeout> | null = null;
    private active = false;

    get isActive(): boolean {
        return this.active;
    }

    markShutdown(): void {
        this.active = true;
        if (this.timer !== null) clearTimeout(this.timer);
        this.timer = setTimeout(() => {
            this.active = false;
            this.timer = null;
        }, SHUTDOWN_WINDOW_MS);
        this.timer.unref?.();
    }
}
