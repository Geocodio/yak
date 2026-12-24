type PhoneAppMessage = { type: 'openSettings' };

/** What the iPhone app offers the pages in its web view; null in a browser and in the Mac app. */
export function phoneApp(): { post: (message: PhoneAppMessage) => void } | null {
    const handler = (globalThis as { webkit?: { messageHandlers?: { yakApp?: { postMessage: (message: PhoneAppMessage) => void } } } }).webkit?.messageHandlers?.yakApp;

    return handler === undefined ? null : { post: (message) => handler.postMessage(message) };
}
