/** The only list of hotkeys. Components bind a key through `PaletteAction.shortcut`, never directly. */
export const SHORTCUTS = {
    openPalette: { keys: ['mod', 'K'], label: 'Open the command palette', group: 'General' },
    askYak: { keys: ['mod', 'J'], label: 'Your conversation with Yak', group: 'General' },
    showShortcuts: { keys: ['?'], label: 'Keyboard shortcuts', group: 'General' },
    newThread: { keys: ['mod', 'shift', 'O'], label: 'New thread', group: 'General' },
    toggleSidebar: { keys: ['['], label: 'Toggle the sidebar', group: 'General' },
    goHome: { keys: ['G', 'H'], label: 'Go to Home', group: 'General' },
    nextNeedsYou: { keys: ['G', 'N'], label: 'Next thread that needs you', group: 'General' },
    nextQuestion: { keys: ['G', 'Q'], label: 'Next thread with a question for you', group: 'General' },
    openPreview: { keys: ['G', 'P'], label: 'Open preview in a new window', group: 'Thread' },
    showFiles: { keys: ['G', 'F'], label: 'Show files', group: 'Thread' },
    showTerminal: { keys: ['G', 'T'], label: 'Show terminal', group: 'Thread' },
    showConversation: { keys: ['G', 'C'], label: 'Show conversation', group: 'Thread' },
    openPullRequest: { keys: ['G', 'R'], label: 'Open pull request on GitHub', group: 'Thread' },
    openAllPullRequests: { keys: ['G', 'O'], label: 'Open all pull requests in merge order', group: 'Thread' },
    startPlan: { keys: ['G', 'S'], label: 'Start the plan', group: 'Board' },
    showBoard: { keys: ['G', 'A'], label: 'Show the board', group: 'Board' },
    nextBoardRow: { keys: ['J'], label: 'Next row', group: 'Board' },
    previousBoardRow: { keys: ['K'], label: 'Previous row', group: 'Board' },
    filterChangedFiles: { keys: ['/'], label: 'Filter changed files', group: 'Changes' },
    addNote: { keys: ['N'], label: 'Add note', group: 'Preview' },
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

/** The keycaps to render for a shortcut, with `mod` and `shift` resolved for the platform. */
export function keycapsFor(id: ShortcutId, isMac: boolean): string[] {
    const modifiers: Record<string, string> = isMac ? { mod: '⌘', shift: '⇧' } : { mod: 'Ctrl', shift: 'Shift' };

    return SHORTCUTS[id].keys.map((key) => modifiers[key] ?? key);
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
 * pass plain keys only (no ctrl, meta or alt); `mod` shortcuts are not handled here.
 */
export function createSequenceMatcher(timeoutMilliseconds: number): (key: string, now: number) => ShortcutId | null {
    let pendingKey: string | null = null;
    let pendingSince = 0;

    return (key, now) => {
        const pressed = key.toUpperCase();
        const firstKey = pendingKey !== null && now - pendingSince <= timeoutMilliseconds ? pendingKey : null;
        pendingKey = null;

        if (firstKey !== null) {
            const sequence = shortcutEntries.find(([, shortcut]) => shortcut.keys.length === 2 && shortcut.keys[0] === firstKey && shortcut.keys[1] === pressed);
            if (sequence) {
                return sequence[0];
            }
        }

        const single = shortcutEntries.find(([, shortcut]) => shortcut.keys.length === 1 && shortcut.keys[0] === pressed);
        if (single) {
            return single[0];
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

/** True while focus is somewhere the user is typing, where hotkeys must stay quiet. */
export function isTypingTarget(element: { tagName?: string; isContentEditable?: boolean } | null): boolean {
    if (element === null) {
        return false;
    }

    return element.isContentEditable === true || ['INPUT', 'TEXTAREA', 'SELECT'].includes(element.tagName ?? '');
}
