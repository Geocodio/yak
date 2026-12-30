export type PhoneTabId = 'chat' | 'preview' | 'files' | 'terminal' | 'agents' | 'review' | 'overview';

export type PhoneTab = { id: PhoneTabId; label: string };

const DOCK_TABS: PhoneTab[] = [
    { id: 'preview', label: 'Preview' },
    { id: 'files', label: 'Files' },
    { id: 'terminal', label: 'Terminal' },
    { id: 'agents', label: 'Subagents' },
    { id: 'review', label: 'Feedback' },
];

export const DOCK_TAB_IDS = DOCK_TABS.map((tab) => tab.id);

/** Chat and Overview always show, first; Preview, Files, Terminal, Subagents and Feedback show only when a dock panel with that id is registered. */
export function phoneTabs(registeredDockIds: string[], isIdea = false): PhoneTab[] {
    // An idea is its talk and its picture; what else there is opens from the talk.
    if (isIdea) {
        return [{ id: 'chat', label: 'Talk' }, { id: 'preview', label: 'Picture' }];
    }

    return [{ id: 'chat', label: 'Chat' }, { id: 'overview', label: 'Overview' }, ...DOCK_TABS.filter((tab) => registeredDockIds.includes(tab.id))];
}

/** Reads the active dock panel id from a `#panel=preview` hash (or `#panel=thread:<id>` for a sub-thread beside its parent); anything else is no panel. The retired `changes` id opens Files. */
export function parseDockHash(hash: string): string | null {
    const match = /^#panel=([a-z][a-z0-9-]*|thread:[A-Za-z0-9_-]{1,64})$/.exec(hash);

    if (match === null) {
        return null;
    }

    return match[1] === 'changes' ? 'files' : match[1];
}

export function dockHashFor(id: string | null): string {
    return id === null ? '' : `#panel=${id}`;
}

/** The dock panel a phone tab shows; Chat and Overview show none. */
export function phoneDockIdFor(tab: PhoneTabId): string | null {
    return DOCK_TABS.some((entry) => entry.id === tab) ? tab : null;
}

/** The phone tab that shows a dock panel; an unknown or closed panel falls back to Chat. */
export function phoneTabIdFor(dockId: string | null): PhoneTabId {
    return DOCK_TABS.find((entry) => entry.id === dockId)?.id ?? 'chat';
}
