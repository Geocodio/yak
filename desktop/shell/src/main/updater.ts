import fs from 'node:fs';
import type { BuildSettings } from './buildSettings';

const CHECK_INTERVAL_MS = 4 * 60 * 60 * 1000;
/** Squirrel stages a download within seconds; one that has waited this long will not be staged. */
const STAGING_GIVE_UP_MS = 5 * 60 * 1000;

/** The part of electron-updater's AppUpdater that this file uses. */
export type UpdaterLike = {
    autoDownload: boolean;
    autoInstallOnAppQuit: boolean;
    setFeedURL(options: { provider: 'generic'; url: string }): void;
    checkForUpdates(): Promise<{ isUpdateAvailable: boolean; updateInfo: { version: string } } | null>;
    quitAndInstall(): void;
    on(event: 'update-downloaded', listener: (info: { version: string }) => void): unknown;
    on(event: 'error', listener: (error: Error) => void): unknown;
};

/** What a check the person asked for found: shown in a dialog by the "Check for Updates…" menu item. */
export type CheckOutcome =
    | { kind: 'ready'; version: string }
    | { kind: 'downloading'; version: string }
    | { kind: 'cannotInstall'; version: string }
    | { kind: 'upToDate' }
    | { kind: 'failed' };

export type AutoUpdates = { restartToUpdate(): void; checkNow(): Promise<CheckOutcome>; stop(): void };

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
    // path never gets there, and quitAndInstall then adds another native listener on every call and only waits.
    staging: { onStaged: () => void; native?: { on(event: 'update-downloaded' | 'error', listener: () => void): unknown } } = { onStaged: () => {} },
): AutoUpdates {
    let downloadedVersion: string | null = null;
    let downloadedAt: number | null = null;
    let hasStagingFailed = false;
    let isStaged = false;
    let hasReported = false;
    // The pages hear about an update only once it is downloaded and staged, so every install path can finish.
    const reportWhenReady = (): void => {
        if (hasReported || !isStaged || downloadedVersion === null) return;
        hasReported = true;
        onUpdateReady(downloadedVersion);
    };
    const native = staging.native ?? require('electron').autoUpdater;
    native.on('update-downloaded', () => {
        isStaged = true;
        staging.onStaged();
        reportWhenReady();
    });
    // Squirrel refuses to stage a copy on a read-only volume (the disk image) or a translocated path.
    native.on('error', () => {
        if (downloadedVersion !== null && !isStaged) hasStagingFailed = true;
    });
    updater.autoDownload = true;
    updater.autoInstallOnAppQuit = true;
    updater.setFeedURL({ provider: 'generic', url: feedUrl });

    updater.on('update-downloaded', (info) => {
        // YAK_UPDATE_LOG lets the signed-update proof see the download finish.
        if (process.env.YAK_UPDATE_LOG) {
            fs.appendFileSync(process.env.YAK_UPDATE_LOG, `update-downloaded ${info.version}\n`);
        }
        downloadedVersion = info.version;
        downloadedAt ??= Date.now();
        reportWhenReady();
    });
    // A failed check (offline, feed down) is not worth interrupting anyone; the next interval tries again.
    updater.on('error', () => {});

    const check = (): void => {
        updater.checkForUpdates().catch(() => {});
    };
    check();
    const timer = setInterval(check, CHECK_INTERVAL_MS);

    let pendingCheck: Promise<CheckOutcome> | null = null;
    const checkNow = async (): Promise<CheckOutcome> => {
        // A downloaded update needs no new check: it is ready, Squirrel is still staging it, or this copy cannot be updated.
        if (downloadedVersion !== null) {
            if (hasReported) return { kind: 'ready', version: downloadedVersion };
            const hasWaitedTooLong = downloadedAt !== null && Date.now() - downloadedAt >= STAGING_GIVE_UP_MS;
            return hasStagingFailed || hasWaitedTooLong ? { kind: 'cannotInstall', version: downloadedVersion } : { kind: 'downloading', version: downloadedVersion };
        }
        try {
            const result = await updater.checkForUpdates();
            if (result === null) return { kind: 'failed' };
            if (!result.isUpdateAvailable) return { kind: 'upToDate' };
            // A download that finished while the check ran is already reported.
            if (hasReported && downloadedVersion !== null) return { kind: 'ready', version: downloadedVersion };
            return { kind: 'downloading', version: result.updateInfo.version };
        } catch {
            return { kind: 'failed' };
        }
    };

    return {
        restartToUpdate: () => {
            // quitAndInstall before staging registers a native listener per call.
            if (isStaged) updater.quitAndInstall();
        },
        // A second click while a check runs waits for the same answer.
        checkNow: () => (pendingCheck ??= checkNow().finally(() => (pendingCheck = null))),
        stop: () => clearInterval(timer),
    };
}
