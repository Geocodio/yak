import { cn } from '@geocodio/console-ui';
import { Ban, Circle, CircleCheck, CircleMinus, CircleQuestionMark, CircleX, LoaderCircle } from 'lucide-react';
import { formatSeconds } from '@/components/tasks/groupActivity';
import type { PipelineNodeState, PrReviewPipeline, PrReviewPipelineCandidate, PrReviewPipelineSpecialist } from '@/types/prReviews';

export type IconKind = PipelineNodeState | 'traced' | 'refuted' | 'question';

const ICON = 'size-4 shrink-0';

/** A node's state as a 16px lucide icon; the running ring holds still under reduced motion. */
export function StatusIcon({ kind, className }: { kind: IconKind; className?: string }) {
    switch (kind) {
        case 'done':
            return <CircleCheck aria-hidden className={cn(ICON, 'fill-ok text-ok [&>path]:stroke-panel', className)} />;
        case 'failed':
            return <CircleX aria-hidden className={cn(ICON, 'fill-fail text-fail [&>path]:stroke-panel', className)} />;
        case 'skipped':
            return <Ban aria-hidden className={cn(ICON, 'text-idle', className)} />;
        case 'traced':
            return <CircleCheck aria-hidden className={cn(ICON, 'text-body', className)} />;
        case 'refuted':
            return <CircleMinus aria-hidden className={cn(ICON, 'text-idle', className)} />;
        case 'question':
            return <CircleQuestionMark aria-hidden className={cn(ICON, 'text-info', className)} />;
        case 'running':
            return (
                <span aria-hidden className={cn('relative block size-4 shrink-0 text-info', className)}>
                    <Circle className="absolute inset-0 size-4 opacity-30" />
                    <LoaderCircle className="absolute inset-0 size-4 animate-spinner-spin motion-reduce:animate-none" />
                    <span className="absolute left-1/2 top-1/2 size-[6px] -translate-x-1/2 -translate-y-1/2 rounded-full bg-info" />
                </span>
            );
        default:
            return <Circle aria-hidden className={cn(ICON, 'text-faint', className)} />;
    }
}

export const STATE_LABEL: Record<PipelineNodeState, string> = { waiting: 'Waiting', running: 'Running', done: 'Done', failed: 'Failed', skipped: 'Skipped' };
export const STATE_TONE = { waiting: 'neutral', running: 'info', done: 'ok', failed: 'fail', skipped: 'neutral' } as const;

const OUTCOMES: Record<string, { icon: IconKind; label: string; short: string }> = {
    reproduced: { icon: 'done', label: 'Reproduced in the sandbox', short: 'Reproduced' },
    traced: { icon: 'traced', label: 'Traced through the code', short: 'Traced' },
    refuted: { icon: 'refuted', label: 'Refuted', short: 'Refuted' },
    unproven: { icon: 'question', label: 'Question for the author', short: 'Question' },
};
const PENDING: Record<PipelineNodeState, { icon: IconKind; label: string; short: string }> = {
    running: { icon: 'running', label: 'Proving now', short: 'Proving' },
    waiting: { icon: 'waiting', label: 'Waiting its turn', short: 'Waiting' },
    failed: { icon: 'failed', label: 'Stopped here', short: 'Stopped' },
    skipped: { icon: 'skipped', label: 'Never reached', short: 'Not reached' },
    done: { icon: 'traced', label: 'Proven', short: 'Proven' },
};

/** How a candidate's proof ended, or where it stands while it has no outcome. */
export function candidateOutcome(candidate: PrReviewPipelineCandidate) {
    if (candidate.outcome === null) {
        return PENDING[candidate.state];
    }

    return OUTCOMES[candidate.outcome] ?? { icon: 'traced' as const, label: candidate.outcome, short: candidate.outcome };
}

export const SEVERITY: Record<string, { tone: 'fail' | 'warn' | 'neutral'; label: string }> = {
    must_fix: { tone: 'fail', label: 'Must fix' },
    should_fix: { tone: 'warn', label: 'Should fix' },
    consider: { tone: 'neutral', label: 'Consider' },
};

export const EVENT: Record<string, { tone: 'ok' | 'fail' | 'neutral'; label: string }> = {
    APPROVE: { tone: 'ok', label: 'Approve' },
    REQUEST_CHANGES: { tone: 'fail', label: 'Request changes' },
    COMMENT: { tone: 'neutral', label: 'Comment' },
};

export const DECISION_LABEL = { yes: 'Yes', not_needed: 'Not needed', off: 'Off for this repository', failed: 'Could not plan' } as const;

/** Seconds between two ISO times, the second defaulting to `now` while the node runs; null when either end is unknown. */
export function seconds(from: string | null, to: string | null, now: number | null): number | null {
    const start = from === null ? Number.NaN : Date.parse(from);
    const end = to !== null ? Date.parse(to) : (now ?? Number.NaN);

    return Number.isNaN(start) || Number.isNaN(end) ? null : Math.max(0, (end - start) / 1000);
}

export function duration(from: string | null, to: string | null, now: number | null): string | null {
    const value = seconds(from, to, now);

    return value === null ? null : formatSeconds(value);
}

export function clock(iso: string | null): string | null {
    if (iso === null || Number.isNaN(Date.parse(iso))) {
        return null;
    }

    return new Date(iso).toLocaleTimeString();
}

/** `14:05:12 to 14:09:41 (4m 29s)` in the clock of the browser, or `to now` while it runs. */
export function span(from: string | null, to: string | null, now: number | null): string | null {
    const start = clock(from);
    const length = duration(from, to, now);

    return start === null || length === null ? null : `${start} to ${clock(to) ?? 'now'} (${length})`;
}

/** A model label's family, its first word: "Opus 5.5" reads "Opus". */
export const shortModel = (label: string) => label.split(' ')[0];

export const formatUsd = (usd: number) => `$${usd.toFixed(2)}`;

/** The cost of the whole run so far: the first review plus the lead and its specialists. */
export function totalCost(pipeline: PrReviewPipeline): number | null {
    const parts = [pipeline.first.costUsd, pipeline.lead.costUsd].filter((part): part is number => part !== null);

    return parts.length === 0 ? null : parts.reduce((sum, part) => sum + part, 0);
}

/** The last moment the run is known to have moved, or null while it runs. */
export function endedAt(pipeline: PrReviewPipeline): string | null {
    if (pipeline.state === 'running' || pipeline.state === 'queued') {
        return null;
    }

    const times = [pipeline.first.finishedAt, pipeline.postFirst.at, pipeline.lead.finishedAt, pipeline.postDeep.at].filter((time): time is string => time !== null && !Number.isNaN(Date.parse(time)));

    return times.sort((a, b) => Date.parse(a) - Date.parse(b)).at(-1) ?? null;
}

export function hasDeepReview(pipeline: PrReviewPipeline): boolean {
    return pipeline.lead.state !== 'skipped';
}

export const runNodeId = (name: string, run: number) => `run-${name}-${run}`;

/** The id of the node a specialist draws: its group box, or its one run's node. */
export const specialistNodeId = (specialist: PrReviewPipelineSpecialist) => `specialist-${specialist.name}`;

/** One line for the card head that says where the run stands. */
export function summary(pipeline: PrReviewPipeline): string {
    const { first, decision, lead, merge, prove, postDeep } = pipeline;
    const runs = pipeline.specialists.flatMap((specialist) => specialist.runs);
    const reported = runs.filter((run) => run.state === 'done' || run.state === 'failed').length;

    if (pipeline.state === 'queued') {
        return 'Queued.';
    }

    if (first.state === 'running') {
        return 'The first review is running.';
    }

    if (first.state === 'failed') {
        return 'The review did not finish.';
    }

    if (!hasDeepReview(pipeline)) {
        return decision.result === 'off' ? 'First review only. This repository has the deep review off.' : decision.result === 'failed' ? 'First review only. Yak could not plan a deep review.' : 'First review only. No deep review was needed.';
    }

    if (lead.state === 'failed') {
        return 'The deep review did not finish. The first review stands alone, and nothing from the deep review was posted.';
    }

    if (postDeep.state === 'done') {
        return 'The deep review ran and posted a second review.';
    }

    if (lead.state === 'waiting') {
        return 'The first review is posted. The deep review is waiting to start.';
    }

    if (postDeep.state === 'running') {
        return 'The deep review is done. Yak is posting it.';
    }

    if (prove.state === 'running') {
        return 'The specialists are done. Yak is proving candidates in the sandbox, one at a time.';
    }

    if (merge.state === 'running') {
        return 'The specialists are done. The lead agent is merging their reports.';
    }

    return `The first review is posted. The deep review is running: ${reported} of ${runs.length} specialist runs have reported.`;
}
