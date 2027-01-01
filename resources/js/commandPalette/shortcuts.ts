/** The only list of hotkeys. Components bind a key through `PaletteAction.shortcut`, never directly. */
export const SHORTCUTS = {
    openPalette: { keys: ['mod', 'K'], label: 'Open the command palette', group: 'General' },
    askYak: { keys: ['mod', 'J'], label: 'Your conversation with Yak', group: 'General' },
    showShortcuts: { keys: ['?'], label: 'Keyboard shortcuts', group: 'General' },
    newThread: { keys: ['mod', 'shift', 'O'], label: 'New thread', group: 'General' },
    toggleSidebar: { keys: ['['], label: 'Toggle the sidebar', group: 'General' },
    goHome: { keys: ['G', 'H'], label: 'Go to Home', group: 'General' },
    goThreads: { keys: ['G', 'L'], label: 'Go to your threads', group: 'General' },
    goReviews: { keys: ['G', 'V'], label: 'Go to Reviews', group: 'General' },
    goIdeas: { keys: ['G', 'I'], label: 'Go to Ideas', group: 'General' },
    goAutomations: { keys: ['G', 'U'], label: 'Go to Automations', group: 'General' },
    goObservations: { keys: ['G', 'B'], label: 'Go to Observations', group: 'General' },
    goChangelog: { keys: ['G', 'W'], label: "See what's new", group: 'General' },
    openSettings: { keys: ['G', ','], label: 'Open settings', group: 'General' },
    nextNeedsYou: { keys: ['G', 'N'], label: 'Next thread that needs you', group: 'General' },
    nextQuestion: { keys: ['G', 'Q'], label: 'Next thread with a question for you', group: 'General' },
    openPreview: { keys: ['G', 'P'], label: 'Open preview in a new window', group: 'Thread' },
    showFiles: { keys: ['G', 'F'], label: 'Show files', group: 'Thread' },
    showTerminal: { keys: ['G', 'T'], label: 'Show terminal', group: 'Thread' },
    showConversation: { keys: ['G', 'C'], label: 'Show conversation', group: 'Thread' },
    openPullRequest: { keys: ['G', 'R'], label: 'Open pull request on GitHub', group: 'Thread' },
    openReviews: { keys: ['G', 'R'], label: 'Go to Reviews, outside a thread', group: 'General' },
    openAllPullRequests: { keys: ['G', 'O'], label: 'Open all pull requests in merge order', group: 'Thread' },
    startPlan: { keys: ['G', 'S'], label: 'Start the plan', group: 'Board' },
    showBoard: { keys: ['G', 'A'], label: 'Show the board', group: 'Board' },
    nextBoardRow: { keys: ['J'], label: 'Next row', group: 'Board' },
    previousBoardRow: { keys: ['K'], label: 'Previous row', group: 'Board' },
    filterChangedFiles: { keys: ['/'], label: 'Filter changed files', group: 'Changes' },
    addNote: { keys: ['N'], label: 'Add note', group: 'Preview' },
    findChangedFile: { keys: ['mod', 'P'], label: 'Find a changed file', group: 'Review' },
    findChangedFileByLetter: { keys: ['T'], label: 'Find a changed file', group: 'Review' },
    viewFile: { keys: ['V'], label: 'Mark the file as viewed', group: 'Review' },
    nextFile: { keys: ['N'], label: 'Next file', group: 'Review' },
    toggleSplitDiff: { keys: ['mod', 'B'], label: 'Unified or split', group: 'Review' },
    toggleUnchangedCode: { keys: ['alt', 'E'], label: 'Show or hide all unchanged code', group: 'Review' },
    toggleComments: { keys: ['I'], label: 'Show or hide comments', group: 'Review' },
    pickCommits: { keys: ['C'], label: 'Pick commits', group: 'Review' },
    toggleFullWindow: { keys: ['.'], label: 'Full window', group: 'Review' },
    sendReview: { keys: ['mod', 'shift', 'Enter'], label: 'Send the review', group: 'Review' },
    askReviewer: { keys: ['Q'], label: 'Ask a reviewer', group: 'Review' },
} as const;

export type ShortcutId = keyof typeof SHORTCUTS;

/** Keys that only work inside the open palette; listed in the shortcuts dialog for display. */
export const PALETTE_KEYS: { keys: string[]; label: string }[] = [
    { keys: ['Enter'], label: 'Run the selected action' },
    { keys: ['Tab'], label: 'More actions for a result' },
    { keys: ['Backspace'], label: 'Go back one step' },
    { keys: ['Esc'], label: 'Close' },
];

/** Keys the focused board row handles itself, because the global listener reads single characters only. */
export const BOARD_ROW_KEYS: { keys: string[]; label: string }[] = [{ keys: ['Enter'], label: 'Open the row' }];

/** Keys of the review page that its own parts handle: a click with a key, a text field, and leaving a mode. */
export const REVIEW_PART_KEYS: { keys: string[]; label: string }[] = [
    { keys: ['Esc'], label: 'Leave the full window' },
    { keys: ['shift', 'Click'], label: 'Select several lines' },
    { keys: ['mod', 'Enter'], label: 'Save the comment' },
    { keys: ['mod', 'G'], label: 'Suggest a changed line' },
    { keys: ['Esc', 'Tab'], label: 'Leave the terminal' },
];

/** The keycaps to render for a shortcut, with `mod` and `shift` resolved for the platform. */
export function keycapsFor(id: ShortcutId, isMac: boolean): string[] {
    return keycaps(SHORTCUTS[id].keys, isMac);
}

/** True for keys that are pressed one after the other, such as G and then H. */
export function isSequence(id: ShortcutId): boolean {
    const keys: readonly string[] = SHORTCUTS[id].keys;

    return keys.length > 1 && !['mod', 'shift', 'alt'].includes(keys[0]);
}

export function keycaps(keys: readonly string[], isMac: boolean): string[] {
    const modifiers: Record<string, string> = isMac ? { mod: '⌘', shift: '⇧', alt: '⌥' } : { mod: 'Ctrl', shift: 'Shift', alt: 'Alt' };

    return keys.map((key) => modifiers[key] ?? key);
}

/** One-line text for a tooltip: "⌘K" on Mac, "Ctrl+K" elsewhere. */
export function shortcutLabel(id: ShortcutId, isMac: boolean): string {
    return keycapsFor(id, isMac).join(isMac ? '' : '+');
}

const shortcutEntries = Object.entries(SHORTCUTS) as [ShortcutId, { keys: readonly string[] }][];

/**
 * Matches single keys and two-key sequences against `SHORTCUTS`. A sequence
 * lapses when the second key arrives more than `timeoutMilliseconds` after the
 * first. A key that does not complete a sequence is read as a fresh key. Callers
 * pass plain keys only (no ctrl, meta or alt); `mod` shortcuts are not handled here. Two pages can give the same keys
 * another meaning: `isBound` says which shortcuts the open page has.
 */
export function createSequenceMatcher(timeoutMilliseconds: number, isBound: (id: ShortcutId) => boolean = () => true): (key: string, now: number) => ShortcutId | null {
    const pick = (isPressed: (keys: readonly string[]) => boolean): ShortcutId | null => {
        const ids = shortcutEntries.filter(([, { keys }]) => isPressed(keys)).map(([id]) => id);

        return ids.find(isBound) ?? ids[0] ?? null;
    };
    let pendingKey: string | null = null;
    let pendingSince = 0;

    return (key, now) => {
        const pressed = key.toUpperCase();
        const firstKey = pendingKey !== null && now - pendingSince <= timeoutMilliseconds ? pendingKey : null;
        pendingKey = null;

        if (firstKey !== null) {
            const sequence = pick((keys) => keys.length === 2 && keys[0] === firstKey && keys[1] === pressed);
            if (sequence !== null) {
                return sequence;
            }
        }

        const single = pick((keys) => keys.length === 1 && keys[0] === pressed);
        if (single !== null) {
            return single;
        }

        if (shortcutEntries.some(([, shortcut]) => shortcut.keys.length === 2 && shortcut.keys[0] === pressed)) {
            pendingKey = pressed;
            pendingSince = now;
        }

        return null;
    };
}

/** The `mod` shortcut a keydown stands for. These work while the user types too. */
export function modifierShortcut(event: Pick<KeyboardEvent, 'key' | 'metaKey' | 'ctrlKey' | 'altKey' | 'shiftKey'>): 'openPalette' | 'newThread' | 'askYak' | null {
    if ((!event.metaKey && !event.ctrlKey) || event.altKey) {
        return null;
    }
    const pressed = event.key.toUpperCase();
    if (pressed === SHORTCUTS.openPalette.keys[1]) {
        return 'openPalette';
    }
    if (pressed === SHORTCUTS.askYak.keys[1] && !event.shiftKey) {
        return 'askYak';
    }

    return event.shiftKey && pressed === SHORTCUTS.newThread.keys[2] ? 'newThread' : null;
}

/** The keys with a modifier that only the review page has. The browser keeps them on every other page. */
export function reviewModifierShortcut(event: Pick<KeyboardEvent, 'key' | 'code' | 'metaKey' | 'ctrlKey' | 'altKey' | 'shiftKey'>): 'findChangedFile' | 'toggleSplitDiff' | 'toggleUnchangedCode' | 'sendReview' | null {
    const isMod = event.metaKey || event.ctrlKey;

    // With Alt a Mac writes an accent in place of the letter, so the key itself counts.
    if (event.altKey) {
        return event.code === 'KeyE' && !isMod && !event.shiftKey ? 'toggleUnchangedCode' : null;
    }

    if (!isMod) {
        return null;
    }

    if (event.shiftKey) {
        return event.key === 'Enter' ? 'sendReview' : null;
    }

    return event.key.toLowerCase() === 'p' ? 'findChangedFile' : event.key.toLowerCase() === 'b' ? 'toggleSplitDiff' : null;
}

/** True while focus is somewhere the user is typing, where hotkeys must stay quiet. */
export function isTypingTarget(element: { tagName?: string; isContentEditable?: boolean } | null): boolean {
    if (element === null) {
        return false;
    }

    return element.isContentEditable === true || ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName ?? '');
}
