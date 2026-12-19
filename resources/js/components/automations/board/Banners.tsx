import { Button } from '@geocodio/console-ui';
import { CircleX, Eye, Hourglass, PauseCircle, TriangleAlert } from 'lucide-react';
import type { AutomationBoardProps, BoardRun } from '@/types/automationBoard';
import { Alert } from './parts';
import { runHeadline } from './runs.ts';

type Props = Pick<AutomationBoardProps, 'automation' | 'runs'> & {
    onTurnOn: () => void;
    isToggling: boolean;
    onTry: () => void;
    isTrying: boolean;
    onOpenRun: (run: BoardRun) => void;
    onChangeWhere: () => void;
};

/** What is wrong or waiting, in plain words with what to do next: a setup that could not finish, a draft, a pause, a failed run, a queue. */
export function Banners({ automation, runs, onTurnOn, isToggling, onTry, isTrying, onOpenRun, onChangeWhere }: Props) {
    const latest = runs[0];
    const canTry = automation.canEdit && automation.builtIn === null && !automation.isDraft;
    const isPaused = !automation.isActive && !automation.isDraft && automation.pausedReason !== null;
    const hasQueue = runs.some((run) => run.state === 'waiting');
    const isFailing = latest !== undefined && latest.state === 'failed' && automation.isActive;
    const hasAny = automation.setupProblem !== null || automation.isDraft || isPaused || isFailing || hasQueue;

    if (!hasAny) {
        return null;
    }

    return (
        <div className="grid gap-2 border-b border-hair px-4 py-3 sm:px-5" data-testid="banners">
            {automation.setupProblem !== null && (
                <Alert tone="fail" role="alert" icon={<CircleX size={15} aria-hidden className="lead mt-0.5 shrink-0" />} title={automation.setupProblem.title} testId="banner-setup" actions={automation.canEdit ? <Button onClick={onChangeWhere}>Change where it runs</Button> : undefined}>
                    {automation.setupProblem.text}
                </Alert>
            )}
            {automation.isDraft && (
                <Alert tone="info" icon={<Eye size={15} aria-hidden className="lead mt-0.5 shrink-0" />} title="It is not on yet" testId="banner-draft" actions={automation.canEdit ? <Button variant="primary" pending={isToggling} onClick={onTurnOn}>Turn it on</Button> : undefined}>
                    Look at the board, change what you want, then turn it on. Nothing has run.
                </Alert>
            )}
            {isPaused && (
                <Alert tone="warn" icon={<PauseCircle size={15} aria-hidden className="lead mt-0.5 shrink-0" />} title={automation.pausedReason as string} testId="banner-paused" actions={automation.canEdit ? (<><Button variant="primary" pending={isToggling} onClick={onTurnOn}>Turn on again</Button>{runs.length > 0 && <Button variant="tertiary" onClick={() => document.getElementById('value-title')?.scrollIntoView({ behavior: 'smooth', block: 'start' })}>See what it found</Button>}</>) : undefined}>
                    It is paused so it does not keep working unseen. It does not run until someone turns it on.
                </Alert>
            )}
            {isFailing && latest !== undefined && (
                <Alert tone="fail" role="alert" icon={<TriangleAlert size={15} aria-hidden className="lead mt-0.5 shrink-0" />} title="Its last run failed" testId="banner-failed" actions={<>{canTry && <Button pending={isTrying} onClick={onTry}>Try it now</Button>}<Button variant="tertiary" onClick={() => onOpenRun(latest)}>Open the run</Button></>}>
                    {runHeadline(latest)} Nothing was started unless the run says so. One more failure in a row pauses it.
                </Alert>
            )}
            {hasQueue && (
                <Alert tone="info" icon={<Hourglass size={15} aria-hidden className="lead mt-0.5 shrink-0 text-brand" />} title="Starts when a sandbox frees up" testId="banner-waiting">
                    <span className="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                        <span aria-hidden="true" className="flex gap-1">
                            {[0, 1, 2, 3, 4].map((i) => <i key={i} className="block h-5 w-3.5 rounded-[4px] bg-brand" />)}
                            {[0, 1, 2].map((i) => <i key={i} className="block h-5 w-3.5 rounded-[4px] bg-accent" />)}
                        </span>
                        <span>People's threads go first, and automations use at most 3 of the 8 places. Usually a few minutes.</span>
                    </span>
                </Alert>
            )}
        </div>
    );
}
