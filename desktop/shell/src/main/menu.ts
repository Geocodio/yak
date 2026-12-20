import { app, dialog, Menu, type MenuItemConstructorOptions } from 'electron';
import type { Shell } from './shell';
import { decideCloseTab } from './TabManager';
import { runUpdateCheck } from './updateCheck';
import type { AutoUpdates } from './updater';

/**
 * Standard macOS menu plus the tab vocabulary. The Edit menu is not optional
 * chrome: without its clipboard roles, ⌘C/⌘V/⌘X do nothing inside the web
 */
export function installMenu(shell: Shell, updates: AutoUpdates | null): void {
    const jumpItems: MenuItemConstructorOptions[] = [1, 2, 3, 4, 5, 6, 7, 8].map((slot) => ({
        label: `Tab ${slot}`,
        accelerator: `Cmd+${slot}`,
        click: () => shell.tabs.activateAt(slot - 1),
    }));

    const template: MenuItemConstructorOptions[] = [
        {
            label: app.name,
            submenu: [
                { role: 'about' },
                {
                    label: 'Check for Updates…',
                    click: () =>
                        void runUpdateCheck({
                            checkNow: updates === null ? null : () => updates.checkNow(),
                            currentVersion: app.getVersion(),
                            showDialog: async ({ message, detail, buttons }) => {
                                const options = { type: 'info' as const, message, detail, buttons, defaultId: 0, cancelId: buttons.length - 1 };
                                const window = shell.window.isDestroyed() || !shell.window.isVisible() ? null : shell.window;
                                return (window === null ? await dialog.showMessageBox(options) : await dialog.showMessageBox(window, options)).response;
                            },
                            restartToUpdate: () => shell.restartToUpdate(),
                        }),
                },
                { type: 'separator' },
                { role: 'hide' },
                { role: 'hideOthers' },
                { role: 'unhide' },
                { type: 'separator' },
                { role: 'quit' },
            ],
        },
        {
            label: 'File',
            submenu: [
                {
                    label: 'New Tab',
                    accelerator: 'Cmd+T',
                    click: () => shell.newTab(),
                },
                {
                    label: 'Close Tab',
                    accelerator: 'Cmd+W',
                    click: () => {
                        if (decideCloseTab(shell.tabs.scoped.length) === 'closeWindow') {
                            shell.window.close();
                            return;
                        }
                        const { activeId } = shell.tabs.state;
                        if (activeId !== null) shell.tabs.close(activeId);
                    },
                },
            ],
        },
        { role: 'editMenu' },
        {
            label: 'View',
            submenu: [
                {
                    label: 'Back',
                    accelerator: 'Cmd+[',
                    click: () => shell.navigateActiveTab('back'),
                },
                {
                    label: 'Forward',
                    accelerator: 'Cmd+]',
                    click: () => shell.navigateActiveTab('forward'),
                },
                { type: 'separator' },
                {
                    label: 'Reload Tab',
                    accelerator: 'Cmd+R',
                    click: () => shell.reloadActiveTab(),
                },
                { type: 'separator' },
                { type: 'separator' },
                {
                    label: 'Developer Tools',
                    accelerator: 'Alt+Cmd+I',
                    click: () => shell.toggleDevTools(),
                },
                { role: 'togglefullscreen' },
            ],
        },
        {
            label: 'Window',
            submenu: [
                { role: 'minimize' },
                { role: 'zoom' },
                { type: 'separator' },
                {
                    label: 'Next Tab',
                    accelerator: 'Ctrl+Tab',
                    click: () => shell.tabs.cycle(1),
                },
                {
                    label: 'Previous Tab',
                    accelerator: 'Ctrl+Shift+Tab',
                    click: () => shell.tabs.cycle(-1),
                },
                ...jumpItems,
                {
                    label: 'Last Tab',
                    accelerator: 'Cmd+9',
                    click: () => shell.tabs.activateLast(),
                },
            ],
        },
    ];

    Menu.setApplicationMenu(Menu.buildFromTemplate(template));
}
