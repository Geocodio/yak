const storageKey = 'yak.newThreadPrompt';

/**
 * The prompt typed into the start form, kept in this browser so a closed dialog, tab or window does not lose it.
 * Storage can be missing or full (private windows); the form then works as before, without a saved draft.
 */
export function readPromptDraft(): string {
    try {
        return window.localStorage.getItem(storageKey) ?? '';
    } catch {
        return '';
    }
}

export function savePromptDraft(prompt: string): void {
    try {
        if (prompt.trim() === '') {
            window.localStorage.removeItem(storageKey);
        } else {
            window.localStorage.setItem(storageKey, prompt);
        }
    } catch {
        // Without storage there is no draft to keep.
    }
}
