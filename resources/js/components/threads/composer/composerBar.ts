import type { ThreadComposer } from '@/types/threads';

export type ComposerBar = { kind: 'working'; label: string; since: string | null; next: string | null } | { kind: 'conflicts'; rowId: number; label: string } | null;

/** The bar on top of the composer: what Yak does now, or the merge conflicts that nobody works on. */
export function composerBar({ turn, conflicts = null }: Pick<ThreadComposer, 'turn' | 'conflicts'>, hasQueue: boolean): ComposerBar {
    if (turn !== null && turn.isRunning) {
        return conflicts?.state === 'fixing'
            ? { kind: 'working', label: 'Fixing merge conflicts', since: turn.startedAt, next: null }
            : { kind: 'working', label: 'Yak is working', since: turn.startedAt, next: conflicts?.state !== 'waiting' ? null : hasQueue ? 'merge conflicts queued' : 'merge conflicts next' };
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
