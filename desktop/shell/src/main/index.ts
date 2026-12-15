import { app } from 'electron';
import { buildSettings } from './buildSettings';
import { homeUrl, resolveAppUrl } from './config';
import { installMenu } from './menu';
import { loadPersistedTabs, sameOriginTabs } from './persistence';
import { buildShell, type Shell } from './shell';
import { shouldCheckForUpdates, startAutoUpdates } from './updater';

let shell: Shell | null = null;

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

        if (shouldCheckForUpdates(buildSettings, app.isPackaged) && buildSettings.updateFeedUrl !== null) {
            // The update installs when the app quits; nothing restarts it behind the person's back.
            startAutoUpdates(buildSettings.updateFeedUrl, () => {});
        }
    });
}

app.on('activate', () => {
    shell?.window.show();
});

app.on('window-all-closed', () => app.quit());
