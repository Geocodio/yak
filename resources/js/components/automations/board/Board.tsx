import { Button, cn } from '@geocodio/console-ui';
import { Lock, RotateCcw } from 'lucide-react';
import { Fragment, useEffect, useMemo, useRef, type ReactNode } from 'react';
import type { AutomationBoardProps, BoardRun } from '@/types/automationBoard';
import { buildBoxes, buildEdges, firstLine, stackArrow, type BoxSpec, type InspectorKey } from './boardModel.ts';
import { canReplay, replayPlan } from './runs.ts';
import { Chip, ICONS, SkeletonLine } from './parts';
import { useEdgeLayout } from './useEdgeLayout';
import { useReplay } from './useReplay';
import { formatUsd } from '@/lib/format';

type Props = Pick<AutomationBoardProps, 'automation' | 'guardrails' | 'memory' | 'counts' | 'cost'> & {
    repository: string;
    selectedRun: BoardRun | null;
    /** Goes up by one each time a person asks to replay the selected run, from its detail. */
    replayRequest?: number;
    openBox: InspectorKey | null;
    onOpen: (key: InspectorKey | null) => void;
    /** The inspector, drawn inside the board so it slides over the boxes. It is told whether the columns are stacked. */
    children?: (isStacked: boolean) => ReactNode;
};

const weekdayAndTime = (at: string): string => new Date(at).toLocaleString('en-US', { weekday: 'long', hour: 'numeric', minute: '2-digit' });

/** The picture of an automation: what starts it, what it does with its memory, and what it can produce. */
export function Board({ automation, guardrails, memory, counts, cost, repository, selectedRun, replayRequest = 0, openBox, onOpen, children }: Props) {
    const root = useRef<HTMLDivElement>(null);
    const grid = useRef<HTMLDivElement>(null);
    const dot = useRef<HTMLSpanElement>(null);
    const boxes = useMemo(() => buildBoxes(automation, guardrails, counts), [automation, guardrails, counts]);
    const specs = useMemo(() => buildEdges(boxes), [boxes]);
    const { edges, isStacked } = useEdgeLayout(grid, specs);
    const { view, play, stop } = useReplay(edges, dot);
    const columns = (column: BoxSpec['column']) => boxes.filter((box) => box.column === column);
    const memoryText = memory.versions[repository]?.content ?? '';
    const canPlay = selectedRun !== null && canReplay(selectedRun);

    const startReplay = () => {
        if (selectedRun === null) {
            return;
        }

        onOpen(null);
        void play(replayPlan(automation, selectedRun, `${weekdayAndTime(selectedRun.at)}${selectedRun.repository === null ? '' : `, ${selectedRun.repository.split('/').pop()}`}`));
    };

    const handled = useRef(replayRequest);

    useEffect(() => {
        if (replayRequest === handled.current) {
            return;
        }

        handled.current = replayRequest;
        root.current?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        startReplay();
        // startReplay only reads the selected run, which is the one the request came from; the request counter is the sole trigger.
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- a new run alone must not start a replay
    }, [replayRequest]);

    const box = (spec: BoxSpec) => (
        <BoxButton key={spec.id} spec={spec} isPressed={openBox === spec.inspector && spec.inspector !== null} isDim={view.isPlaying && !view.reached.has(spec.id)} isFlash={view.flashing.has(spec.id)} onOpen={() => onOpen(spec.inspector)}>
            {spec.kind === 'prompt' && <AgentLine model={automation.model} effort={automation.effort} cost={cost} />}
            {spec.kind === 'memory' && <MemoryPeek text={memoryText} />}
        </BoxButton>
    );

    return (
        <div ref={root} className="relative overflow-hidden" data-testid="automation-board">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-hair bg-panel px-3.5 py-2.5">
                <span className="text-[12.5px] text-faint" data-testid="board-hint">{counts === undefined ? 'Counting the last runs' : `Numbers on the boxes count the last ${counts.days} days.`}</span>
                <Button
                    icon={<RotateCcw size={13} />}
                    onClick={view.isPlaying ? stop : startReplay}
                    disabled={!canPlay && !view.isPlaying}
                    title={canPlay || view.isPlaying ? undefined : selectedRun === null ? 'Replay shows up after its first run.' : 'This run has not started yet.'}
                    data-testid="board-replay"
                >
                    {view.isPlaying ? 'Stop the replay' : selectedRun === null ? 'Replay a run' : `Replay the run of ${new Date(selectedRun.at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}`}
                </Button>
            </div>

            <div className="ab-ground relative">
                <div ref={grid} className={cn('relative grid items-center gap-y-8 px-[clamp(14px,3vw,26px)] py-8', isStacked ? 'grid-cols-1 justify-items-center gap-y-0' : cn(openBox === null ? 'min-h-[480px]' : 'min-h-[680px]', 'grid-cols-[minmax(120px,1fr)_minmax(170px,1.15fr)_minmax(130px,1fr)] gap-x-[clamp(30px,6vw,76px)]'))} data-testid="board-grid" data-stacked={isStacked}>
                    {!isStacked && (
                        <svg className="ab-edges" aria-hidden="true">
                            <defs>
                                <marker id="ab-arrow" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="7" markerHeight="7" orient="auto-start-reverse">
                                    <path d="M0 0 8 4 0 8z" className="ab-head" />
                                </marker>
                            </defs>
                            {edges.map((edge) => (
                                <path key={edge.key} d={edge.d} className="ab-edge" data-style={edge.style} data-lit={view.litEdges.has(edge.key)} data-dim={view.isPlaying && !view.litEdges.has(edge.key)} markerEnd="url(#ab-arrow)" markerStart={edge.shape === 'pair' ? 'url(#ab-arrow)' : undefined} />
                            ))}
                        </svg>
                    )}

                    {(['in', 'mid', 'out'] as const).map((column, at) => (
                        <Fragment key={column}>
                            {isStacked && at > 0 && <StackArrow kind="down" />}
                            <div className={cn('relative z-[2] flex w-full flex-col', !isStacked && (column === 'mid' ? 'gap-[clamp(20px,4vw,46px)]' : 'gap-3.5'), isStacked && column !== 'mid' && 'gap-2')} data-testid={`board-column-${column}`}>
                                {column !== 'mid' && <div className="-mt-0.5 mb-0.5 ml-0.5 text-[12px] font-medium text-faint">{column === 'in' ? 'Starts from' : 'Can produce'}</div>}
                                {columns(column).map((spec, index, all) => (
                                    <Fragment key={spec.id}>
                                        {isStacked && column === 'mid' && index > 0 && <StackArrow kind={stackArrow(all[index - 1].id, spec.id)} />}
                                        {box(spec)}
                                    </Fragment>
                                ))}
                            </div>
                        </Fragment>
                    ))}

                    <span ref={dot} className="ab-pulse-dot left-0 top-0 opacity-0" aria-hidden="true" />
                </div>

                <div role="status" aria-live="polite" className={cn('pointer-events-none absolute bottom-3.5 left-1/2 z-[6] max-w-[92%] -translate-x-1/2 rounded-pill bg-body px-3 py-1.5 text-center text-[12.5px] font-medium text-panel transition-[opacity,transform] duration-300 motion-reduce:transition-none', view.caption === null ? 'translate-y-2 opacity-0' : 'opacity-100')} data-testid="replay-caption">
                    {view.caption}
                </div>
                {children?.(isStacked)}
            </div>
            <p className="flex items-center gap-2 border-t border-hair bg-panel px-3.5 py-2.5 text-[12.5px] text-muted" data-testid="board-never">
                <Lock size={13} aria-hidden className="shrink-0 text-faint" />
                No automation merges, deploys, releases, deletes data or spends money.
            </p>
        </div>
    );
}

/** The arrow between two boxes on the stacked board, where no line is drawn. */
function StackArrow({ kind }: { kind: 'down' | 'both' }) {
    return (
        <svg className="my-1 h-[26px] w-3.5 shrink-0 self-center text-[color-mix(in_srgb,var(--text-3)_70%,transparent)]" viewBox="0 0 14 26" aria-hidden="true" data-testid="stack-arrow" data-kind={kind}>
            <path d={kind === 'both' ? 'M7 4 V22 M2 9 L7 3 L12 9 M2 17 L7 23 L12 17' : 'M7 0 V22 M2 17 L7 23 L12 17'} fill="none" stroke="currentColor" strokeWidth="1.5" />
        </svg>
    );
}

function BoxButton({ spec, isPressed, isDim, isFlash, onOpen, children }: { spec: BoxSpec; isPressed: boolean; isDim: boolean; isFlash: boolean; onOpen: () => void; children?: ReactNode }) {
    const Icon = ICONS[spec.icon];
    const isPrompt = spec.kind === 'prompt';
    const isGate = spec.kind === 'gate';

    return (
        <button
            type="button"
            data-box={spec.id}
            data-kind={spec.kind}
            data-testid={`box-${spec.id}`}
            data-dim={isDim}
            data-flash={isFlash}
            aria-pressed={isPressed}
            aria-label={`${spec.title}: ${(spec.body || firstLine(spec.title)).replace(/\.$/, '')}. Change it.`}
            onClick={onOpen}
            className={cn('ab-node block w-full min-w-0 cursor-pointer text-left', isGate && 'text-center', spec.isOff && 'opacity-60')}
        >
            <div className={cn('mb-0.5 flex items-center gap-1.5 text-[11.5px] font-medium', isGate && 'justify-center')}>
                <Icon size={13} aria-hidden className="ab-mark shrink-0" />
                <span className="min-w-0 truncate text-faint">{spec.title}</span>
                {spec.level !== undefined && <Chip tone={spec.level.tone} className="ml-auto">{spec.level.label}</Chip>}
            </div>
            {spec.body !== '' && <div className={cn('break-words leading-snug', isPrompt ? 'text-[15px] font-semibold tracking-[-0.005em]' : 'text-[13.5px] font-semibold')}>{spec.body}</div>}
            {children}
            {spec.chips !== undefined && spec.chips.length > 0 && (
                <div className="mt-1.5 flex flex-wrap gap-1">
                    {spec.chips.map((chip) => <Chip key={chip.label} tone={chip.tone}>{chip.label}</Chip>)}
                </div>
            )}
            {spec.sub !== null ? (
                spec.sub !== '' && <div className="mt-1.5 text-[12px] leading-snug tabular-nums text-muted">{spec.sub}</div>
            ) : (
                <SkeletonLine className={cn('mt-2 w-2/3', isGate && 'mx-auto')} />
            )}
        </button>
    );
}

function AgentLine({ model, effort, cost }: { model: string | null; effort: string | null; cost: AutomationBoardProps['cost'] }) {
    return (
        <div className="mt-2.5 flex flex-wrap items-center gap-x-1.5 border-t border-dashed border-[var(--accent-edge)] pt-2.5 text-[12px] text-muted">
            <span aria-hidden="true" className="size-[7px] rounded-full bg-ok" />
            <span>Claude{model === null ? '' : `, ${model}`}{effort === null ? '' : `, ${effort} effort`}</span>
            {cost === undefined ? <SkeletonLine className="ml-auto w-14" /> : cost?.month != null && <span className="ml-auto text-faint tabular-nums">{formatUsd(cost.month, 0)} this month</span>}
        </div>
    );
}

/** The first lines of the memory of the repository, so the box says what the automation remembers. */
function MemoryPeek({ text }: { text: string }) {
    return text.trim() === '' ? (
        <div className="mt-1 text-[12.5px] text-muted">Nothing remembered yet</div>
    ) : (
        <pre className="mt-1.5 max-h-[52px] overflow-hidden rounded-[6px] bg-panel-2/60 px-2 py-1.5 font-mono text-[11.5px] leading-[1.55] whitespace-pre-wrap text-muted [mask-image:linear-gradient(#000_55%,transparent)]" aria-hidden="true">
            {text.split('\n').filter((line) => line.trim() !== '').slice(0, 3).join('\n')}
        </pre>
    );
}
