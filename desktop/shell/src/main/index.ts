import { execFile } from 'node:child_process';
import { app } from 'electron';
import { buildSettings } from './buildSettings';
import { installMenu } from './menu';
import { quickLink } from './quick/sharedQuickLink';
import { quickAppPath, shouldRegisterLoginItem } from './quick/quickProcess';
import { loadPersistedWindow } from './persistence';
import { buildShell, type Shell } from './shell';
import { shouldCheckForUpdates, startAutoUpdates, type AutoUpdates } from './updater';

// A development run keeps its tabs and cookie stores apart from the packaged app's.
if (!app.isPackaged) app.setPath('userData', `${app.getPath('userData')} Dev`);

let shell: Shell | null = null;

/** Addresses that arrived before the window was built, such as the one that launched the app. */
const pendingDeepLinks: string[] = [];

app.on('open-url', (event, url) => {
    event.preventDefault();
    if (shell === null) {
        pendingDeepLinks.push(url);
    } else {
        void shell.openDeepLink(url);
    }
});

function startQuick(): Promise<void> {
    const appPath = quickAppPath({
        isPackaged: app.isPackaged,
        resourcesPath: process.resourcesPath,
        environment: process.env,
    });
    if (appPath === null) {
        return Promise.reject(new Error('YAK_QUICK_APP is not set'));
    }
    return new Promise((resolve, reject) => {
        execFile('/usr/bin/open', ['-g', appPath], (error) => (error === null ? resolve() : reject(error)));
    });
}

function registerQuickLoginItem(): void {
    const options = { type: 'loginItemService', serviceName: buildSettings.quickBundleIdentifier } as const;
    if (shouldRegisterLoginItem(app.getLoginItemSettings(options).status)) {
        app.setLoginItemSettings({ ...options, openAtLogin: true });
    }
}

if (!app.requestSingleInstanceLock()) {
    app.quit();
} else {
    app.on('second-instance', () => {
        shell?.window.show();
        app.focus({ steal: true });
    });

    app.whenReady().then(() => {
        let updates: AutoUpdates | null = null;
        const builtShell = buildShell({ startQuick, restartToUpdate: () => updates?.restartToUpdate() });
        shell = builtShell;
        installMenu(builtShell);

        builtShell.restore(loadPersistedWindow());
        for (const url of pendingDeepLinks.splice(0)) void builtShell.openDeepLink(url);

        if (app.isPackaged) {
            registerQuickLoginItem();
        }
        if (shouldCheckForUpdates(buildSettings, app.isPackaged) && buildSettings.updateFeedUrl !== null) {
            // The update installs when the app quits, or when the person clicks "Restart to update"; nothing restarts it behind their back.
            updates = startAutoUpdates(buildSettings.updateFeedUrl, (version) => builtShell.announceUpdateReady(version));
        }
    });
}

app.on('activate', () => {
    shell?.window.show();
});

app.on('will-quit', () => quickLink.close());

// On macOS the window hides instead of closing, so the app stays in the Dock; elsewhere closing the last window quits.
app.on('window-all-closed', () => {
    if (process.platform !== 'darwin') app.quit();
});
