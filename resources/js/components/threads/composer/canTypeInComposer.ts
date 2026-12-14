/** The composer states that show a message box which takes no text. */
const STATES_WITHOUT_INPUT = ['disabled_closed', 'disabled_computer', 'disabled_blocked', 'readonly', 'legacy'];

/** Whether the thread page shows a message box that can take text now. Offline it can: the text waits to be sent. */
export function canTypeInComposer({ composerState, isClosed, noticeKind, isEmbed }: { composerState: string; isClosed: boolean; noticeKind: string | null; isEmbed: boolean }): boolean {
    return !isEmbed && !isClosed && noticeKind !== 'repository_became_public' && !STATES_WITHOUT_INPUT.includes(composerState);
}
