import { PersonChip } from '@/components/threads/people/PersonChip';
import { formatSeconds } from '@/lib/formatSeconds';
import type { ThreadMilestone, ThreadRunSummary } from '@/types/threads';
import { MilestoneRow } from './MilestoneRow';
import { RunLogButton } from './RunLogButton';

/** The line after a run's answer: how long it worked, what it reached, and its full log. */
export function RunFooter({ summary, retryNumber, milestones, modelLabels = {}, isInLine = false, onOpenLog }: { modelLabels?: Record<string, string>; summary?: Pick<ThreadRunSummary, 'durationSeconds' | 'stepCount' | 'model'> & Partial<Pick<ThreadRunSummary, 'requester' | 'steeredBy' | 'stoppedBy' | 'showsAttribution'>>; retryNumber?: number | null; milestones: ThreadMilestone[]; /** Inside the line of the run's steps, which already says how long it took and how many steps it was. */ isInLine?: boolean; onOpenLog: () => void }) {
    const model = summary?.model ? (modelLabels[summary.model] ?? summary.model) : null;
    const worked = summary === undefined ? null : isInLine ? model : `${retryNumber ? `Retry ${retryNumber}: worked` : 'Worked'} for ${formatSeconds(summary.durationSeconds)} · ${summary.stepCount} ${summary.stepCount === 1 ? 'step' : 'steps'}${model === null ? '' : ` · ${model}`}`;

    return (
        <div className="ml-9 flex flex-wrap items-center gap-x-3 gap-y-1.5 text-[12px] text-muted" data-testid="run-footer">
            {worked !== null && <span data-testid="run-footer-summary">{worked}</span>}
            {summary?.showsAttribution === true && (
                <>
                    {summary.requester && <PersonChip person={summary.requester} label="for" />}
                    {summary.steeredBy?.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="steered by" />)}
                    {summary.stoppedBy && <PersonChip person={summary.stoppedBy} label="stopped by" />}
                </>
            )}
            <MilestoneRow milestones={milestones} />
            <span className="ml-auto">
                <RunLogButton onOpen={onOpenLog} />
            </span>
        </div>
    );
}
