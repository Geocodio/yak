export type ComposerMode = 'ask' | 'comment';

/**
 * Whether the composer shows the Ask Claude / Comment switch, and whether a send stores a comment.
 * Comment mode outlives the multiplayer layer: when the other person leaves or the socket drops, text typed as a
 * comment stays a comment and is never sent to Claude as a request.
 */
export function composerModeState({ isLayerOn, mode, disabled }: { isLayerOn: boolean; mode: ComposerMode; disabled: boolean }): { hasModeSwitch: boolean; isComment: boolean } {
    const hasModeSwitch = (isLayerOn || mode === 'comment') && !disabled;

    return { hasModeSwitch, isComment: hasModeSwitch && mode === 'comment' };
}
