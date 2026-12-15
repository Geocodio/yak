import fs from 'node:fs';
import path from 'node:path';

const HIDDEN_BEFORE_INSTALL_MS = 24 * 60 * 60 * 1000;
const IDLE_BEFORE_INSTALL_SECONDS = 600;
const CHECK_INTERVAL_MS = 10 * 60 * 1000;

export const AFTER_UPDATE_ARGUMENT = '--yak-after-update';
const MARKER_FILE = 'after-update';

/** An update that is ready installs once the main window has stayed hidden for a day and the Mac has been idle for ten minutes. */
export function decideIdleInstall(options: { updateReadyAt: number | null; windowHiddenSince: number | null; systemIdleSeconds: number; now: number }): boolean {
    if (options.updateReadyAt === null || options.windowHiddenSince === null) return false;
    return options.now - options.windowHiddenSince >= HIDDEN_BEFORE_INSTALL_MS && options.systemIdleSeconds >= IDLE_BEFORE_INSTALL_SECONDS;
}

/** quitAndInstall cannot carry relaunch arguments, so the install leaves a marker in userData for the next start. */
export function writeAfterUpdateMarker(userDataPath: string): void {
    fs.writeFileSync(path.join(userDataPath, MARKER_FILE), '');
}

/** True when this start follows an idle install, by marker or relaunch argument; the marker is deleted so it counts once. */
export function consumeAfterUpdateMarker(userDataPath: string, argv: string[]): boolean {
    const markerPath = path.join(userDataPath, MARKER_FILE);
    const hasMarker = fs.existsSync(markerPath);
    if (hasMarker) fs.rmSync(markerPath, { force: true });
    return hasMarker || argv.includes(AFTER_UPDATE_ARGUMENT);
}

export type IdleInstallWatcher = { updateReady(): void; windowShown(): void; windowHidden(): void; stop(): void };

/** The window starts hidden; each show clears the hidden time and each hide restarts it. */
export function startIdleInstallWatcher(options: { systemIdleSeconds: () => number; install: () => void }): IdleInstallWatcher {
    let updateReadyAt: number | null = null;
    let windowHiddenSince: number | null = Date.now();
    let hasInstalled = false;
    const timer = setInterval(() => {
        if (hasInstalled) return;
        if (decideIdleInstall({ updateReadyAt, windowHiddenSince, systemIdleSeconds: options.systemIdleSeconds(), now: Date.now() })) {
            hasInstalled = true;
            options.install();
        }
    }, CHECK_INTERVAL_MS);
    return {
        updateReady: () => (updateReadyAt ??= Date.now()),
        windowShown: () => (windowHiddenSince = null),
        windowHidden: () => (windowHiddenSince ??= Date.now()),
        stop: () => clearInterval(timer),
    };
}
