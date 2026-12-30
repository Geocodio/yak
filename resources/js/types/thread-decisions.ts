import type { PersonRef } from '@/types/people';

/** One decision as the thread shows it; mirrors `ThreadDecisionData::for()` and is replaced whole by id. */
export type ThreadDecision = {
    id: number;
    /** `choice` is a pair of pages Yak offers; `titles` names them. The variants are then the two file paths. */
    kind: 'conflict' | 'choice';
    titles: { a: string; b: string } | null;
    state: 'open' | 'variants' | 'settled' | 'withdrawn';
    raisedBy: PersonRef | null;
    first: { person: PersonRef; text: string; isDone: boolean; version: number | null };
    second: { person: PersonRef; text: string };
    reason: string;
    outputKind: 'code' | 'shared_file';
    file: { artifactId: string; fileName: string } | null;
    variants: { a: string; b: string } | null;
    choice: 'first' | 'second' | 'both' | null;
    decidedBy: PersonRef | null;
    decidedAt: string | null;
    preferences: { person: PersonRef; variant: 'a' | 'b' }[];
    pick: 'a' | 'b' | 'mix' | null;
    mixText: string | null;
    pickedBy: PersonRef | null;
    pickedAt: string | null;
    withdrawnBy: PersonRef | null;
    withdrawnAt: string | null;
};

export type DecisionChoiceKey = 'first' | 'second' | 'both';
export type VariantKey = 'a' | 'b';

/** What a view of the two variants shows: one of them, or both next to each other. */
export type VariantSegment = 'both' | VariantKey;
export type ShownVariants = { decisionId: number; segment: VariantSegment };
