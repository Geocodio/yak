import { Button, Menu, cn } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { ArrowDownLeft, ArrowUpRight, ChevronRight, CircleQuestionMark, CircleStop, CircleX, Ellipsis, FileText, Files, ListChecks, Maximize2, PanelRight, Pencil, RotateCcw, type LucideIcon } from 'lucide-react';
import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import { ModelPicker } from '@/components/accounts/ModelPicker';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { MergeDecisionFold } from '@/components/threads/conversation/MergeDecisionFold';
import { Timestamp } from '@/components/threads/conversation/Timestamp';
import { useEmbed } from '@/embed/useEmbed';
import { show, stop } from '@/routes/threads';
import { destroy, retry, update } from '@/routes/threads/plan/parts';
import { drop, split, takeOver } from '@/routes/threads/stack';
import { formatAgentDuration } from '@/threads/panels/agents/agentsState';
import { dockHashFor } from '@/threads/dock/dockState';
import type { ModelFamily } from '@/types/claudeAccounts';
import type { BoardMessage, BoardRow } from '@/types/redesign';
import type { ChildCardData } from '@/types/thread-events';
import { BriefDialog } from './BriefDialog';
import { elapsedOf, roughDuration } from './boardTime';
import { lastMessage, messageTitle, rowLine, stateWord, stepsWords } from './boardWords';
import { PublicTextChecks } from './PublicTextCheck';
import { PullRequestNumber } from './PullRequestNumber';
import { StateIcon } from './StateIcon';
import { StepList, StepsRing } from './StepList';
import { useBoardAction } from './useBoardAction';
import { formatCount } from '@/lib/format';

const PILL = 'inline-flex h-5 shrink-0 items-center gap-1 rounded-pill px-2 text-[11.5px] font-medium whitespace-nowrap';
const LINK_BUTTON = 'inline-flex h-7 items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-2.5 text-[12.5px] font-medium whitespace-nowrap text-body shadow-card transition-colors hover:bg-panel-2 max-sm:h-9';
const ACTION = 'h-7 px-2.5 text-[12.5px] max-sm:h-9';

function ChangedLines({ totals }: { totals: { additions: number | null; deletions: number | null } }) {
    if (totals.additions === null && totals.deletions === null) {
        return null;
    }

    return (
        <span className="font-mono text-[11.5px] whitespace-nowrap @max-[34rem]:hidden" aria-label={`${totals.additions ?? 0} lines added, ${totals.deletions ?? 0} removed`} role="img">
            <span className="text-ok">+{formatCount(totals.additions ?? 0)}</span> <span className="text-fail">−{formatCount(totals.deletions ?? 0)}</span>
        </span>
    );
}

const ENTRY_LOOK: Record<string, { icon: LucideIcon; tone: string }> = {
    sent: { icon: ArrowUpRight, tone: 'bg-info-soft text-info' },
    received: { icon: ArrowDownLeft, tone: 'bg-ok-soft text-ok' },
    question: { icon: CircleQuestionMark, tone: 'bg-accent-soft text-accent-text' },
    failure: { icon: CircleX, tone: 'bg-fail-soft text-fail' },
    steps: { icon: ListChecks, tone: 'bg-panel-2 text-muted' },
    brief: { icon: FileText, tone: 'bg-panel-2 text-muted' },
};

function Entry({ look, title, at, children }: { look: keyof typeof ENTRY_LOOK; title: ReactNode; at?: ReactNode; children?: ReactNode }) {
    const { icon: Icon, tone } = ENTRY_LOOK[look];

    return (
        <li className="grid grid-cols-[20px_minmax(0,1fr)] items-start gap-2 text-[13px]" data-testid={`board-entry-${look}`}>
            <span className={cn('grid size-5 place-items-center rounded-control', tone)} aria-hidden>
                <Icon size={12} />
            </span>
            <div className="min-w-0 leading-5">
                <div className="flex items-baseline justify-between gap-2">
                    <span className="min-w-0 font-medium text-body">{title}</span>
                    <span className="shrink-0 text-[12px] text-muted">{at}</span>
                </div>
                {children}
            </div>
        </li>
    );
}

function messageLook(message: BoardMessage): keyof typeof ENTRY_LOOK {
    return message.kind === 'question' || message.kind === 'failure' ? message.kind : message.direction;
}

export type BoardRowProps = {
    row: BoardRow;
    /** Where the part stands in the merge order; null without an order. */
    number: number | null;
    isMergeFirst: boolean;
    isOpen: boolean;
    onToggle: () => void;
    now: number;
    canDrive: boolean;
    rootId: string;
    models: ModelFamily[];
    /** What the sub-thread reported live; null before the first report. */
    live: ChildCardData | null;
    /** Opens the sub-thread next to this thread; left out where there is no room for it. */
    onOpenBeside?: (threadId: string) => void;
};

/** One part of the plan: one line closed; open it shows what was sent, the steps, what came back, and what a person can do. */
export function BoardRowItem({ row, number, isMergeFirst, isOpen, onToggle, now, canDrive, rootId, models, live, onOpenBeside }: BoardRowProps) {
    const contentId = useId();
    const embed = useEmbed();
    const action = useBoardAction();
    const [dialog, setDialog] = useState<'edit' | 'rerun' | null>(null);
    const { pullRequest, actions } = row;
    const isWorking = row.state === 'working' || row.state === 'starting';
    const steps = stepsWords(row.steps);
    const elapsed = elapsedOf([row], now);
    const part = { thread: rootId, key: row.key };
    const result = lastMessage(row, 'result');
    const took = row.seconds === null ? null : formatAgentDuration(row.seconds * 1000);
    const sent = row.messages.filter((message) => message.kind === 'brief');
    const later = row.messages.filter((message) => message.kind !== 'brief');
    const isFailedChild = row.state === 'failed' && row.threadId !== null;
    const isFailedStart = row.state === 'failed' && row.threadId === null;
    const files = pullRequest?.changedFiles ?? live?.filesChanged ?? null;
    const line = rowLine(row, isOpen);
    const waitsForBrief = row.publicTextChecks.some((check) => check.kind === 'brief');
    const marker = row.publicTextChecks.length === 0 ? null : canDrive ? 'Text waits for you' : 'Text waits for a person';
    const toggle = useRef<HTMLButtonElement>(null);
    const [announcement, setAnnouncement] = useState('');
    const knownChecks = useRef(new Set(row.publicTextChecks.map((check) => check.id)));

    // A text that arrives while the page is open is told politely; the ones the page opened with are not.
    useEffect(() => {
        const fresh = row.publicTextChecks.filter((check) => !knownChecks.current.has(check.id));
        fresh.forEach((check) => knownChecks.current.add(check.id));

        if (fresh.length > 0) {
            setAnnouncement(`A text for ${fresh[0].repo} waits for you.`);
        }
    }, [row.publicTextChecks]);
    const threadId = row.threadId;
    const moreItems = [
        ...(threadId !== null && onOpenBeside !== undefined ? [{ key: 'page', label: 'Open as a full page', testId: 'board-open-page', onSelect: () => router.visit(show.url(threadId)) }] : []),
        // Stopping, taking over, splitting and dropping a sub-thread stay native in the phone's app.
        ...(actions.canOverride && embed === null
            ? [
                  { key: 'take-over', label: 'Take it over', testId: 'board-take-over', onSelect: () => action.run('take-over', 'post', takeOver.url(row.threadId as string), {}, openThread) },
                  { key: 'split', label: 'Split it up', testId: 'board-split', onSelect: () => action.run('split', 'post', split.url(row.threadId as string)) },
                  { key: 'leave-out', label: 'Leave it out', testId: 'board-leave-out', onSelect: () => action.run('leave-out', 'post', drop.url(row.threadId as string)) },
              ]
            : []),
    ];
    /** Whoever takes a sub-thread over wants to work in it. */
    const openThread = () => {
        if (row.threadId !== null) {
            (onOpenBeside ?? ((id: string) => router.visit(show.url(id))))(row.threadId);
        }
    };
    const rerunUrl = `/threads/${row.threadId}/rerun`;

    return (
        <li className={cn('relative', isOpen && 'border-b border-hair last:border-b-0')} data-testid={`board-row-${row.threadId ?? row.key}`} data-state={row.state}>
            <div className="group relative grid min-h-[52px] grid-cols-[20px_18px_minmax(0,1fr)_auto_14px] items-center gap-x-2.5 px-3.5 py-2 hover:bg-[color-mix(in_srgb,var(--panel-2)_55%,transparent)] @max-[34rem]:grid-cols-[20px_18px_minmax(0,1fr)_auto] @max-[34rem]:px-3">
                <span className="relative z-[3] col-start-2 grid size-[18px] place-items-center rounded-pill bg-panel" data-board-node={row.key}>
                    <StateIcon state={row.state} />
                </span>
                <div className="min-w-0">
                    <div className="flex min-w-0 items-baseline gap-2">
                        <button
                            ref={toggle}
                            type="button"
                            aria-expanded={isOpen}
                            aria-controls={contentId}
                            onClick={onToggle}
                            className="min-w-0 shrink cursor-pointer truncate text-left text-[13.5px] font-medium text-body outline-none after:absolute after:inset-0 after:content-[''] focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-accent"
                            data-board-row-button
                            data-testid="board-row-toggle"
                        >
                            {number !== null && <span className="mr-1.5 text-[12px] font-normal text-muted tabular-nums">{number}</span>}
                            {row.name}
                            <span className="sr-only">, {marker !== null && row.state !== 'needs_you' ? `${stateWord(row)}, ${marker.toLowerCase()}` : (marker ?? stateWord(row))}</span>
                        </button>
                        {row.repo !== null && <span className="min-w-0 shrink-[0.5] truncate font-mono text-[11.5px] text-muted @max-[34rem]:hidden">{row.repo}</span>}
                        {row.repoIsPublic && (
                            <>
                                <PublicRepoBadge className="@max-[34rem]:hidden" />
                                <PublicRepoBadge iconOnly className="hidden self-center @max-[34rem]:inline-flex" />
                            </>
                        )}
                        {isMergeFirst && <span className={cn(PILL, 'self-center bg-panel-2 text-muted', isWorking && '@max-[34rem]:hidden')}>Merge first</span>}
                    </div>
                    <p className="truncate text-[12.5px] leading-[18px] text-muted" title={line} data-testid="board-row-line">
                        {line}
                    </p>
                    {row.publicTextIsSentAndWaits && (
                        <p className="truncate text-[12.5px] leading-[18px] text-public" data-testid="board-row-sent-waits">
                            Sent, waits until the sub-thread can take it
                        </p>
                    )}
                </div>
                <div className="flex items-center gap-2 text-[12px] text-muted">
                    {isWorking && steps !== null && (
                        <span className="flex items-center gap-1.5 whitespace-nowrap tabular-nums" data-testid="board-row-steps">
                            <StepsRing steps={row.steps} />
                            {steps}
                        </span>
                    )}
                    {elapsed !== null && row.state !== 'merged' && <span className="whitespace-nowrap tabular-nums @max-[34rem]:hidden" data-testid="board-row-time">{roughDuration(elapsed)}</span>}
                    {/* The row's button already says the state. */}
                    {marker !== null && <span aria-hidden className={cn(PILL, 'bg-accent-soft text-accent-text')} data-testid="board-row-text-waits">{marker}</span>}
                    {row.state === 'needs_you' && marker === null && <span aria-hidden className={cn(PILL, 'bg-accent-soft text-accent-text')}>{stateWord(row)}</span>}
                    {['failed', 'stopped', 'closed', 'done', 'waiting'].includes(row.state) && pullRequest === null && <span aria-hidden className={cn(PILL, row.state === 'failed' ? 'bg-fail-soft text-fail' : row.state === 'done' ? 'bg-ok-soft text-ok' : 'bg-panel-2 text-muted')}>{stateWord(row)}</span>}
                    {!isWorking && (pullRequest !== null || (row.state === 'done' && live !== null)) && <ChangedLines totals={pullRequest ?? (live as ChildCardData)} />}
                    {pullRequest !== null && <PullRequestNumber pullRequest={pullRequest} />}
                    {row.state === 'planned' &&
                        (actions.canEdit && models.length > 0 ? (
                            <span className="relative z-10">
                                <ModelPicker
                                    models={models}
                                    value={row.model}
                                    effort={row.effort}
                                    defaultLabel={row.model === null ? 'Yak chooses' : undefined}
                                    onChange={(model) => model !== '' && action.run('model', 'patch', update.url(part), { model })}
                                    onEffortChange={(effort) => effort !== null && action.run('effort', 'patch', update.url(part), { effort })}
                                    disabled={action.pending !== null}
                                    ariaLabel={`Model for ${row.name}: ${row.modelLabel ?? 'Yak chooses'}`}
                                    variant="inline"
                                    className="h-7 cursor-pointer rounded-control border border-hair-strong bg-panel px-2 text-body hover:bg-panel-2 max-sm:h-9"
                                    testId={`board-model-${row.key}`}
                                />
                            </span>
                        ) : (
                            row.modelLabel !== null && <span className="whitespace-nowrap">{row.modelLabel}</span>
                        ))}
                </div>
                <ChevronRight size={14} aria-hidden className={cn('text-muted transition-transform duration-150 motion-reduce:transition-none @max-[34rem]:hidden', isOpen && 'rotate-90')} />
            </div>
            {isOpen && (
                <div id={contentId} className="board-open px-3.5 pt-0.5 pb-3 pl-[62px] @max-[34rem]:px-3 @max-[34rem]:pl-[42px]" data-testid="board-row-content">
                    {row.publicTextChecks.length > 0 && (
                        <PublicTextChecks
                            checks={row.publicTextChecks}
                            rootId={rootId}
                            canDrive={canDrive}
                            decider={row.publicTextDecider}
                            onDecided={(what) => {
                                setAnnouncement(what === 'sent' ? 'Sent.' : 'Left out.');
                                toggle.current?.focus();
                            }}
                        />
                    )}
                    {/* A part whose text waits for a person has no history and nothing to do yet. */}
                    <ol hidden={waitsForBrief} className={cn('m-0 grid list-none gap-2 p-0', row.publicTextChecks.length > 0 && 'mt-2')} aria-label={`${row.name}: what happened`}>
                        {row.messages.length === 0 ? (
                            <Entry look="brief" title="Brief">
                                <p className="whitespace-pre-line text-muted wrap-break-word">{row.brief}</p>
                            </Entry>
                        ) : (
                            sent.map((message) => (
                                <Entry key={message.id} look="sent" title="Brief sent" at={<Timestamp at={message.at} />}>
                                    <p className="whitespace-pre-line text-muted wrap-break-word">{message.text || row.brief}</p>
                                </Entry>
                            ))
                        )}
                        {steps !== null && (
                            <Entry look="steps" title={steps} at={isWorking ? 'now' : undefined}>
                                <StepList steps={row.steps} isLive={isWorking} />
                            </Entry>
                        )}
                        {later.map((message) => (
                            <Entry key={message.id} look={messageLook(message)} title={messageTitle(message, message.id === result?.id ? took : null)} at={<Timestamp at={message.at} />}>
                                <p className="whitespace-pre-line text-muted wrap-break-word">{message.text}</p>
                            </Entry>
                        ))}
                        {row.question !== null && !later.some((message) => message.kind === 'question' && message.text === row.question?.text) && (
                            <Entry look="question" title={row.state === 'needs_you' ? 'Asks you a question' : row.stateText.startsWith('Asks ') ? `${row.stateText} a question` : 'Asked a question'} at="now">
                                <p className="whitespace-pre-line text-muted wrap-break-word">{row.question.text}</p>
                            </Entry>
                        )}
                        {row.state === 'failed' && lastMessage(row, 'failure') === null && (
                            <Entry look="failure" title={isFailedStart ? 'Could not start' : row.stateText}>
                                {isFailedStart && <p className="text-muted wrap-break-word">{row.stateText}</p>}
                            </Entry>
                        )}
                    </ol>
                    {live?.mergedAt != null && (
                        <div className="mt-2 pl-7 text-[12.5px] text-muted" data-testid="board-row-merged">
                            Merged into this branch at {new Date(live.mergedAt).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' })}
                            <MergeDecisionFold decision={live.decision} conflictResolved={live.conflictResolved} />
                        </div>
                    )}
                    {live?.messagesPaused === true && <p className="mt-2 pl-7 text-[12.5px] text-muted" data-testid="board-row-paused">Messages paused for a minute</p>}
                    {row.why !== null && number !== null && number > 1 && <p className="mt-2 pl-7 text-[12.5px] text-muted">Merge order: {row.why}</p>}
                    <div hidden={waitsForBrief} className="mt-2.5 flex flex-wrap items-center gap-1.5 pl-7 @max-[34rem]:pl-0" data-testid="board-row-actions">
                        {isFailedChild && actions.canRerun && (
                            <>
                                <Button variant="secondary" className={ACTION} icon={<RotateCcw aria-hidden />} pending={action.pending === 'rerun' && dialog === null} disabled={action.pending !== null} onClick={() => action.run('rerun', 'post', rerunUrl)} data-testid="board-try-again">
                                    Try again
                                </Button>
                                <Button variant="secondary" className={ACTION} icon={<Pencil aria-hidden />} disabled={action.pending !== null} onClick={() => setDialog('rerun')} data-testid="board-change-brief">
                                    Change the brief
                                </Button>
                            </>
                        )}
                        {isFailedStart && canDrive && (
                            <Button variant="secondary" className={ACTION} icon={<RotateCcw aria-hidden />} pending={action.pending === 'retry'} disabled={action.pending !== null} onClick={() => action.run('retry', 'post', retry.url(part))} data-testid="board-retry-start">
                                Try again
                            </Button>
                        )}
                        {row.threadId !== null && onOpenBeside !== undefined && (
                            <Button variant="secondary" className={ACTION} icon={<PanelRight aria-hidden />} onClick={() => onOpenBeside(row.threadId as string)} data-testid="board-open-beside">
                                Open beside
                            </Button>
                        )}
                        {row.threadId !== null && onOpenBeside === undefined && (
                            <Link href={show.url(row.threadId)} className={LINK_BUTTON} data-testid="board-open-page">
                                <Maximize2 size={13} aria-hidden />
                                Open
                            </Link>
                        )}
                        {row.threadId !== null && files !== null && files > 0 && embed === null && (
                            <Link href={`${show.url(row.threadId)}${dockHashFor('files')}`} className={LINK_BUTTON} data-testid="board-open-files">
                                <Files size={13} aria-hidden />
                                {files} {files === 1 ? 'file' : 'files'}
                            </Link>
                        )}
                        {actions.canEdit && (
                            <Button variant="secondary" className={ACTION} icon={<Pencil aria-hidden />} disabled={action.pending !== null} onClick={() => setDialog('edit')} data-testid="board-edit-part">
                                Change the brief
                            </Button>
                        )}
                        {!isFailedChild && actions.canRerun && (
                            <Button variant="secondary" className={ACTION} icon={<RotateCcw aria-hidden />} disabled={action.pending !== null} onClick={() => setDialog('rerun')} data-testid="board-run-again">
                                Run again
                            </Button>
                        )}
                        {actions.canStop && embed === null && row.state === 'working' && (
                            <Button variant="secondary" className={ACTION} icon={<CircleStop aria-hidden />} pending={action.pending === 'stop'} disabled={action.pending !== null} onClick={() => action.run('stop', 'post', stop.url(row.threadId as string))} data-testid="board-stop">
                                Stop
                            </Button>
                        )}
                        {actions.canLeaveOut && (
                            <Button variant="tertiary" className={ACTION} pending={action.pending === 'leave-out'} disabled={action.pending !== null} onClick={() => action.run('leave-out', 'delete', destroy.url(part))} data-testid="board-leave-out">
                                Leave it out
                            </Button>
                        )}
                        {moreItems.length > 0 && (
                            <Menu
                                trigger={<Ellipsis size={14} aria-hidden />}
                                aria-label={`More for ${row.name}`}
                                className="grid size-7 cursor-pointer place-items-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-sm:size-9"
                                data-testid="board-row-more"
                                items={moreItems}
                            />
                        )}
                    </div>
                    {action.error !== null && dialog === null && (
                        <p className="mt-2 pl-7 text-[12.5px] text-fail @max-[34rem]:pl-0" role="alert" data-testid="board-row-error">
                            {action.error}
                        </p>
                    )}
                </div>
            )}
            <span role="status" className="sr-only">
                {announcement}
            </span>
            {dialog !== null && (
                <BriefDialog
                    title={dialog === 'edit' ? `Brief for ${row.name}` : `Run ${row.name} again`}
                    description={dialog === 'edit' ? 'This is what the sub-thread is told when the plan starts.' : 'It starts again on the same branch and the same pull request.'}
                    brief={row.brief}
                    sendLabel={dialog === 'edit' ? 'Save' : 'Run again'}
                    isPending={action.pending !== null}
                    error={action.error}
                    onSend={(brief) => (dialog === 'edit' ? action.run('brief', 'patch', update.url(part), { brief }, () => setDialog(null)) : action.run('rerun', 'post', rerunUrl, brief === row.brief.trim() ? {} : { brief }, () => setDialog(null)))}
                    onClose={() => {
                        action.clearError();
                        setDialog(null);
                    }}
                />
            )}
        </li>
    );
}
