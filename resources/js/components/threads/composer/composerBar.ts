import type { ThreadComposer, ThreadNotice } from '@/types/threads';

export type ComposerBar = { kind: 'working'; label: string; since: string | null; next: string | null } | { kind: 'saving'; since: string } | { kind: 'conflicts'; rowId: number; label: string } | null;

/**
 * The bar on top of the composer: what Yak does now, the changes of a finished turn that are not saved yet, or the merge
 * conflicts that nobody works on. The notice of a failed push says itself that changes are not saved.
 */
export function composerBar({ turn, conflicts = null, savingSince = null }: Pick<ThreadComposer, 'turn' | 'conflicts' | 'savingSince'>, queuedCount: number, noticeKind: ThreadNotice['kind'] | null = null): ComposerBar {
    const unsavedSince = noticeKind === 'push_failed' ? null : savingSince;

    if (turn !== null && turn.isRunning) {
        const notes = [unsavedSince === null ? null : 'earlier changes not saved yet', conflicts?.state !== 'waiting' ? null : queuedCount > 0 ? 'merge conflicts queued' : 'merge conflicts next', queuedCount === 0 ? null : `${queuedCount} queued`].filter((note) => note !== null);

        return conflicts?.state === 'fixing'
            ? { kind: 'working', label: 'Fixing merge conflicts', since: turn.startedAt, next: null }
            : { kind: 'working', label: 'Yak is working', since: turn.startedAt, next: notes.join(' · ') || null };
    }

    // Nobody works on conflicts in this state, so the changes on their way come first.
    if (unsavedSince !== null && (turn !== null || conflicts === null || conflicts.state === 'none')) {
        return { kind: 'saving', since: unsavedSince };
    }

    if (conflicts === null || turn !== null) {
        return null;
    }

    switch (conflicts.state) {
        case 'pushing':
            return { kind: 'working', label: 'Pushing', since: conflicts.since, next: null };
        case 'waiting':
        case 'fixing':
            return { kind: 'working', label: 'Fixing merge conflicts', since: null, next: null };
        case 'none':
            return conflicts.canFix ? { kind: 'conflicts', rowId: conflicts.rowId, label: `Conflicts with ${conflicts.base}` } : null;
    }
}
