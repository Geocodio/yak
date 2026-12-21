import { Link } from '@inertiajs/react';
import { ExternalLink, Play } from 'lucide-react';
import { Button } from '@geocodio/console-ui';
import { formatUsd, formatWhen } from '@/lib/format';
import { show as showThread } from '@/routes/threads';
import type { AutomationBoardProps, BoardRun, RunDraft, StartedThread } from '@/types/automationBoard';
import { DiffChip, DiffView } from './DiffView';
import { Chip } from './parts';
import { RUN_KIND_LABELS, canReplay, runHeadline, runKind, startedChip } from './runs.ts';

const threadLink = 'inline-flex h-8 items-center rounded-control border border-hair-strong bg-panel px-3 text-[13px] font-medium text-body hover:bg-panel-2';

/** What one run did: its words, the threads it started and drafted, and what it changed in memory. */
export function RunDetail({ automation, run, cost, onReplay }: { automation: AutomationBoardProps['automation']; run: BoardRun; cost: AutomationBoardProps['cost']; onReplay: () => void }) {
    const kind = runKind(run);
    const runCost = cost?.byRun[String(run.id)] ?? null;
    const headline = runHeadline(run);
    const isNothingStarted = run.threads.length === 0 && run.drafts.length === 0;
    const cannotOpen = automation.isPrivate ? 'only its person can open its thread' : 'you cannot open its thread';
    const negative = isNothingStarted ? (run.threadId === null ? `It started nothing, and ${cannotOpen}.` : 'It started nothing.') : null;

    return (
        <div className="grid gap-x-5 gap-y-4 px-4 pb-4 pt-3.5 @2xl:grid-cols-2" data-testid="run-detail">
            <div className="min-w-0">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                    <h4 className="text-[13px] font-semibold">{formatWhen(run.at)}{run.repository === null ? '' : `, ${run.repository.split('/').pop()}`}</h4>
                    <Chip tone={kind === 'result' ? 'ok' : kind === 'failed' ? 'fail' : kind === 'asked' ? 'accent' : 'mute'}>{RUN_KIND_LABELS[kind]}</Chip>
                    {run.versionNumber !== null && <Chip tone="brand">v{run.versionNumber}</Chip>}
                    {runCost !== null && <span className="text-[12px] tabular-nums text-faint">{formatUsd(runCost)}</span>}
                </div>
                {headline !== RUN_KIND_LABELS[kind] && <p className="mt-1 text-[13px] text-muted">{headline}</p>}
                {negative !== null ? (
                    <p className="mt-1 text-[12.5px] text-faint" data-testid="run-nothing">{negative}</p>
                ) : (
                    <div role="list" aria-label="Threads of this run" className="mt-2.5">
                        {run.threads.map((thread, index) => <ThreadRow key={`${thread.key ?? ''}-${index}`} thread={thread} />)}
                        {run.drafts.map((draft) => <DraftRow key={draft.id} draft={draft} />)}
                    </div>
                )}
                {run.script !== null && <ScriptRow script={run.script} />}
            </div>
            <div className="min-w-0">
                <h4 className="mb-1.5 text-[13px] font-semibold">Memory</h4>
                {run.memory === null ? (
                    <p className="text-[13px] text-muted">Memory unchanged.</p>
                ) : (
                    <>
                        {run.memory.note !== null && <p className="mb-2 text-[12.5px] text-warn">{run.memory.note}</p>}
                        {run.memory.before !== run.memory.after && (
                            <>
                                <p className="mb-1.5 text-[12px] text-muted">Version {run.memory.seenNumber ?? 0} to {run.memory.savedNumber}, <DiffChip before={run.memory.before} after={run.memory.after} /></p>
                                <DiffView before={run.memory.before} after={run.memory.after} label={`What the run of ${formatWhen(run.at)} changed in memory`} />
                            </>
                        )}
                    </>
                )}
                <div className="mt-3 flex flex-wrap gap-2">
                    <Button icon={<Play size={13} />} onClick={onReplay} disabled={!canReplay(run)} title={canReplay(run) ? undefined : 'This run has not started yet.'} data-testid="run-replay">Replay on the board</Button>
                    {run.threadId !== null && <Link href={showThread.url(run.threadId)} className={threadLink} data-testid="run-open-thread">Open thread</Link>}
                    {run.isAsking && run.threadId !== null && <Link href={showThread.url(run.threadId)} className="inline-flex h-8 items-center rounded-control bg-accent px-3 text-[13px] font-medium text-accent-ink hover:opacity-90" data-testid="run-answer">Answer</Link>}
                    {run.threadId === null && negative === null && <span className="text-[12.5px] text-faint">{automation.isPrivate ? 'Only its person can open the thread.' : 'You cannot open this thread.'}</span>}
                </div>
            </div>
        </div>
    );
}

/** How the script step of the run ended: its exit code and what it printed. */
function ScriptRow({ script }: { script: NonNullable<BoardRun['script']> }) {
    const [tone, label] = script.exitCode === 0 ? (['ok', 'Went on'] as const) : script.exitCode === 78 ? (['mute', 'Nothing to do'] as const) : (['fail', 'Failed'] as const);

    return (
        <div className="mt-3" data-testid="run-script">
            <div className="flex flex-wrap items-center gap-2">
                <h4 className="text-[13px] font-semibold">Script</h4>
                <Chip tone={tone}>{label}, exit {script.exitCode}</Chip>
            </div>
            {script.output === null ? (
                <p className="mt-1 text-[12.5px] text-faint">What it printed is not shown for this run.</p>
            ) : script.output === '' ? (
                <p className="mt-1 text-[12.5px] text-faint">It printed nothing.</p>
            ) : (
                <pre className="mt-1.5 max-h-60 overflow-auto whitespace-pre-wrap break-words rounded-card border border-hair bg-app p-2 font-mono text-[11.5px] leading-[1.5]" data-testid="run-script-output">{script.output}</pre>
            )}
        </div>
    );
}

function ThreadRow({ thread }: { thread: StartedThread }) {
    const chip = startedChip(thread);

    return (
        <div role="listitem" className="flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-hair py-1.5 text-[13px] first:border-t-0">
            <Chip tone="brand">{thread.kind === 'fix' ? 'Fix' : 'Research'}</Chip>
            {thread.id !== null ? <Link href={showThread.url(thread.id)} className="min-w-0 flex-1 break-words hover:underline">{thread.title ?? thread.key}</Link> : <span className="min-w-0 flex-1 text-muted">A thread you cannot open</span>}
            {thread.key !== null && <span className="font-mono text-[11px] text-faint">{thread.key}</span>}
            {thread.pullRequest?.url != null ? (
                <a href={thread.pullRequest.url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1"><Chip tone={chip.tone}>{chip.label}<ExternalLink size={10} aria-hidden /></Chip></a>
            ) : <Chip tone={chip.tone}>{chip.label}</Chip>}
        </div>
    );
}

function DraftRow({ draft }: { draft: RunDraft }) {
    const tone = draft.state === 'waiting' ? 'accent' : draft.state === 'started' ? 'ok' : 'mute';

    return (
        <div role="listitem" className="flex flex-wrap items-center gap-x-2 gap-y-1 border-t border-hair py-1.5 text-[13px] first:border-t-0">
            <Chip tone="brand">{draft.kind === 'research' ? 'Research' : 'Fix'}</Chip>
            <span className="min-w-0 flex-1 break-words">{draft.title}{draft.skipReason !== null && <span className="block text-[12px] text-muted">Skipped: {draft.skipReason}</span>}</span>
            <Chip tone={tone}>{draft.state === 'waiting' ? 'draft' : draft.state}</Chip>
        </div>
    );
}
