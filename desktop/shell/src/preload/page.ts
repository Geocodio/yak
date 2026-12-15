import { contextBridge, ipcRenderer, type IpcRendererEvent } from 'electron';

const argument = (name: string): string | undefined => process.argv.find((value) => value.startsWith(`--${name}=`))?.slice(name.length + 3);

// The page decides at every load: only a page of the installation's own origin gets the bridge. The main process checks the sender again on every message.
if (location.origin === argument('yak-origin')) {
    contextBridge.exposeInMainWorld('yakDesktop', {
        version: argument('yak-version') ?? '',
        setTabStatus: (status: string): void => ipcRenderer.send('desktop:tab-status', status),
        restartToUpdate: (): void => {
            if (navigator.userActivation.isActive) ipcRenderer.send('desktop:restart-to-update');
        },
        /** Calls back with whether the person can see this tab, now and at every change; returns the unsubscribe. */
        onShownChange(callback: (isShown: boolean) => void): () => void {
            const listener = (_event: IpcRendererEvent, isShown: boolean): void => callback(isShown);
            ipcRenderer.on('desktop:shown', listener);
            void ipcRenderer.invoke('desktop:is-shown').then((isShown: boolean) => callback(isShown));
            return () => ipcRenderer.removeListener('desktop:shown', listener);
        },
        onUpdateReady(callback: (version: string) => void): () => void {
            const listener = (_event: IpcRendererEvent, version: string): void => callback(version);
            ipcRenderer.on('desktop:update-ready', listener);
            void ipcRenderer.invoke('desktop:update-version').then((version: string | null) => {
                if (version !== null) callback(version);
            });
            return () => ipcRenderer.removeListener('desktop:update-ready', listener);
        },
    });
}
