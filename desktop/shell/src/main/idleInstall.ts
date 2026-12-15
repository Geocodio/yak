import fs from 'node:fs';
import path from 'node:path';

const HIDDEN_BEFORE_INSTALL_MS = 24 * 60 * 60 * 1000;
const IDLE_BEFORE_INSTALL_SECONDS = 600;
const CHECK_INTERVAL_MS = 10 * 60 * 1000;

export const AFTER_UPDATE_ARGUMENT = '--yak-after-update';
const MARKER_FILE = 'after-update';
const MARKER_MAX_AGE_MS = 2 * 60 * 1000;

/** The start after an idle install keeps the window hidden only until the first show that is not required; an error or onboarding clears it. */
export function decideKeptHidden(options: { isKeptHidden: boolean; isRequired: boolean }): { suppress: boolean; isKeptHidden: boolean } {
    if (!options.isKeptHidden) return { suppress: false, isKeptHidden: false };
    return options.isRequired ? { suppress: false, isKeptHidden: false } : { suppress: true, isKeptHidden: true };
}

/** An update that is ready installs once the main window has stayed hidden for a day and the Mac has been idle for ten minutes. */
export function decideIdleInstall(options: { updateReadyAt: number | null; windowHiddenSince: number | null; systemIdleSeconds: number; now: number }): boolean {
    if (options.updateReadyAt === null || options.windowHiddenSince === null) return false;
    return options.now - options.windowHiddenSince >= HIDDEN_BEFORE_INSTALL_MS && options.systemIdleSeconds >= IDLE_BEFORE_INSTALL_SECONDS;
}

/** quitAndInstall cannot carry relaunch arguments, so the install leaves a marker in userData for the next start. */
export function writeAfterUpdateMarker(userDataPath: string, now: number = Date.now()): void {
    try {
        fs.writeFileSync(path.join(userDataPath, MARKER_FILE), String(now));
    } catch {
        // A marker that cannot be written only means the window shows after the update.
    }
}

/** True when this start follows an idle install, by marker or relaunch argument; the marker is deleted so it counts once. */
export function consumeAfterUpdateMarker(userDataPath: string, argv: string[], now: number = Date.now()): boolean {
    const markerPath = path.join(userDataPath, MARKER_FILE);
    let isFresh = false;
    try {
        const writtenAt = Number(fs.readFileSync(markerPath, 'utf8'));
        isFresh = now - writtenAt >= 0 && now - writtenAt <= MARKER_MAX_AGE_MS;
        fs.rmSync(markerPath, { force: true });
    } catch {
        // No marker, or one that cannot be read.
    }
    return isFresh || argv.includes(AFTER_UPDATE_ARGUMENT);
}

export type IdleInstallWatcher = { updateReady(): void; windowShown(): void; windowHidden(): void; stop(): void };

/** The window starts hidden; each show clears the hidden time and each hide restarts it. */
export function startIdleInstallWatcher(options: { systemIdleSeconds: () => number; install: () => void | Promise<unknown> }): IdleInstallWatcher {
    let updateReadyAt: number | null = null;
    let windowHiddenSince: number | null = Date.now();
    const timer = setInterval(() => {
        if (decideIdleInstall({ updateReadyAt, windowHiddenSince, systemIdleSeconds: options.systemIdleSeconds(), now: Date.now() })) {
            // A failed install is logged; the next check retries.
            const logFailure = (error: unknown) => console.error('Idle install failed', error);
            try {
                void Promise.resolve(options.install()).catch(logFailure);
            } catch (error) {
                logFailure(error);
            }
        }
    }, CHECK_INTERVAL_MS);
    return {
        updateReady: () => (updateReadyAt ??= Date.now()),
        windowShown: () => (windowHiddenSince = null),
        windowHidden: () => (windowHiddenSince ??= Date.now()),
        stop: () => clearInterval(timer),
    };
}
