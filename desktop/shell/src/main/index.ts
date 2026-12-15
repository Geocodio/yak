import { execFile } from 'node:child_process';
import { app } from 'electron';
import { buildSettings } from './buildSettings';
import { homeUrl, resolveAppUrl } from './config';
import { installMenu } from './menu';
import { quickLink } from './quick/sharedQuickLink';
import { ensureQuickRunning, quickAppPath, shouldRegisterLoginItem } from './quick/quickProcess';
import { loadPersistedTabs, sameOriginTabs } from './persistence';
import { buildShell, type Shell } from './shell';
import { shouldCheckForUpdates, startAutoUpdates } from './updater';

let shell: Shell | null = null;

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
        const builtShell = buildShell();
        shell = builtShell;
        installMenu(builtShell);

        const persisted = loadPersistedTabs();
        const restorable = persisted === null ? null : sameOriginTabs(persisted, resolveAppUrl());
        if (restorable !== null && restorable.urls.length > 0) {
            builtShell.tabs.restore(restorable);
        } else {
            builtShell.tabs.open(homeUrl());
        }

        if (app.isPackaged) {
            registerQuickLoginItem();
        }
        void ensureQuickRunning(quickLink, startQuick).then((result) => {
            if (result === 'unavailable') {
                console.warn('Yak Quick did not answer within ten seconds of being started.');
            }
        });

        if (shouldCheckForUpdates(buildSettings, app.isPackaged) && buildSettings.updateFeedUrl !== null) {
            // The update installs when the app quits; nothing restarts it behind the person's back.
            startAutoUpdates(buildSettings.updateFeedUrl, () => {});
        }
    });
}

app.on('activate', () => {
    shell?.window.show();
});

app.on('will-quit', () => quickLink.close());

app.on('window-all-closed', () => app.quit());
