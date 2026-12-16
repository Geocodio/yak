export type ComposerMode = 'ask' | 'comment';

/**
 * Whether the composer shows the Ask Yak / Comment switch, and whether a send stores a comment.
 * The switch shows on any thread someone else can see (a team thread, a shared private thread, or one shared with the
 * viewer), so a person can leave a comment before anyone else has worked in it or has it open. On a private thread
 * nobody else can see, it shows only with the multiplayer layer.
 * Comment mode outlives the multiplayer layer: when the other person leaves or the socket drops, text typed as a
 * comment stays a comment and is never sent to Claude as a request.
 */
export function composerModeState({ isLayerOn, isSeenByOthers, mode, disabled }: { isLayerOn: boolean; isSeenByOthers: boolean; mode: ComposerMode; disabled: boolean }): { hasModeSwitch: boolean; isComment: boolean } {
    const hasModeSwitch = (isLayerOn || isSeenByOthers || mode === 'comment') && !disabled;

    return { hasModeSwitch, isComment: hasModeSwitch && mode === 'comment' };
}

/** Whether anyone besides the viewer can see the thread. */
export function isSeenByOthers(thread: { visibility: 'team' | 'private'; sharedWithCount: number; isOwner: boolean }): boolean {
    return thread.visibility === 'team' || thread.sharedWithCount > 0 || !thread.isOwner;
}
