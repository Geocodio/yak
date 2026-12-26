type PhoneAppMessage =
    | { type: 'openSettings' }
    /** Opens a pane of a thread in a window of its own. */
    | { type: 'openPane'; threadId: string; pane: string }
    /** Opens a page of Yak in the main window; the window of a pane stays on its thread. */
    | { type: 'openInMain'; path: string }
    | { type: 'closeWindow' };

type AppWindow = { webkit?: { messageHandlers?: { yakApp?: { postMessage: (message: PhoneAppMessage) => void } } }; yakAppOpensPanes?: boolean };

/** What the iPhone, iPad and visionOS app offers the pages in its web view; null in a browser and in the Mac app. */
export function phoneApp(): { post: (message: PhoneAppMessage) => void } | null {
    const handler = (globalThis as AppWindow).webkit?.messageHandlers?.yakApp;

    return handler === undefined ? null : { post: (message) => handler.postMessage(message) };
}

/** True on an iPad and a headset, where the app can open a pane in a window of its own. An older app says nothing. */
export function canOpenPanes(): boolean {
    return phoneApp() !== null && (globalThis as AppWindow).yakAppOpensPanes === true;
}
