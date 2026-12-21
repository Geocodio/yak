import type { ModelFamily } from '@/types/claudeAccounts';
import type { BoardRowState } from '@/types/redesign';

/** Mirrors the array shape in `App\Http\Resources\StackData`. */

export type StackChildState = 'starting' | 'queued' | 'working' | 'waiting' | 'done' | 'failed' | 'closed';

export type StackChild = {
    id: string;
    name: string;
    title: string;
    kind: string;
    model: string | null;
    effort: string | null;
    state: StackChildState;
    step: string | null;
    resultSummary: string | null;
    branch: string | null;
    repo: string | null;
    pullRequestUrl: string | null;
    ciStatus: string | null;
    filesChanged: number | null;
    queued: boolean;
    messagesPaused: boolean;
    takenOver: boolean;
    canOverride: boolean;
    /** When its first start failed for good; null when it started, or starts now. */
    startFailedAt: string | null;
};

export type StackMessageRow = {
    id: number;
    fromName: string;
    toName: string;
    kind: string;
    text: string;
    createdAt: string;
};

export type StackData = {
    rootId: string;
    isRoot: boolean;
    parent: { id: string; name: string; title: string } | null;
    children: StackChild[];
    /** `current` 0 means as many as fit. `oneMore` is the next higher number, or null when there is none. */
    limit: { current: number; max: number; oneMore: number | null; awake: number; waiting: number };
    maxChildren: number;
    models: ModelFamily[];
    parentAccountName: string | null;
    usage: { turnCount: number; costUsd: number; activeHours: number; note: string };
    messages: StackMessageRow[];
    canDrive: boolean;
    canStop: boolean;
    stoppedAt: string | null;
    addChild: { allowed: boolean; error: string | null; message: string | null };
    /** By thread id, in the words of the board; only on the page of a sub-thread. */
    boardStates?: Record<string, { state: BoardRowState; text: string; takenOver: string | null }> | null;
};
