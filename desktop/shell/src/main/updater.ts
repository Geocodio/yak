import fs from 'node:fs';
import type { BuildSettings } from './buildSettings';

const CHECK_INTERVAL_MS = 4 * 60 * 60 * 1000;

/** The part of electron-updater's AppUpdater that this file uses. */
export type UpdaterLike = {
    autoDownload: boolean;
    autoInstallOnAppQuit: boolean;
    setFeedURL(options: { provider: 'generic'; url: string }): void;
    checkForUpdates(): Promise<unknown>;
    quitAndInstall(): void;
    on(event: 'update-downloaded', listener: (info: { version: string }) => void): unknown;
    on(event: 'error', listener: (error: Error) => void): unknown;
};

export type AutoUpdates = { restartToUpdate(): void; stop(): void };

/** Yak Quick saves its open window and quits before an update replaces the app; the installer would otherwise leave it running. */
export async function prepareUpdateInstall(quickLink: { quit(): Promise<void> }): Promise<void> {
    await quickLink.quit();
}

/** Only a packaged app with a feed configured at build time looks for updates. */
export function shouldCheckForUpdates(settings: BuildSettings, isPackaged: boolean): boolean {
    return isPackaged && settings.updateFeedUrl !== null;
}

export function startAutoUpdates(
    feedUrl: string,
    onUpdateReady: (version: string) => void,
    // electron-updater needs the electron runtime, so it loads only when no updater is injected.
    updater: UpdaterLike = require('electron-updater').autoUpdater,
    // Electron's own autoUpdater fires when Squirrel has staged the update; an app run from a disk image or a translocated
    // path never gets there, and quitAndInstall then only waits.
    staging?: { onStaged: () => void; native?: { on(event: 'update-downloaded', listener: () => void): unknown } },
): AutoUpdates {
    if (staging !== undefined) {
        (staging.native ?? require('electron').autoUpdater).on('update-downloaded', staging.onStaged);
    }
    updater.autoDownload = true;
    updater.autoInstallOnAppQuit = true;
    updater.setFeedURL({ provider: 'generic', url: feedUrl });

    let hasReported = false;
    updater.on('update-downloaded', (info) => {
        // YAK_UPDATE_LOG lets the signed-update proof see the download finish.
        if (process.env.YAK_UPDATE_LOG) {
            fs.appendFileSync(process.env.YAK_UPDATE_LOG, `update-downloaded ${info.version}\n`);
        }
        if (hasReported) return;
        hasReported = true;
        onUpdateReady(info.version);
    });
    // A failed check (offline, feed down) is not worth interrupting anyone; the next interval tries again.
    updater.on('error', () => {});

    const check = (): void => {
        updater.checkForUpdates().catch(() => {});
    };
    check();
    const timer = setInterval(check, CHECK_INTERVAL_MS);

    return {
        restartToUpdate: () => updater.quitAndInstall(),
        stop: () => clearInterval(timer),
    };
}
