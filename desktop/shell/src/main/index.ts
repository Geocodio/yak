import { execFile } from 'node:child_process';
import { app } from 'electron';
import { buildSettings } from './buildSettings';
import { consumeUpdateMarker } from './idleInstall';
import { installMenu } from './menu';
import { quickLink } from './quick/sharedQuickLink';
import { decideShowWindow } from './windowClose';
import { ensureQuickRunning, quickAppPath } from './quick/quickProcess';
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

/** Shows the main window, or Yak Quick's connect window with no installation; one that was destroyed (a close after Restart to update did not quit) ends the app. */
function showMainWindow(): 'show' | 'connect' | 'wait' | 'quit' | 'none' {
    if (shell === null) return 'none';
    if (decideShowWindow(shell.window.isDestroyed()) === 'quit') {
        app.quit();
        return 'quit';
    }
    return shell.showOrConnect();
}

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

if (!app.requestSingleInstanceLock()) {
    app.quit();
} else {
    app.on('second-instance', () => {
        // Focus is taken only when the window actually came up; the connect window brings itself forward.
        if (showMainWindow() === 'show') app.focus({ steal: true });
    });

    const marker = consumeUpdateMarker(app.getPath('userData'));
    // The restart after the person's quit takes no Dock icon and no focus.
    if (marker === 'quit-after-update') app.dock?.hide();

    app.whenReady().then(() => {
        if (marker === 'quit-after-update') {
            // The person quit with an update waiting: Yak Quick comes back, the window never shows, and the app quits again.
            const fiveSeconds = new Promise((resolve) => setTimeout(resolve, 5000));
            void Promise.race([ensureQuickRunning(quickLink, startQuick), fiveSeconds])
                .catch(() => {})
                .finally(() => app.quit());
            return;
        }
        let updates: AutoUpdates | null = null;
        const builtShell = buildShell({ startHidden: marker === 'after-update', startQuick, restartToUpdate: () => updates?.restartToUpdate() });
        shell = builtShell;

        builtShell.restore(loadPersistedWindow());
        for (const url of pendingDeepLinks.splice(0)) void builtShell.openDeepLink(url);

        if (shouldCheckForUpdates(buildSettings, app.isPackaged) && buildSettings.updateFeedUrl !== null) {
            // The update installs when the app quits (Yak Quick starts again after), when the person clicks "Restart to update", or after a day hidden and ten idle minutes.
            updates = startAutoUpdates(buildSettings.updateFeedUrl, (version) => builtShell.announceUpdateReady(version), undefined, { onStaged: () => builtShell.announceUpdateStaged() });
        }
        installMenu(builtShell, updates);
    });
}

app.on('activate', () => void showMainWindow());

app.on('will-quit', () => quickLink.close());

// On macOS the window hides instead of closing, so the app stays in the Dock; elsewhere closing the last window quits.
app.on('window-all-closed', () => {
    if (process.platform !== 'darwin') app.quit();
});
