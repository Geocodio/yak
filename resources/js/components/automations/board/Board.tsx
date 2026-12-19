import { Button, cn } from '@geocodio/console-ui';
import { RotateCcw } from 'lucide-react';
import { useMemo, useRef, type ReactNode } from 'react';
import type { AutomationBoardProps, BoardRun } from '@/types/automationBoard';
import { buildBoxes, buildEdges, firstLine, type BoxSpec, type InspectorKey } from './boardModel.ts';
import { canReplay, replayPlan } from './runs.ts';
import { Chip, ICONS, SkeletonLine } from './parts';
import { useEdgeLayout } from './useEdgeLayout';
import { useReplay } from './useReplay';
import { formatUsd } from '@/lib/format';

type Props = Pick<AutomationBoardProps, 'automation' | 'guardrails' | 'memory' | 'counts' | 'cost'> & {
    repository: string;
    selectedRun: BoardRun | null;
    openBox: InspectorKey | null;
    onOpen: (key: InspectorKey | null) => void;
    /** The inspector, drawn inside the board so it slides over the boxes. It is told whether the columns are stacked. */
    children?: (isStacked: boolean) => ReactNode;
};

const weekdayAndTime = (at: string): string => new Date(at).toLocaleString('en-US', { weekday: 'long', hour: 'numeric', minute: '2-digit' });

/** The picture of an automation: what starts it, what it does with its memory, and what it can produce. */
export function Board({ automation, guardrails, memory, counts, cost, repository, selectedRun, openBox, onOpen, children }: Props) {
    const grid = useRef<HTMLDivElement>(null);
    const dot = useRef<HTMLSpanElement>(null);
    const boxes = useMemo(() => buildBoxes(automation, guardrails, counts), [automation, guardrails, counts]);
    const specs = useMemo(() => buildEdges(boxes, counts), [boxes, counts]);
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

    const box = (spec: BoxSpec) => (
        <BoxButton key={spec.id} spec={spec} isPressed={openBox === spec.inspector && spec.inspector !== null} isDim={view.isPlaying && !view.reached.has(spec.id)} isFlash={view.flashing.has(spec.id)} onOpen={() => onOpen(spec.inspector)}>
            {spec.kind === 'prompt' && <AgentLine model={automation.model} effort={automation.effort} cost={cost} />}
            {spec.kind === 'memory' && <MemoryPeek text={memoryText} />}
        </BoxButton>
    );

    return (
        <div className="relative overflow-hidden" data-testid="automation-board">
            <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-2 border-b border-hair bg-panel px-3.5 py-2.5">
                <span className="text-[12.5px] text-faint" data-testid="board-hint">{counts === undefined ? 'Counting the last runs' : `Numbers on the boxes count the last ${counts.days} days.`}</span>
                <Button
                    icon={<RotateCcw size={13} />}
                    onClick={view.isPlaying ? stop : startReplay}
                    disabled={!canPlay && !view.isPlaying}
                    title={canPlay || view.isPlaying ? undefined : selectedRun === null ? 'Replay shows up after its first run.' : 'This run has not started yet.'}
                    data-testid="board-replay"
                >
                    {view.isPlaying ? 'Stop the replay' : selectedRun === null ? 'Replay a run' : `Replay ${new Date(selectedRun.at).toLocaleDateString('en-US', { weekday: 'long' })}'s run`}
                </Button>
            </div>

            <div className="ab-ground relative">
                <div ref={grid} className={cn('relative grid items-center gap-y-8 px-[clamp(14px,3vw,26px)] py-8', isStacked ? 'grid-cols-1' : 'min-h-[480px] grid-cols-[minmax(120px,1fr)_minmax(170px,1.15fr)_minmax(130px,1fr)] gap-x-[clamp(30px,6vw,76px)]')} data-testid="board-grid" data-stacked={isStacked}>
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
                    {!isStacked && edges.map((edge) => edge.label !== null && (
                        <span key={`label-${edge.key}`} className="ab-label rounded-pill border border-hair bg-panel px-1.5 py-px text-[11px] font-medium tabular-nums whitespace-nowrap text-muted shadow-card" style={{ left: edge.label.x, top: edge.label.y }}>
                            {edge.label.text}
                        </span>
                    ))}

                    {(['in', 'mid', 'out'] as const).map((column) => (
                        <div key={column} className={cn('relative z-[2] flex flex-col', column === 'mid' ? 'gap-[clamp(20px,4vw,46px)]' : 'gap-3.5')}>
                            {column !== 'mid' && <div className="-mt-0.5 mb-0.5 ml-0.5 text-[12px] font-medium text-faint">{column === 'in' ? 'Starts from' : 'Can produce'}</div>}
                            {columns(column).map(box)}
                        </div>
                    ))}

                    <span ref={dot} className="ab-pulse-dot left-0 top-0 opacity-0" aria-hidden="true" />
                </div>

                <div role="status" aria-live="polite" className={cn('pointer-events-none absolute bottom-3.5 left-1/2 z-[6] max-w-[92%] -translate-x-1/2 rounded-pill bg-body px-3 py-1.5 text-center text-[12.5px] font-medium text-panel transition-[opacity,transform] duration-300 motion-reduce:transition-none', view.caption === null ? 'translate-y-2 opacity-0' : 'opacity-100')} data-testid="replay-caption">
                    {view.caption}
                </div>
                {children?.(isStacked)}
            </div>
        </div>
    );
}

function BoxButton({ spec, isPressed, isDim, isFlash, onOpen, children }: { spec: BoxSpec; isPressed: boolean; isDim: boolean; isFlash: boolean; onOpen: () => void; children?: ReactNode }) {
    const Icon = ICONS[spec.icon];
    const isNever = spec.kind === 'never';
    const isPrompt = spec.kind === 'prompt';
    const className = cn(
        'ab-node block w-full min-w-0 rounded-[10px] border bg-panel p-[10px_12px] text-left shadow-card',
        isPrompt ? 'border-accent-edge p-[14px_16px]' : 'border-hair-strong',
        spec.kind === 'gate' && 'border-dashed',
        isNever ? 'ab-never cursor-default text-muted shadow-none' : 'cursor-pointer hover:-translate-y-px hover:border-[color-mix(in_srgb,var(--text)_22%,var(--border-strong))] hover:shadow-overlay',
        isPressed && 'border-accent shadow-[0_0_0_3px_var(--accent-soft)]',
        spec.isOff && 'opacity-60',
    );
    const body = (
        <>
            <div className="mb-0.5 flex items-center gap-[7px] text-[11.5px] font-medium text-faint">
                <span className={cn('grid size-5 shrink-0 place-items-center rounded-[6px]', ICON_TONE[spec.kind])}>
                    <Icon size={13} aria-hidden />
                </span>
                <span className="min-w-0 truncate">{spec.title}</span>
                {spec.level !== undefined && <Chip tone={spec.level.tone} className="ml-auto">{spec.level.label}</Chip>}
            </div>
            {spec.body !== '' && <div className={cn('break-words leading-snug', isPrompt ? 'text-[15px] font-semibold tracking-[-0.005em]' : isNever ? 'text-[13.5px]' : 'text-[13.5px] font-semibold')}>{spec.body}</div>}
            {children}
            {spec.chips !== undefined && spec.chips.length > 0 && (
                <div className="mt-1.5 flex flex-wrap gap-1">
                    {spec.chips.map((chip) => <Chip key={chip.label} tone={chip.tone}>{chip.label}</Chip>)}
                </div>
            )}
            {spec.sub !== null ? (
                spec.sub !== '' && <div className="mt-1.5 text-[12px] leading-snug tabular-nums text-muted">{spec.sub}</div>
            ) : (
                <SkeletonLine className="mt-2 w-2/3" />
            )}
        </>
    );

    return isNever ? (
        <div data-box={spec.id} data-testid={`box-${spec.id}`} className={className}>{body}</div>
    ) : (
        <button type="button" data-box={spec.id} data-testid={`box-${spec.id}`} data-dim={isDim} data-flash={isFlash} aria-pressed={isPressed} aria-label={`${spec.title}: ${(spec.body || firstLine(spec.title)).replace(/\.$/, '')}. Change it.`} onClick={onOpen} className={className}>
            {body}
        </button>
    );
}

const ICON_TONE: Record<BoxSpec['kind'], string> = {
    input: 'bg-panel-2 text-muted',
    gate: 'bg-brand-soft text-brand',
    prompt: 'bg-accent-soft text-accent-text',
    memory: 'bg-merged-soft text-merged',
    output: 'bg-panel-2 text-muted',
    never: 'bg-panel-2 text-muted',
};

function AgentLine({ model, effort, cost }: { model: string | null; effort: string | null; cost: AutomationBoardProps['cost'] }) {
    return (
        <div className="mt-2.5 flex flex-wrap items-center gap-x-1.5 border-t border-dashed border-hair-strong pt-2.5 text-[12px] text-muted">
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
