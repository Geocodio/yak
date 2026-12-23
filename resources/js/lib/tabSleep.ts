import { hasMutationsInFlight } from '@/threads/realtime/useRefreshThreadProps';
import { hasUnsavedText } from './useNewVersion';

declare global {
    interface Window {
        /** The Mac app asks this before it unloads a background tab; a page without it is never unloaded. */
        yakCanSleep?: () => boolean;
    }
}

/** What lives only in the open page: a shell, a sub-thread, the app in the preview, a page someone made, an open dialog. */
const LIVES_IN_THE_PAGE = ['.xterm', '[data-testid="sub-thread-frame"]', '[data-testid="preview-frame"]', '[data-testid="output-frame"]', '[role="dialog"]', '[role="alertdialog"]'].join(', ');

/** The composer's text comes back from the server, but a tab with a message half written stays as the person left it. */
function hasMessageInComposer(): boolean {
    return Array.from(document.querySelectorAll<HTMLTextAreaElement>('[data-testid="thread-composer"] textarea')).some((field) => field.value.trim() !== '');
}

/** Edited API requests are kept per browser tab, and a tab that wakes up starts with empty tab storage. */
function hasEditedApiRequests(): boolean {
    return Object.keys(sessionStorage).some((key) => key.startsWith('yak.apiDrafts.') && sessionStorage.getItem(key) !== '{}');
}

function canSleep(): boolean {
    return !hasMutationsInFlight() && !hasUnsavedText() && !hasMessageInComposer() && !hasEditedApiRequests() && document.querySelector(LIVES_IN_THE_PAGE) === null;
}

export function installTabSleep(): void {
    window.yakCanSleep = canSleep;
}
