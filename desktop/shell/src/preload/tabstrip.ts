import { contextBridge, ipcRenderer, type IpcRendererEvent } from 'electron';
import type { NavState, StripState } from '../main/shell';

export type TabStripBridge = {
    onState(callback: (state: StripState) => void): () => void;
    onNav(callback: (nav: NavState) => void): () => void;
    newTab(): void;
    switchInstallation(id: string): void;
    closeTab(id: number): void;
    activate(id: number): void;
    reorder(from: number, to: number): void;
    back(): void;
    forward(): void;
};

const bridge: TabStripBridge = {
    onState(callback) {
        const listener = (_event: IpcRendererEvent, state: StripState) => callback(state);
        ipcRenderer.on('tabs:state', listener);
        return () => ipcRenderer.removeListener('tabs:state', listener);
    },
    onNav(callback) {
        const listener = (_event: IpcRendererEvent, nav: NavState) => callback(nav);
        ipcRenderer.on('tabs:nav', listener);
        return () => ipcRenderer.removeListener('tabs:nav', listener);
    },
    newTab: () => ipcRenderer.send('tabs:new'),
    switchInstallation: (id) => ipcRenderer.send('installations:switch', id),
    closeTab: (id) => ipcRenderer.send('tabs:close', id),
    activate: (id) => ipcRenderer.send('tabs:activate', id),
    reorder: (from, to) => ipcRenderer.send('tabs:reorder', from, to),
    back: () => ipcRenderer.send('tabs:back'),
    forward: () => ipcRenderer.send('tabs:forward'),
};

contextBridge.exposeInMainWorld('tabStrip', bridge);
