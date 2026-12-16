import { Badge, StatusPill, cn } from '@geocodio/console-ui';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties, type ReactNode } from 'react';
import type { PipelineNodeState, PrReviewPipeline, PrReviewPipelineCandidate, PrReviewPipelineSpecialist } from '@/types/prReviews';
import { ReviewPipelineDetail, conclusionLabel } from './ReviewPipelineDetail';
import { shortModel, DECISION_LABEL, STATE_LABEL, StatusIcon, candidateOutcome, duration, endedAt, formatUsd, hasDeepReview, runNodeId, seconds, specialistNodeId, summary, totalCost } from './pipelineParts';

/*
 * The review pipeline of one run as a graph, with a detail panel for the selected node.
 *
 * Usage: <ReviewPipeline pipeline={run.pipeline} modelLabels={modelLabels} />
 *
 * Seven columns: first review, the decision, post first review over the specialists, merge, prove, post deep
 * review and the "Yak review" check. The lead agent is a region around specialists, merge and prove. Connectors
 * are measured from the rendered nodes and redrawn on resize, on font load and on every new set of data.
 */

type Edge = [from: string, to: string, bend?: 'out' | 'in'];
type Wire = { d: string; kind: WireKind; dots: [number, number][] };
type WireKind = 'run' | 'skip' | 'wait' | 'plain';
type Geometry = { width: number; height: number; wires: Wire[]; region: CSSProperties; tab: CSSProperties };

const WIRE_STROKE: Record<WireKind, CSSProperties> = {
    plain: { stroke: 'color-mix(in srgb, var(--text-3) 70%, transparent)' },
    wait: { stroke: 'var(--border-strong)' },
    skip: { stroke: 'var(--border-strong)', strokeDasharray: '3 4' },
    run: { stroke: 'var(--info)' },
};
const DOT_FILL: Record<WireKind, string> = { plain: 'var(--text-2)', wait: 'var(--text-3)', skip: 'var(--text-3)', run: 'var(--info)' };
const WIRE_ORDER: Record<WireKind, number> = { skip: 0, wait: 0, plain: 1, run: 2 };

const SELECTED = '!border-accent !shadow-[0_0_0_2px_var(--accent-ring)]';
const NODE_STATE: Record<PipelineNodeState, string> = {
    done: '',
    running: 'border-[color-mix(in_srgb,var(--info)_35%,var(--border-strong))] bg-info-soft',
    failed: 'border-[color-mix(in_srgb,var(--fail)_35%,var(--border-strong))] bg-fail-soft',
    waiting: 'shadow-none',
    skipped: 'border-dashed bg-sidebar shadow-none',
};
const ROW_STATE: Record<PipelineNodeState, string> = { done: '', running: 'bg-info-soft', failed: 'bg-fail-soft', waiting: '[&>span:nth-child(2)]:text-muted', skipped: '[&>span:nth-child(2)]:text-muted' };
const TAB = 'absolute left-0 top-0 flex h-[23px] max-w-full items-center gap-[5px] overflow-hidden whitespace-nowrap rounded-t-control border border-b-0 border-hair-strong bg-panel px-2 text-[11.5px] font-semibold text-body';
const BOX = 'relative rounded-card rounded-tl-none border border-hair-strong bg-panel p-1 shadow-card';

type Select = { selected: string; onSelect: (id: string) => void };

function Node({ id, state, name, line2, time, title, selected, onSelect }: Select & { id: string; state: PipelineNodeState; name: ReactNode; line2?: ReactNode; time?: ReactNode; title?: string }) {
    return (
        <button
            type="button"
            data-node={id}
            data-state={state}
            data-testid={`pipeline-node-${id}`}
            title={[typeof name === 'string' ? name : null, title].filter(Boolean).join(', ') || undefined}
            aria-pressed={selected === id}
            onClick={() => onSelect(id)}
            className={cn(
                'relative grid min-h-[46px] w-full min-w-0 grid-cols-[16px_minmax(0,1fr)_auto] items-center gap-x-[7px] rounded-control border border-hair-strong bg-panel py-1.5 pl-[9px] pr-2.5 text-left shadow-card hover:border-faint',
                NODE_STATE[state],
                selected === id && SELECTED,
            )}
        >
            <StatusIcon kind={state} className="row-start-1" />
            <span className={cn('col-[2/4] min-w-0 truncate text-[12.5px] font-medium leading-[17px]', state === 'waiting' || state === 'skipped' ? 'text-muted' : 'text-body')}>
                {name}
                <span className="sr-only">, {STATE_LABEL[state]}</span>
            </span>
            {/* Without a time, the second line takes the time's column too. */}
            <span className={cn('flex min-w-0 items-center gap-[5px] overflow-hidden text-ellipsis whitespace-nowrap text-[11px] leading-4 text-muted', time == null ? 'col-[2/4]' : 'col-start-2')}>{line2}</span>
            {time != null && <span className="col-start-3 whitespace-nowrap text-[11px] leading-4 tabular-nums text-muted">{time}</span>}
        </button>
    );
}

function Row({ id, state, icon, label, time, anchor = false, selected, onSelect, testId }: Select & { id: string; state: PipelineNodeState; icon?: ReactNode; label: ReactNode; time?: ReactNode; anchor?: boolean; testId?: string }) {
    return (
        <button
            type="button"
            data-anchor={anchor || undefined}
            data-testid={testId ?? `pipeline-node-${id}`}
            data-state={state}
            aria-pressed={selected === id}
            onClick={() => onSelect(id)}
            className={cn('grid h-[27px] w-full grid-cols-[16px_minmax(0,1fr)_auto] items-center gap-x-[7px] whitespace-nowrap rounded-chip border border-transparent pl-[5px] pr-1.5 text-left text-[12px] text-body hover:bg-panel-2', ROW_STATE[state], selected === id && SELECTED)}
        >
            {icon ?? <StatusIcon kind={state} />}
            <span className="min-w-0 truncate">{label}</span>
            <span className="text-[11px] tabular-nums text-muted">{time}</span>
        </button>
    );
}

function Group({ id, state, tab, title, children }: { id: string; state: PipelineNodeState; tab: ReactNode; title?: string; children: ReactNode }) {
    return (
        <div className="relative pt-[22px]" data-node={id} data-state={state} data-testid={`pipeline-node-${id}`}>
            <div className={TAB} title={title}>
                {tab}
            </div>
            <div className={BOX} data-box>
                {children}
            </div>
        </div>
    );
}

/** The model's family on the graph ("Opus"); the full label ("Opus 5.5") is its title and lives in the detail panel. */
const ModelBadge = ({ label }: { label: string | null }) => (label === null || label === '' ? null : <Badge tone="neutral" title={label} className="shrink-0">{shortModel(label)}</Badge>);

/** Edges as [from, to, bend]: `out` bends near the source (a fan-out), `in` near the target (a fan-in). */
function edgesFor(pipeline: PrReviewPipeline): Edge[] {
    const edges: Edge[] = [['first', 'decision'], ['decision', 'post-first', 'out'], ['post-first', 'check', 'in']];
    const tail: Edge[] = [['merge', 'prove'], ['prove', 'post-deep'], ['post-deep', 'check', 'in']];

    if (!hasDeepReview(pipeline) || pipeline.specialists.length === 0) {
        return [...edges, ['decision', 'specialists', 'out'], ['specialists', 'merge', 'in'], ...tail];
    }

    for (const specialist of pipeline.specialists) {
        edges.push(['decision', specialistNodeId(specialist), 'out']);
        if (specialist.runs.length > 0) {
            edges.push([specialistNodeId(specialist), 'merge', 'in']);
        }
    }

    return [...edges, ...tail];
}

/** Every id the graph draws, in the order the default selection looks for a running node. */
function nodeIds(pipeline: PrReviewPipeline): string[] {
    const specialists = pipeline.specialists.length === 0 ? ['specialists'] : pipeline.specialists.flatMap((specialist) => (specialist.runs.length > 1 ? specialist.runs.map((run) => runNodeId(specialist.name, run.run)) : [specialistNodeId(specialist)]));
    const candidates = hasDeepReview(pipeline) ? pipeline.prove.candidates.map((_, index) => `candidate-${index}`) : [];

    return ['first', 'decision', 'post-first', ...specialists, 'merge', 'prove', ...candidates, 'post-deep', 'lead', 'check'];
}

function stateOf(pipeline: PrReviewPipeline, id: string): PipelineNodeState | null {
    const fixed: Record<string, PipelineNodeState> = { first: pipeline.first.state, decision: pipeline.decision.state, 'post-first': pipeline.postFirst.state, merge: pipeline.merge.state, prove: pipeline.prove.state, 'post-deep': pipeline.postDeep.state, lead: pipeline.lead.state, check: pipeline.check.state };

    if (id in fixed) {
        return fixed[id];
    }

    for (const specialist of pipeline.specialists) {
        if (specialistNodeId(specialist) === id) {
            return specialist.runs.length === 1 ? specialist.runs[0].state : specialist.state;
        }
        const run = specialist.runs.find((entry) => runNodeId(specialist.name, entry.run) === id);
        if (run !== undefined) {
            return run.state;
        }
    }

    return null;
}

function defaultSelection(pipeline: PrReviewPipeline): string {
    if (pipeline.first.state === 'failed') {
        return 'first';
    }

    if (!hasDeepReview(pipeline)) {
        return 'decision';
    }

    if (['running', 'done', 'failed'].includes(pipeline.prove.state)) {
        return 'prove';
    }

    if (pipeline.lead.state === 'failed') {
        return 'lead';
    }

    return nodeIds(pipeline).find((id) => !id.startsWith('candidate-') && stateOf(pipeline, id) === 'running') ?? 'first';
}

/** The current time, re-read every second only while the run is live; a finished run does not re-render. */
function useLiveNow(isLive: boolean): number {
    const [now, setNow] = useState(() => Date.now());

    useEffect(() => {
        if (!isLive) {
            return;
        }
        setNow(Date.now());
        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [isLive]);

    return now;
}

function SpecialistNode({ specialist, model, now, ...select }: Select & { specialist: PrReviewPipelineSpecialist; model: (id: string | null) => string | null; now: number }) {
    const id = specialistNodeId(specialist);
    const runTime = (run: PrReviewPipelineSpecialist['runs'][number]) => duration(run.startedAt, run.finishedAt, run.state === 'running' ? now : null);

    if (specialist.runs.length === 0) {
        return (
            <Node
                id={id}
                state={specialist.state}
                name={specialist.name}
                title={model(specialist.model) ?? undefined}
                line2={
                    <>
                        <ModelBadge label={model(specialist.model)} />
                        {/* A note, not a time: it gives way to the model badge when the column is tight. */}
                        <span className="ml-auto min-w-0 truncate">{specialist.state === 'skipped' ? 'Not selected' : 'Waiting'}</span>
                    </>
                }
                {...select}
            />
        );
    }

    if (specialist.runs.length === 1) {
        const run = specialist.runs[0];

        return <Node id={id} state={run.state} name={specialist.name} title={model(specialist.model) ?? undefined} line2={<ModelBadge label={model(specialist.model)} />} time={runTime(run)} {...select} />;
    }

    return (
        <Group
            id={id}
            state={specialist.state}
            title={[specialist.name, model(specialist.model)].filter(Boolean).join(', ')}
            tab={
                <>
                    <span className="min-w-0 truncate">{specialist.name}</span> <ModelBadge label={model(specialist.model)} /> <span className="shrink-0 font-normal text-muted">{specialist.runs.length} runs</span>
                </>
            }
        >
            {specialist.runs.map((run, index) => (
                <Row key={run.id} id={runNodeId(specialist.name, run.run)} state={run.state} label={`Run ${run.run}`} time={runTime(run)} anchor={index === 0} {...select} />
            ))}
        </Group>
    );
}

function ProveBlock({ pipeline, showAll, onToggleAll, ...select }: Select & { pipeline: PrReviewPipeline; showAll: boolean; onToggleAll: () => void }) {
    const { prove } = pipeline;
    const label =
        prove.total !== null ? `${prove.done} of ${prove.total} proven` : ({ waiting: 'Waits for the merge', running: 'Proving', done: 'Proven', failed: 'Stopped', skipped: 'Not reached' } as const)[prove.state];

    if (!hasDeepReview(pipeline)) {
        return <Node id="prove" state={prove.state} name="Prove" line2="Not run" {...select} />;
    }

    return (
        <Group
            id="prove"
            state={prove.state}
            tab={
                <>
                    Prove <span className="font-normal text-muted">one at a time</span>
                </>
            }
        >
            <Row id="prove" testId="pipeline-prove-summary" state={prove.state} label={label} anchor {...select} />
            {showAll &&
                prove.candidates.map((candidate: PrReviewPipelineCandidate, index) => {
                    const outcome = candidateOutcome(candidate);

                    return (
                        <Row
                            key={index}
                            id={`candidate-${index}`}
                            testId={`pipeline-candidate-${index}`}
                            state="done"
                            icon={<StatusIcon kind={outcome.icon} />}
                            label={
                                <>
                                    <span className="tabular-nums text-muted">{candidate.n}</span>&nbsp;&nbsp;{outcome.short}
                                </>
                            }
                            {...select}
                        />
                    );
                })}
            {prove.candidates.length > 0 && (
                <button type="button" onClick={onToggleAll} aria-expanded={showAll} className="mb-[3px] ml-7 mt-0.5 block text-[11.5px] text-accent-text hover:underline" data-testid="pipeline-show-all">
                    {showAll ? 'Hide candidates' : 'Show all candidates'}
                </button>
            )}
        </Group>
    );
}

export function ReviewPipeline({ pipeline, modelLabels }: { pipeline: PrReviewPipeline; modelLabels: Record<string, string> }) {
    const [picked, setPicked] = useState<string | null>(null);
    const [showAll, setShowAll] = useState(false);
    const [geometry, setGeometry] = useState<Geometry | null>(null);
    const canvasRef = useRef<HTMLDivElement>(null);
    const isLive = pipeline.state === 'running' || pipeline.state === 'queued';
    const now = useLiveNow(isLive);
    const isDeep = hasDeepReview(pipeline);
    const ids = useMemo(() => new Set(nodeIds(pipeline)), [pipeline]);
    // A candidate row only stays selected while the rows are shown; hiding them hands the selection back to Prove.
    const visiblePick = picked !== null && picked.startsWith('candidate-') && !showAll ? 'prove' : picked;
    const selected = visiblePick !== null && ids.has(visiblePick) ? visiblePick : defaultSelection(pipeline);
    const select: Select = { selected, onSelect: setPicked };
    const model = useCallback((id: string | null) => (id === null ? null : (modelLabels[id] ?? id)), [modelLabels]);
    const edges = useMemo(() => edgesFor(pipeline), [pipeline]);
    const edgesRef = useRef(edges);
    edgesRef.current = edges;

    const layout = useCallback(() => {
        const canvas = canvasRef.current;
        if (canvas === null) {
            return;
        }

        const box = (id: string, origin: DOMRect) => {
            const element = canvas.querySelector<HTMLElement>(`[data-grid] [data-node="${CSS.escape(id)}"]`);
            if (element === null) {
                return null;
            }
            const frame = (element.querySelector<HTMLElement>('[data-box]') ?? element).getBoundingClientRect();
            const anchor = (element.querySelector<HTMLElement>('[data-anchor]') ?? element.querySelector<HTMLElement>('[data-box]') ?? element).getBoundingClientRect();

            return { left: frame.left - origin.left, right: frame.right - origin.left, top: frame.top - origin.top, bottom: frame.bottom - origin.top, cy: anchor.top + anchor.height / 2 - origin.top, state: element.dataset.state };
        };

        // Merge, Prove and Post deep review line up on the first specialist's first row.
        const aligned = Array.from(canvas.querySelectorAll<HTMLElement>('[data-align]'));
        aligned.forEach((element) => (element.style.marginTop = '0px'));
        let origin = canvas.getBoundingClientRect();
        const firstSpecialist = canvas.querySelector<HTMLElement>('[data-specialists] > [data-node]')?.dataset.node;
        const target = firstSpecialist === undefined ? null : box(firstSpecialist, origin)?.cy;
        aligned.forEach((element) => {
            const own = box(element.querySelector<HTMLElement>('[data-node]')?.dataset.node ?? '', origin);
            if (target !== null && target !== undefined && own !== null) {
                element.style.marginTop = `${Math.max(0, target - own.cy)}px`;
            }
        });
        origin = canvas.getBoundingClientRect();

        // The lead agent's region wraps Specialists, Merge and Prove.
        const column = canvas.querySelector<HTMLElement>('[data-specialists]')?.getBoundingClientRect();
        const prove = box('prove', origin);
        const merge = box('merge', origin);
        if (column === undefined || prove === null || merge === null) {
            return;
        }
        // The region keeps 14px around its nodes, less when a narrow card tightens the column gap.
        const pad = Math.min(14, Math.floor(parseFloat(getComputedStyle(canvas.querySelector<HTMLElement>('[data-grid]')!).columnGap) / 2) - 1);
        const left = column.left - origin.left - pad;
        const top = column.top - origin.top - pad;
        const bottom = Math.max(column.bottom - origin.top, prove.bottom, merge.bottom) + pad;

        const wires: Wire[] = [];
        for (const [from, to, bend] of edgesRef.current) {
            const a = box(from, origin);
            const b = box(to, origin);
            if (a === null || b === null) {
                continue;
            }
            const [x1, y1, x2, y2] = [a.right, a.cy, b.left, b.cy];
            const kind: WireKind = b.state === 'running' ? 'run' : a.state === 'skipped' || b.state === 'skipped' ? 'skip' : a.state === 'waiting' || b.state === 'waiting' ? 'wait' : 'plain';
            let d = `M${x1} ${y1}H${x2}`;
            if (Math.abs(y1 - y2) >= 0.5) {
                // The elbow sits 13px from its node, closer when a narrow card tightens the gap.
                const offset = Math.min(13, Math.max(6, (x2 - x1) / 2));
                const elbow = bend === 'out' ? x1 + offset : x2 - offset;
                const radius = Math.min(8, Math.abs(y2 - y1) / 2, offset - 3);
                const sign = y2 > y1 ? 1 : -1;
                d = `M${x1} ${y1}H${elbow - radius}Q${elbow} ${y1} ${elbow} ${y1 + sign * radius}V${y2 - sign * radius}Q${elbow} ${y2} ${elbow + radius} ${y2}H${x2}`;
            }
            wires.push({ d, kind, dots: [[x1, y1], [x2, y2]] });
        }
        wires.sort((p, q) => WIRE_ORDER[p.kind] - WIRE_ORDER[q.kind]);

        setGeometry({
            width: origin.width,
            height: origin.height,
            wires,
            region: { left, top, width: prove.right + pad - left, height: bottom - top },
            tab: { left, top: top - 23 },
        });
    }, []);

    // Redraw when the data changes and whenever the canvas or any node changes size, such as a ticking time
    // that widens its column while the canvas keeps its width.
    useLayoutEffect(() => {
        const canvas = canvasRef.current;
        if (canvas === null) {
            return;
        }
        layout();
        let isMounted = true;
        const observer = new ResizeObserver(() => layout());
        observer.observe(canvas);
        canvas.querySelectorAll('[data-grid] [data-node], [data-grid] [data-box]').forEach((element) => observer.observe(element));
        document.fonts?.ready.then(() => isMounted && layout());

        return () => {
            isMounted = false;
            observer.disconnect();
        };
    }, [layout, pipeline, showAll]);

    const { first, decision, postFirst, lead, merge, postDeep, check } = pipeline;
    const total = seconds(first.startedAt, endedAt(pipeline), isLive ? now : null);
    const cost = totalCost(pipeline);
    const meta = [total === null ? null : duration(first.startedAt, endedAt(pipeline), isLive ? now : null), cost === null ? null : `${formatUsd(cost)}${isLive ? ' so far' : ''}`].filter(Boolean).join(' · ');
    const posted = postFirst.state === 'done' ? duration(first.finishedAt, postFirst.at, null) : null;
    const leadMeta = !isDeep
        ? 'did not run'
        : lead.state === 'waiting'
          ? 'Waiting'
          : [
                `${lead.steps ?? 0} of ${lead.stepLimit} steps`,
                duration(lead.startedAt, lead.finishedAt, lead.state === 'running' ? now : null),
                lead.costUsd === null ? null : `${formatUsd(lead.costUsd)}${lead.state === 'running' ? ' so far' : ''}`,
            ]
                .filter(Boolean)
                .join(' · ');
    const pill = pipeline.state === 'queued' ? <StatusPill tone="idle" label="Queued" pulse /> : pipeline.state === 'running' ? <StatusPill tone="info" label="Running" pulse /> : pipeline.state === 'failed' ? <StatusPill tone="fail" label={lead.state === 'failed' ? 'Deep review failed' : 'Failed'} /> : <StatusPill tone="ok" label="Done" />;
    const checkLine = ({ running: 'In progress', failed: 'Did not finish', skipped: 'No check', waiting: 'Waiting', done: conclusionLabel(check.conclusion) } as const)[check.state];

    return (
        <section className="rounded-card border border-hair bg-panel shadow-card" aria-labelledby="review-pipeline-title" data-testid="review-pipeline">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-b border-hair px-4 py-3">
                <h2 id="review-pipeline-title" className="text-[13px] font-semibold text-body">
                    Review pipeline
                </h2>
                <span className="min-w-[240px] flex-1 text-[12.5px] text-muted">{summary(pipeline)}</span>
                {pill}
                {meta !== '' && <span className="text-[12px] tabular-nums text-muted">{meta}</span>}
            </div>
            <div className="@container overflow-x-auto border-b border-hair bg-sidebar" data-pipeline-scroller>
                <div ref={canvasRef} className="relative mx-auto w-full min-w-min max-w-[1194px] px-2 pb-6 pt-[22px] @[1100px]:px-3.5">
                    <div className={cn('absolute z-0 rounded-card border border-hair-strong', isDeep ? 'bg-[color-mix(in_srgb,var(--panel)_45%,transparent)]' : 'border-dashed')} style={geometry?.region ?? { display: 'none' }} />
                    <button
                        type="button"
                        data-testid="pipeline-node-lead"
                        data-state={lead.state}
                        aria-pressed={selected === 'lead'}
                        onClick={() => setPicked('lead')}
                        style={geometry?.tab ?? { display: 'none' }}
                        className={cn('absolute z-[3] flex h-6 items-center gap-1.5 whitespace-nowrap rounded-t-control border border-b-0 border-hair-strong pl-[7px] pr-[9px] text-[11.5px] text-body', isDeep ? 'bg-panel' : 'border-dashed bg-sidebar', selected === 'lead' && SELECTED)}
                    >
                        <StatusIcon kind={lead.state} />
                        <b className="font-semibold">Lead agent</b>
                        <ModelBadge label={model(lead.model)} />
                        <span className="tabular-nums text-muted">{leadMeta}</span>
                    </button>
                    <svg className="pointer-events-none absolute inset-0 z-[1] overflow-visible" width={geometry?.width} height={geometry?.height} aria-hidden>
                        {geometry?.wires.map((wire, index) => <path key={index} d={wire.d} fill="none" strokeWidth={1.5} style={WIRE_STROKE[wire.kind]} />)}
                        {geometry?.wires.flatMap((wire, index) => wire.dots.map(([cx, cy], end) => <circle key={`${index}-${end}`} cx={cx} cy={cy} r={3} strokeWidth={1.5} style={{ fill: DOT_FILL[wire.kind], stroke: 'var(--sidebar)' }} />))}
                    </svg>
                    <div data-grid className="relative z-[2] grid grid-cols-[minmax(115px,124fr)_minmax(112px,121fr)_minmax(140px,150fr)_minmax(96px,104fr)_minmax(146px,158fr)_minmax(132px,142fr)_minmax(143px,154fr)] gap-x-[12px] gap-y-[58px] @[1100px]:gap-x-[22px] @[1200px]:gap-x-[29px]">
                        <div className="col-start-1 row-start-1 flex min-w-0">
                            <Node id="first" state={first.state} name="First review" title={model(first.model) ?? undefined} line2={first.state === 'waiting' ? 'Waiting' : <ModelBadge label={model(first.model)} />} time={duration(first.startedAt, first.finishedAt, first.state === 'running' ? now : null)} {...select} />
                        </div>
                        <div className="col-start-2 row-start-1 flex min-w-0">
                            <Node
                                id="decision"
                                state={decision.state}
                                name="Deep review?"
                                line2={<span className={cn('whitespace-normal', decision.result === 'yes' ? 'font-semibold text-body' : 'text-muted')}>{decision.result === null ? 'Waiting' : DECISION_LABEL[decision.result]}</span>}
                                {...select}
                            />
                        </div>
                        <div className="col-start-3 row-start-1 flex min-w-0">
                            <Node id="post-first" state={postFirst.state} name="Post first review" line2={({ done: 'Posted', running: 'Posting', waiting: 'Waiting', skipped: 'Not posted', failed: 'Failed' } as const)[postFirst.state]} time={posted} {...select} />
                        </div>
                        <div className="col-start-7 row-start-1 flex min-w-0">
                            <Node id="check" state={check.state} name={'"Yak review" check'} line2={checkLine} time={check.state === 'skipped' ? null : duration(first.startedAt, endedAt(pipeline), isLive ? now : null)} {...select} />
                        </div>
                        <div className="col-start-3 row-start-2 flex min-w-0 flex-col gap-2.5 self-start" data-specialists>
                            {pipeline.specialists.length === 0 ? (
                                <Node id="specialists" state={isDeep ? 'waiting' : 'skipped'} name="Specialists" line2={isDeep ? 'Waiting' : 'Not run'} {...select} />
                            ) : (
                                pipeline.specialists.map((specialist) => <SpecialistNode key={specialist.name} specialist={specialist} model={model} now={now} {...select} />)
                            )}
                        </div>
                        <div className="col-start-4 row-start-2 min-w-0 self-start" data-align>
                            <Node id="merge" state={merge.state} name="Merge" line2={merge.state === 'done' ? (merge.candidates === null ? 'Done' : `${merge.candidates} to prove`) : ({ waiting: 'Waiting', running: 'Merging', failed: 'Stopped', skipped: 'Not run' } as const)[merge.state]} {...select} />
                        </div>
                        <div className="col-start-5 row-start-2 min-w-0 self-start" data-align>
                            <ProveBlock pipeline={pipeline} showAll={showAll} onToggleAll={() => setShowAll((value) => !value)} {...select} />
                        </div>
                        <div className="col-start-6 row-start-2 min-w-0 self-start" data-align>
                            <Node id="post-deep" state={postDeep.state} name="Post deep review" line2={({ done: 'Posted', running: 'Posting', waiting: 'Waiting', skipped: 'Not posted', failed: 'Failed' } as const)[postDeep.state]} {...select} />
                        </div>
                    </div>
                </div>
            </div>
            <ReviewPipelineDetail pipeline={pipeline} selected={selected} model={model} now={isLive ? now : null} />
        </section>
    );
}
