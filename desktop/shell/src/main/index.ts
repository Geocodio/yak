import { app } from 'electron';
import { homeUrl, resolveAppUrl } from './config';
import { installMenu } from './menu';
import { loadPersistedTabs, sameOriginTabs } from './persistence';
import { buildShell, type Shell } from './shell';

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
    });
}

app.on('activate', () => {
    shell?.window.show();
});

app.on('window-all-closed', () => app.quit());
