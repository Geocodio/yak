import { Menu } from '@base-ui/react/menu';
import { cn } from '@geocodio/console-ui';
import { Check, ChevronDown, CircleMinus, Clock, ExternalLink, GitMerge, GitPullRequestDraft, ListChecks, MoreHorizontal, TriangleAlert, Video, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { formatAgo } from '@/lib/format';
import type { MergeMethod, PullRequestRow } from '@/types/thread-pull-requests';
import { armedTitle, armLabel, isYakWorking, prefersArming } from './armedMerge';
import { ArmedMergeBox } from './ArmedMergeBox';
import { usePullRequestFlow, runOf, type PullRequestFlow } from './PullRequestFlow';
import { blockerCount, commonMethods, defaultCommonMethod, defaultMethod, holdReason, mergeAllPlan, mergeChoices, methodLabel, othersOpen, type MergeLabels } from './mergeFlow';
import { ReviewPageLink, StatusMarkBy } from './ReviewPageLink';
import { reviewPageLabel, rowSummary, statusLines, type StatusLine } from './statusRows';
import { ActionButton, ActionLink, Chip, Spinner } from './ui';

const MENU_LINE = 'mx-1 flex h-[30px] w-[calc(100%-0.5rem)] max-lg:mx-2 max-lg:w-[calc(100%-1rem)] max-lg:px-3 cursor-pointer items-center gap-[9px] rounded-[6px] border-0 bg-transparent px-2.5 text-left text-[12.5px] text-body no-underline hover:bg-panel-2 disabled:cursor-default disabled:opacity-50 max-lg:h-11 max-lg:gap-3 max-lg:text-[15px] [&_svg]:shrink-0 [&_svg]:text-muted max-lg:[&_svg]:size-[18px]';

/** A line of the menu's list: an action with an icon, as a button or, with `href`, a link. */
export function MenuLine({ icon, children, href, onClick, disabled, testId, trailing }: { icon: ReactNode; children: ReactNode; href?: string; onClick?: () => void; disabled?: boolean; testId?: string; trailing?: ReactNode }) {
    const content = (
        <>
            {icon}
            <span className="min-w-0 flex-1 truncate">{children}</span>
            {trailing}
        </>
    );

    return href === undefined ? (
        <button type="button" className={MENU_LINE} onClick={onClick} disabled={disabled} data-testid={testId}>
            {content}
        </button>
    ) : (
        <a href={href} target="_blank" rel="noreferrer" className={MENU_LINE} onClick={onClick} data-testid={testId}>
            {content}
        </a>
    );
}

const TONE_ICON: Record<StatusLine['tone'], ReactNode> = {
    ok: <Check size={14} strokeWidth={2.6} aria-hidden className="text-ok" />,
    fail: <X size={14} strokeWidth={2.6} aria-hidden className="text-fail" />,
    muted: <CircleMinus size={14} strokeWidth={2.2} aria-hidden className="text-muted" />,
    running: <Spinner size={14} className="text-info" />,
};

function Stat({ line }: { line: StatusLine }) {
    return (
        <div className={cn('flex items-start gap-[9px] text-[12.5px] leading-[18px] max-lg:gap-2.5 max-lg:text-[14.5px] max-lg:leading-6', line.tone === 'muted' && 'text-muted')} data-testid={`status-${line.key}`} data-tone={line.tone}>
            <span className="mt-0.5 flex shrink-0 max-lg:mt-[5px]">{line.by === undefined ? TONE_ICON[line.tone] : <StatusMarkBy by={line.by} />}</span>
            <span className="min-w-0 flex-1">{line.label}</span>
            {line.note !== undefined && <span className="tnum text-[11.5px] text-muted max-lg:text-[13px] max-lg:leading-6">{line.note}</span>}
            {line.chip !== undefined && <span className="flex h-[18px] items-center max-lg:h-6"><Chip tone="muted">{line.chip}</Chip></span>}
        </div>
    );
}

type MethodOption = { method: MergeMethod; label: string; isAllowed: boolean };

/** The green Merge button with the arrow that picks the method. A method the repository turns off stays in the list, said so. */
function MergeSplit({ label, methods, method, onMethod, onMerge, testId, icon, armText, onArm }: { label: string; methods: MethodOption[] | null; method: MergeMethod | null; onMethod: (method: MergeMethod) => void; onMerge: (trigger: Element) => void; testId: string; icon?: ReactNode; /** What the arming line at the end of the list says. */ armText?: string; onArm?: () => void }) {
    return (
        <div className="flex">
            <ActionButton variant="go" className={cn('flex-1', methods !== null && 'rounded-r-none max-lg:rounded-r-none')} onClick={(event) => onMerge(event.currentTarget)} data-testid={testId}>
                {icon ?? <GitMerge size={13} strokeWidth={2.4} aria-hidden />}
                {label}
            </ActionButton>
            {methods !== null && (
                <Menu.Root>
                    <Menu.Trigger render={<ActionButton variant="go" className="rounded-l-none border-l border-l-accent-ink/30 px-2 max-lg:min-w-11 max-lg:rounded-l-none" aria-label="Merge method" data-testid={`${testId}-method`} />}>
                        <ChevronDown size={12} strokeWidth={2.6} aria-hidden />
                    </Menu.Trigger>
                    <Menu.Portal>
                        <Menu.Positioner side="bottom" align="end" sideOffset={4} className="z-[60] outline-none">
                            <Menu.Popup className="ui-floating min-w-[16.25rem] rounded-[10px] border border-hair-strong bg-panel py-1 whitespace-nowrap shadow-overlay outline-none" data-testid="merge-method-menu">
                                <Menu.RadioGroup value={method ?? ''} onValueChange={(value) => onMethod(value as MergeMethod)}>
                                    {methods.map((option) => (
                                        <Menu.RadioItem key={option.method} value={option.method} disabled={!option.isAllowed} data-testid={`merge-method-${option.method}`} className="mx-1 flex h-[30px] cursor-pointer items-center gap-[9px] rounded-[6px] px-2.5 text-[12.5px] text-body outline-none max-lg:h-11 max-lg:text-[15px] data-[disabled]:cursor-default data-[disabled]:text-faint data-[highlighted]:bg-panel-2">
                                            <span className="flex w-3.5 shrink-0 justify-center">
                                                <Menu.RadioItemIndicator>
                                                    <Check size={14} strokeWidth={2.6} aria-hidden className="text-ok" />
                                                </Menu.RadioItemIndicator>
                                            </span>
                                            <span className="flex-1">{option.label}</span>
                                            {!option.isAllowed && <span className="text-[11px]">Off in this repo</span>}
                                        </Menu.RadioItem>
                                    ))}
                                </Menu.RadioGroup>
                                {onArm !== undefined && (
                                    <>
                                        <Menu.Separator className="my-1 h-px bg-hair" />
                                        <Menu.Item onClick={onArm} data-testid={`${testId}-arm`} className="mx-1 flex cursor-pointer flex-col items-start gap-0.5 rounded-[6px] px-2.5 py-[6px] text-[12.5px] text-body outline-none max-lg:py-2.5 max-lg:text-[15px] data-[highlighted]:bg-panel-2">
                                            <span className="flex items-center gap-[9px]">
                                                <Clock size={14} aria-hidden className="text-muted" />
                                                {armText}
                                            </span>
                                            <span className="pl-[23px] text-[11px] text-muted">Waits for green, then merges as you</span>
                                        </Menu.Item>
                                    </>
                                )}
                            </Menu.Popup>
                        </Menu.Positioner>
                    </Menu.Portal>
                </Menu.Root>
            )}
        </div>
    );
}

/** What Claude says is still to do after the merge, which Yak starts on then. */
function RemainingWork({ text }: { text: string }) {
    return (
        <div className="flex items-start gap-2 rounded-[7px] bg-info-soft px-2.5 py-2 text-[12px] leading-[17px] text-body max-lg:text-[14px] max-lg:leading-5" data-testid="remaining-work">
            <ListChecks size={13} strokeWidth={2.2} aria-hidden className="mt-0.5 shrink-0 text-info" />
            <span className="min-w-0 break-words">
                <span className="font-medium">Still to do in this thread:</span> {text}
            </span>
        </div>
    );
}

function Caption({ children, testId }: { children: ReactNode; testId?: string }) {
    return <div className="text-[11.5px] text-muted max-lg:text-[13px]" data-testid={testId}>{children}</div>;
}

/** Under the green button: what its merge does beside the merge itself. */
function ContinueCaption() {
    return <Caption testId="continue-after-merge">Yak starts on this right after the merge.</Caption>;
}

/** The merge control of one open pull request, in the state the person finds it. */
function MergeControl({ row, flow }: { row: PullRequestRow; flow: PullRequestFlow }) {
    const [method, setMethod] = useState<MergeMethod | null>(() => defaultMethod(row));
    const blockers = blockerCount(row);
    const remainingWork = flow.data?.afterMerge.remainingWork ?? null;
    const note = remainingWork !== null && <RemainingWork text={remainingWork} />;

    if (flow.isMerging(row)) {
        return (
            <ActionButton variant="go" disabled className="w-full opacity-85" data-testid="merge-running">
                <Spinner />
                Merging #{row.number}…
            </ActionButton>
        );
    }

    if (row.armedMerge !== null) {
        return (
            <ArmedMergeBox
                armed={row.armedMerge}
                threadId={flow.thread.id}
                canAct
                onChanged={flow.reload}
                extra={
                    row.armedMerge.state === 'armed' && (row.merge.isMergeable || isYakWorking(row)) ? (
                        <ActionButton size="sm" variant="go" onClick={(event) => flow.requestMerge(row, { method: row.armedMerge?.method ?? method, keepsOpen: row.armedMerge?.keepsOpen, trigger: event.currentTarget })} data-testid="armed-merge-now">
                            Merge now
                        </ActionButton>
                    ) : undefined
                }
            />
        );
    }

    if (flow.isArming(row)) {
        return (
            <ActionButton variant="go" disabled className="w-full opacity-85" data-testid="arming">
                <Spinner />
                Arming the merge…
            </ActionButton>
        );
    }

    const usualArm = armLabel(methodLabel(row, method));
    const armChoices = mergeChoices(remainingWork, { usual: usualArm, keep: 'Merge when ready, keep open', continue: 'Merge when ready and continue', close: 'Merge when ready, close thread' });
    const others = flow.data === null ? null : othersOpen(flow.data, [row.rowId]);

    if (prefersArming(row) && isYakWorking(row)) {
        // The turn that works on the review stops with the merge, so only another pull request takes the choice away.
        const closeNow = 'Merge now, close thread';
        const now = others !== null ? [{ label: 'Merge now', keepsOpen: null }] : mergeChoices(remainingWork, { usual: closeNow, keep: 'Merge now, keep open', continue: 'Merge now and continue', close: closeNow });

        return (
            <div className="flex flex-col gap-1.5">
                {note}
                <MergeSplit label={armLabel('', true)} icon={<Clock size={13} strokeWidth={2.4} aria-hidden />} methods={row.merge.methods} method={method} onMethod={setMethod} onMerge={() => flow.armMerge(row, method, true)} testId="arm-button" />
                {now.map((choice, index) => (
                    <ActionButton key={choice.label} className="w-full" onClick={(event) => flow.requestMerge(row, { method, keepsOpen: choice.keepsOpen, trigger: event.currentTarget })} data-testid={index === 0 ? 'merge-now' : 'merge-now-other'}>
                        {choice.label}
                    </ActionButton>
                ))}
            </div>
        );
    }

    if (prefersArming(row)) {
        const [main, other] = armChoices;

        return others !== null ? (
            <MergeSplit label={usualArm} icon={<Clock size={13} strokeWidth={2.4} aria-hidden />} methods={row.merge.methods} method={method} onMethod={setMethod} onMerge={() => flow.armMerge(row, method)} testId="arm-button" />
        ) : (
            <div className="flex flex-col gap-1.5">
                {note}
                <MergeSplit label={main.label} icon={<Clock size={13} strokeWidth={2.4} aria-hidden />} methods={row.merge.methods} method={method} onMethod={setMethod} onMerge={() => flow.armMerge(row, method, false, main.keepsOpen)} testId="arm-button" />
                {remainingWork !== null && <ContinueCaption />}
                <ActionButton className="w-full" onClick={() => flow.armMerge(row, method, false, other.keepsOpen)} data-testid="arm-other">
                    {other.label}
                </ActionButton>
                {remainingWork === null && <Caption testId="after-merge">{usualArm} also closes this thread. If you keep it open, Yak waits for your message.</Caption>}
            </div>
        );
    }

    if (!row.merge.isMergeable) {
        return (
            <div className="flex flex-col gap-1.5">
                {note}
                <ActionButton className="w-full" onClick={(event) => flow.requestMerge(row, { method, trigger: event.currentTarget })} data-testid="merge-blocked">
                    {blockers > 0 && <TriangleAlert size={13} strokeWidth={2.2} aria-hidden className="text-fail" />}
                    Merge…{blockers > 0 ? ` ${blockers} ${blockers === 1 ? 'blocker' : 'blockers'}` : ''}
                </ActionButton>
            </div>
        );
    }

    return (
        <MergePair
            flow={flow}
            rowIds={[row.rowId]}
            labels={{ usual: methodLabel(row, method), keep: 'Merge and keep open', continue: 'Merge and continue', close: 'Merge and close thread' }}
            methods={row.merge.methods}
            method={method}
            onMethod={setMethod}
            onMerge={(keepsOpen, trigger) => flow.requestMerge(row, { method, keepsOpen, trigger })}
            armText={others === null ? armChoices[0].label : usualArm}
            onArm={() => flow.armMerge(row, method, false, others === null ? armChoices[0].keepsOpen : null)}
            testId="merge-button"
        />
    );
}

type MergePairProps = Omit<Parameters<typeof MergeSplit>[0], 'label' | 'onMerge'> & { flow: PullRequestFlow; /** The pull requests that the click merges. */ rowIds: number[]; labels: MergeLabels; onMerge: (keepsOpen: boolean | null, trigger: Element) => void };

/**
 * The merge button and, under it, the other choice for the thread. What Claude recorded picks the green one. When other
 * work holds the thread open there is nothing to choose: one button, and why.
 */
function MergePair({ flow, rowIds, labels, onMerge, testId, ...split }: MergePairProps) {
    const remainingWork = flow.data?.afterMerge.remainingWork ?? null;
    const held = flow.data === null ? null : holdReason(flow.data, rowIds);

    if (held !== null) {
        return (
            <div className="flex flex-col gap-1.5">
                <MergeSplit {...split} label={labels.usual} onMerge={(trigger) => onMerge(null, trigger)} testId={testId} />
                <Caption testId="after-merge">The thread stays open: {held}.{remainingWork !== null && othersOpen(flow.data!, rowIds) !== null && ' Yak continues after the last merge.'}</Caption>
            </div>
        );
    }

    const [main, other] = mergeChoices(remainingWork, labels);

    return (
        <div className="flex flex-col gap-1.5">
            {remainingWork !== null && <RemainingWork text={remainingWork} />}
            <MergeSplit {...split} label={main.label} onMerge={(trigger) => onMerge(main.keepsOpen, trigger)} testId={testId} />
            {remainingWork !== null && <ContinueCaption />}
            <ActionButton className="w-full" onClick={(event) => onMerge(other.keepsOpen, event.currentTarget)} data-testid={`${testId}-other`}>
                {other.label}
            </ActionButton>
            {remainingWork === null && <Caption testId="after-merge">{rowIds.length > 1 ? 'Merging them' : labels.usual} also closes this thread. If you keep it open, Yak waits for your message.</Caption>}
        </div>
    );
}

function ReadyButton({ row, flow, className, isShort = false, variant = 'primary' }: { row: PullRequestRow; flow: PullRequestFlow; className?: string; /** In a list on a phone the row says the rest. */ isShort?: boolean; variant?: 'primary' | 'default' }) {
    const isChanging = flow.isChanging(row, 'ready');

    return (
        <ActionButton variant={variant} disabled={isChanging} className={className} onClick={() => flow.change(row, 'ready')} data-testid="ready-for-review">
            {isChanging && <Spinner />}
            {isChanging ? 'Marking ready…' : <span>Ready<span className={cn(isShort && 'max-lg:sr-only')}> for review</span></span>}
        </ActionButton>
    );
}

function DraftLine({ row, flow }: { row: PullRequestRow; flow: PullRequestFlow }) {
    const isChanging = flow.isChanging(row, 'draft');

    return (
        <MenuLine icon={isChanging ? <Spinner size={14} /> : <GitPullRequestDraft size={14} aria-hidden />} disabled={isChanging} onClick={() => flow.change(row, 'draft')} testId="convert-to-draft">
            {isChanging ? 'Converting to draft…' : 'Convert to draft'}
        </MenuLine>
    );
}

function MergedBlock({ row, flow }: { row: PullRequestRow; flow: PullRequestFlow }) {
    const run = runOf(row, 'merge');
    const result = run?.status === 'done' && run.result?.outcome === 'merged' ? run.result : null;
    const threadLine = flow.thread.status === 'closed' || result?.closesThread === true ? 'Thread closed' : result === null ? null : 'Thread stays open';
    const details = [result?.branchDeleted === true ? 'Branch deleted' : null, threadLine].filter((part): part is string => part !== null);

    return (
        <div className="flex flex-col gap-2.5 p-3.5 max-lg:px-5" data-testid="merged-summary">
            <div className="flex items-start gap-[9px] text-[12.5px] leading-[18px] max-lg:text-[14.5px] max-lg:leading-[18px]">
                <GitMerge size={14} strokeWidth={2.2} aria-hidden className="mt-0.5 shrink-0 text-merged" />
                <span className="flex-1">{result !== null && run?.startedBy != null ? (run.startedBy.isYou ? 'Merged by you' : `Merged by ${run.startedBy.name}`) : 'Merged'}</span>
                {run?.finishedAt != null && result !== null && <span className="text-[11.5px] text-muted">{formatAgo(run.finishedAt)}</span>}
            </div>
            {details.length > 0 && <div className="pl-[23px] text-[11.5px] text-muted">{details.join(' · ')}</div>}
        </div>
    );
}

/** The popover of a header button for one pull request: its facts, the merge control and the small actions. */
export function SinglePullRequestMenu({ row, canDrive, onRecordWalkthrough, isRecording = false, isRecordingBlocked = false, children }: { row: PullRequestRow; canDrive: boolean; onRecordWalkthrough?: () => void; isRecording?: boolean; isRecordingBlocked?: boolean; children?: ReactNode }) {
    const flow = usePullRequestFlow();
    const isOpen = row.state === 'open';
    const lines = isOpen ? statusLines(row) : [];

    return (
        <div role="group" aria-label={`Pull request #${row.number}`} data-testid="pull-request-menu" data-state={row.state}>
            <div className="flex flex-col gap-[3px] border-b border-hair px-3.5 max-lg:px-5 pt-3.5 pb-3">
                <div className="text-[13px] font-semibold text-body max-lg:text-[16px] max-lg:leading-snug">
                    <span className="tnum font-mono font-medium text-muted">#{row.number}</span> {row.title}
                </div>
                <div className="truncate font-mono text-[11px] text-muted max-lg:text-[12.5px]">
                    {row.repo}
                    {row.branch !== null && ` · ${row.branch}`}
                </div>
            </div>
            {row.state === 'merged' ? (
                <>
                    <MergedBlock row={row} flow={flow} />
                    <ReviewPageLink url={row.url} label={reviewPageLabel(row.state)} className="w-full" wrapperClassName="flex px-3.5 pb-3 max-lg:px-5" />
                </>
            ) : row.state === 'closed' ? (
                <div className="px-3.5 max-lg:px-5 py-3 text-[12.5px] text-muted">Closed without merging</div>
            ) : (
                <>
                    <div className="flex flex-col gap-2 px-3.5 max-lg:px-5 py-3" data-testid="pull-request-status">
                        {lines.map((line) => (
                            <Stat key={line.key} line={line} />
                        ))}
                    </div>
                    <ReviewPageLink url={row.url} label={reviewPageLabel(row.state, row.approval)} className="w-full" wrapperClassName="flex px-3.5 pb-1.5 max-lg:px-5" />
                    {!canDrive && <p className="m-0 px-3.5 max-lg:px-5 pb-3 text-[12.5px] text-muted max-lg:text-[13.5px]" data-testid="merge-viewer-note">Only people who can work in this thread can merge it from here.</p>}
                    {canDrive && (
                        <div className="px-3.5 max-lg:px-5 pb-3">
                            {row.isDraft ? <ReadyButton row={row} flow={flow} className="w-full" /> : <MergeControl key={row.rowId} row={row} flow={flow} />}
                        </div>
                    )}
                </>
            )}
            <div className="border-t border-hair py-1">
                {children}
                {canDrive && isOpen && !row.isDraft && <DraftLine row={row} flow={flow} />}
                {onRecordWalkthrough !== undefined && isOpen && (
                    <MenuLine icon={<Video size={14} aria-hidden />} disabled={isRecording || isRecordingBlocked} onClick={onRecordWalkthrough} testId="record-walkthrough">
                        {isRecording ? 'Recording walkthrough' : 'Record walkthrough'}
                    </MenuLine>
                )}
                <MenuLine icon={<ExternalLink size={14} aria-hidden />} href={row.url} testId="open-on-github">
                    Open on GitHub
                </MenuLine>
            </div>
        </div>
    );
}

function RowMenu({ row, flow }: { row: PullRequestRow; flow: PullRequestFlow }) {
    return (
        <Menu.Root>
            <Menu.Trigger render={<ActionButton variant="ghost" size="sm" aria-label={`More actions for #${row.number}`} data-testid={`row-more-${row.number}`} />}>
                <MoreHorizontal size={14} aria-hidden />
            </Menu.Trigger>
            <Menu.Portal>
                <Menu.Positioner side="bottom" align="end" sideOffset={4} className="z-[60] outline-none">
                    <Menu.Popup className="ui-floating min-w-[11.25rem] rounded-[10px] border border-hair-strong bg-panel py-1 shadow-overlay outline-none">
                        {row.state === 'open' && !row.isDraft && (
                            <Menu.Item onClick={() => flow.change(row, 'draft')} data-testid={`row-draft-${row.number}`} className="mx-1 flex h-[30px] cursor-pointer items-center gap-[9px] rounded-[6px] px-2.5 text-[12.5px] text-body outline-none max-lg:h-11 max-lg:text-[15px] data-[highlighted]:bg-panel-2">
                                <GitPullRequestDraft size={14} aria-hidden className="text-muted" />
                                Convert to draft
                            </Menu.Item>
                        )}
                        <Menu.Item render={<a href={row.url} target="_blank" rel="noreferrer" />} className="mx-1 flex h-[30px] cursor-pointer items-center gap-[9px] rounded-[6px] px-2.5 text-[12.5px] text-body no-underline outline-none max-lg:h-11 max-lg:text-[15px] data-[highlighted]:bg-panel-2">
                            <ExternalLink size={14} aria-hidden className="text-muted" />
                            Open on GitHub
                        </Menu.Item>
                    </Menu.Popup>
                </Menu.Positioner>
            </Menu.Portal>
        </Menu.Root>
    );
}

const SUB_TONE = { ok: 'text-ok', muted: 'text-muted', fail: 'text-fail' } as const;

function PullRequestLine({ row, index, flow, canDrive, isFirstMergeable, hasOwnControl, showRepository }: { row: PullRequestRow; index: number; flow: PullRequestFlow; canDrive: boolean; isFirstMergeable: boolean; /** The list ends with the whole merge control of this row, so the row has no button. */ hasOwnControl: boolean; showRepository: boolean }) {
    const armedSummary = row.armedMerge === null ? null : { text: row.armedMerge.state === 'armed' ? armLabel(row.armedMerge.methodLabel, row.armedMerge.tellsOnly) : armedTitle(row.armedMerge).title.replace(/ of #\d+/, ''), tone: row.armedMerge.state === 'armed' ? ('muted' as const) : ('fail' as const) };
    const summary = row.state === 'open' ? (armedSummary ?? rowSummary(row)) : { text: row.state === 'merged' ? 'Merged' : 'Closed', tone: row.state === 'merged' ? ('ok' as const) : ('muted' as const) };
    const isMerging = flow.isMerging(row);
    const method = defaultMethod(row);

    return (
        <li className="group flex items-center gap-2.5 rounded-[7px] px-2.5 py-2 hover:bg-panel-2 max-lg:flex-wrap max-lg:justify-end" data-testid={`pull-request-line-${row.number}`} data-state={row.state}>
            <span className={cn('tnum inline-flex size-[18px] shrink-0 items-center justify-center rounded-full bg-panel-2 text-[10.5px] font-semibold text-muted group-hover:bg-panel', row.state === 'merged' && 'bg-merged-soft text-merged')} aria-label={`Number ${index + 1} in merge order`}>
                {row.state === 'merged' ? <GitMerge size={11} strokeWidth={2.4} aria-hidden /> : index + 1}
            </span>
            {/* A phone has no room for the name beside three buttons, so they take a line of their own. */}
            <div className="flex min-w-0 flex-1 flex-col gap-0.5 max-lg:basis-[calc(100%-1.75rem)]">
                <div className="flex min-w-0 items-center gap-1.5 text-[12.5px] max-lg:text-[14.5px]">
                    <span className="tnum shrink-0 font-mono text-muted">#{row.number}</span>
                    <span className="truncate">{row.title}</span>
                </div>
                <div className="line-clamp-2 text-[11.5px] text-muted max-lg:text-[13px]">
                    <span className="font-mono">{showRepository ? row.repo : row.repo.split('/').pop()}</span> · <span className={SUB_TONE[summary.tone]}>{summary.text}</span>
                </div>
            </div>
            {row.state !== 'closed' && <ReviewPageLink url={row.url} label="Review" size="sm" className="max-lg:h-11" />}
            {row.state === 'open' && <RowMenu row={row} flow={flow} />}
            {row.state !== 'open' && (
                <ActionLink variant="ghost" size="sm" href={row.url} target="_blank" rel="noreferrer" aria-label={`Open #${row.number} on GitHub`} data-testid={`row-open-${row.number}`}>
                    <ExternalLink size={14} aria-hidden />
                </ActionLink>
            )}
            {canDrive && row.state === 'open' && !hasOwnControl && (
                <span className="flex w-[6.5rem] shrink-0 justify-end max-lg:w-[5.75rem] max-lg:[&>button]:w-full max-lg:[&>button]:px-1">
                    {row.isDraft ? (
                        <ReadyButton row={row} flow={flow} isShort variant="default" className="h-6 rounded-[5px] px-2 text-[11.5px] max-lg:h-10 max-lg:text-[14px]" />
                    ) : isMerging ? (
                        <ActionButton variant="go" size="sm" disabled data-testid={`merge-running-${row.number}`}>
                            <Spinner size={12} />
                            Merging…
                        </ActionButton>
                    ) : (
                        <ActionButton variant={isFirstMergeable ? 'go' : 'default'} size="sm" onClick={(event) => flow.requestMerge(row, { method, trigger: event.currentTarget })} data-testid={`merge-row-${row.number}`}>
                            {row.merge.isMergeable ? 'Merge' : 'Merge…'}
                        </ActionButton>
                    )}
                </span>
            )}
        </li>
    );
}

/** The popover of the header button for several pull requests: each with its own action, and one merge for the ones that are ready. */
export function SeveralPullRequestsList({ rows, canDrive, showRepository }: { rows: PullRequestRow[]; canDrive: boolean; showRepository: boolean }) {
    const flow = usePullRequestFlow();
    const open = rows.filter((row) => row.state === 'open');
    const common = defaultCommonMethod(open);
    const [method, setMethod] = useState<MergeMethod | null>(common);
    const label = common === null ? null : (commonMethods(open).find((candidate) => candidate.method === method)?.label ?? 'Squash and merge');
    const plan = mergeAllPlan(open, label);
    const firstMergeable = open.find((row) => row.merge.isMergeable && !row.isDraft)?.rowId;
    // The last pull request decides whether the thread closes, so it gets the whole control: the choice, or why the thread stays open.
    const last = canDrive && open.length === 1 && open[0].rowId === firstMergeable ? open[0] : null;

    return (
        <>
            <ol className="m-0 flex list-none flex-col px-1 pb-1.5 max-lg:px-2.5" data-testid="pull-request-lines">
                {rows.map((row, index) => (
                    <PullRequestLine key={row.rowId} row={row} index={index} flow={flow} canDrive={canDrive} isFirstMergeable={row.rowId === firstMergeable} hasOwnControl={row.rowId === last?.rowId} showRepository={showRepository} />
                ))}
            </ol>
            {last !== null && (
                <div className="border-t border-hair px-3.5 max-lg:px-5 py-3" data-testid="merge-last">
                    <MergeControl key={last.rowId} row={last} flow={flow} />
                </div>
            )}
            {canDrive && plan !== null && (
                <div className="flex flex-col gap-2 border-t border-hair px-3.5 max-lg:px-5 py-3" data-testid="merge-all">
                    {flow.isMergingAll ? (
                        <ActionButton variant="go" disabled className="w-full opacity-85" data-testid="merge-all-running">
                            <Spinner />
                            Merging…
                        </ActionButton>
                    ) : (
                        <MergePair
                            flow={flow}
                            rowIds={plan.toMerge.map((row) => row.rowId)}
                            labels={{ usual: plan.button, keep: `${plan.button}, keep open`, continue: `${plan.button} and continue`, close: `${plan.button}, close thread` }}
                            methods={common === null ? null : commonMethods(open)}
                            method={common === null ? null : method}
                            onMethod={setMethod}
                            onMerge={(keepsOpen, trigger) => flow.requestMergeAll(plan.toMerge, common === null ? null : method, trigger, keepsOpen)}
                            testId="merge-all-button"
                        />
                    )}
                    <div className="text-[11.5px] text-muted" data-testid="merge-all-caption">{plan.caption}</div>
                </div>
            )}
        </>
    );
}

