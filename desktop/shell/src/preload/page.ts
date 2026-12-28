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
        onUpdateReady(callback: (version: string) => void): () => void {
            const listener = (_event: IpcRendererEvent, version: string): void => callback(version);
            ipcRenderer.on('desktop:update-ready', listener);
            void ipcRenderer.invoke('desktop:update-version').then((version: string | null) => {
                if (version !== null) callback(version);
            });
            return () => ipcRenderer.removeListener('desktop:update-ready', listener);
        },
        onPreviewFrameFailed(callback: (failure: { url: string; code: number; reason: string }) => void): () => void {
            const listener = (_event: IpcRendererEvent, failure: { url: string; code: number; reason: string }): void => callback(failure);
            ipcRenderer.on('desktop:frame-failed', listener);
            return () => ipcRenderer.removeListener('desktop:frame-failed', listener);
        },
        onPreviewFrameLoaded(callback: () => void): () => void {
            const listener = (): void => callback();
            ipcRenderer.on('desktop:frame-loaded', listener);
            return () => ipcRenderer.removeListener('desktop:frame-loaded', listener);
        },
    });
}
