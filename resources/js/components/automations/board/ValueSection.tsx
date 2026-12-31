import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { LineChart } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { formatDay, formatUsd } from '@/lib/format';
import type { AutomationBoardProps, BoardRun, ReadingSeries } from '@/types/automationBoard';
import { Dot, SectionHead } from './parts';
import { RunDetail } from './RunDetail';
import { RUN_KIND_LABELS, RUN_KIND_ORDER, runHeadline, runKind, stripLabels, stripRuns, type RunKind } from './runs.ts';
import { CHART_SIZE, chartLabel, chartModel, deltaText, formatReading, summarizeSeries, type ChartMarker } from './value.ts';
import { useContentEntrance } from '@/lib/useContentEntrance';

type Props = Pick<AutomationBoardProps, 'automation' | 'runs' | 'counts' | 'value' | 'cost'> & {
    selectedRunId: number | null;
    onSelectRun: (id: number | null) => void;
    onReplay: () => void;
    onTry: () => void;
    isTrying: boolean;
};

export const KIND_CELL: Record<RunKind, string> = {
    result: 'bg-ok',
    quiet: 'bg-panel-2 shadow-[inset_0_0_0_1px_var(--border-strong)]',
    skipped: 'ab-hatch shadow-[inset_0_0_0_1px_var(--border-strong)]',
    asked: 'bg-accent',
    failed: 'bg-fail',
    running: 'bg-info animate-pulse motion-reduce:animate-none',
    waiting: 'bg-brand/60 animate-pulse motion-reduce:animate-none',
};

/** What the automation tracks over time with the pull requests pinned where they landed, and every run as one square. */
export function ValueSection({ automation, runs, counts, value, cost, selectedRunId, onSelectRun, onReplay, onTry, isTrying }: Props) {
    const selected = runs.find((run) => run.id === selectedRunId) ?? null;

    return (
        <section aria-labelledby="value-title" className="@container overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="value-section">
            <div className="px-4 pt-3.5"><SectionHead id="value-title" icon={<LineChart size={15} aria-hidden />} title="Runs and value" /></div>
            <div className="grid @2xl:grid-cols-[1fr_250px]">
                <div className="min-w-0 p-4 @2xl:border-r @2xl:border-hair">
                    <Chart value={value} runs={runs} />
                </div>
                <Figures value={value} counts={counts} cost={cost} />
            </div>
            <Strip runs={runs} selectedRunId={selectedRunId} onSelectRun={onSelectRun} nextRunAt={automation.nextRunAt} isActive={automation.isActive} onTry={onTry} isTrying={isTrying} canTry={automation.canEdit && automation.builtIn === null} />
            <div className="ab-disclosure border-t border-hair" data-open={selected !== null} data-testid="run-detail-wrap">
                <div>{selected !== null && <RunDetail key={selected.id} automation={automation} run={selected} cost={cost} onReplay={onReplay} />}</div>
            </div>
        </section>
    );
}

function Chart({ value, runs }: { value: AutomationBoardProps['value']; runs: BoardRun[] }) {
    const [index, setIndex] = useState(0);
    const [tip, setTip] = useState<{ x: number; y: number; text: string } | null>(null);
    const entrance = useContentEntrance(value === undefined);

    if (value === undefined) {
        return (
            <div data-testid="chart-loading" aria-busy="true">
                <Skeleton className="mb-3 h-4 w-48" />
                <Skeleton className="h-[200px] w-full" />
            </div>
        );
    }

    const series: ReadingSeries | undefined = value.series[Math.min(index, value.series.length - 1)];

    if (series === undefined || series.points.length === 0) {
        return <div className={entrance}><NoReadings hasRuns={runs.length > 0} /></div>;
    }

    return <div className={entrance}><ChartView series={series} all={value.series} index={index} onIndex={setIndex} markers={value.markers} tip={tip} onTip={setTip} /></div>;
}

function ChartView({ series, all, index, onIndex, markers, tip, onTip }: { series: ReadingSeries; all: ReadingSeries[]; index: number; onIndex: (index: number) => void; markers: NonNullable<AutomationBoardProps['value']>['markers']; tip: { x: number; y: number; text: string } | null; onTip: (tip: { x: number; y: number; text: string } | null) => void }) {
    const [box, setBox] = useState<HTMLDivElement | null>(null);
    const width = useMeasuredWidth(box);
    const size = useMemo(() => ({ ...CHART_SIZE, width, right: width - (CHART_SIZE.width - CHART_SIZE.right) }), [width]);
    const model = useMemo(() => chartModel(series, markers, size), [series, markers, size]);
    const summary = useMemo(() => summarizeSeries(series.points), [series]);

    if (model === null || summary === null) {
        return null;
    }

    const { height, left, right } = size;
    const pin = (marker: ChartMarker) => `#${marker.number}${marker.title === null ? '' : ` ${marker.title}`}, ${marker.state}`;
    const colour = (state: ChartMarker['state']) => (state === 'merged' ? 'var(--merged)' : state === 'closed' ? 'var(--fail)' : 'var(--brand)');

    return (
        <div ref={setBox} className="relative" data-testid="chart">
            <div className="mb-1.5 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <h3 className="text-[14px] font-semibold">{series.name}</h3>
                {all.length > 1 ? (
                    <div role="group" aria-label="Number to chart" className="flex gap-1">
                        {all.map((one, at) => <button key={one.name} type="button" aria-pressed={at === index} onClick={() => onIndex(at)} className="cursor-pointer rounded-chip px-1.5 py-0.5 text-[12px] text-muted aria-pressed:bg-panel-2 aria-pressed:font-medium aria-pressed:text-body">{one.name}</button>)}
                    </div>
                ) : <span className="text-[12.5px] text-muted">Recorded by the automation each run</span>}
            </div>
            <svg viewBox={`0 0 ${width} ${height}`} className="block h-auto w-full overflow-visible" role="img" aria-label={chartLabel(series, summary, markers, formatDay)}>
                {model.yTicks.map((tick) => (
                    <g key={tick.value}>
                        <line x1={left} x2={right} y1={tick.y} y2={tick.y} stroke="var(--border)" />
                        <text x={left - 8} y={tick.y + 3.5} textAnchor="end" className="fill-faint text-[11px] tabular-nums">{formatReading(tick.value, series.unit)}</text>
                    </g>
                ))}
                {model.xTicks.map((tick) => <text key={tick.at} x={tick.x} y={CHART_SIZE.bottom + 20} textAnchor="middle" className="fill-faint text-[11px] tabular-nums">{formatDay(tick.at)}</text>)}
                <path d={model.area} fill="var(--ok-soft)" />
                <line x1={model.points[0].x} x2={right} y1={model.baseline} y2={model.baseline} stroke="var(--text-3)" strokeDasharray="3 4" />
                <text x={right} y={model.baseline - 6} textAnchor="end" className="fill-faint text-[11px]">where it started</text>
                <path d={model.line} className="ab-draw" pathLength={1} fill="none" stroke="var(--brand)" strokeWidth={2} strokeLinejoin="round" strokeLinecap="round" />
                {model.points.length <= 40 && model.points.map((point) => <circle key={point.at} cx={point.x} cy={point.y} r={2.2} fill="var(--panel)" stroke="var(--brand)" strokeWidth={1.5} />)}
                {model.markers.map((marker) => (
                    <g key={`${marker.number}-${marker.state}`} tabIndex={0} role="img" aria-label={pin(marker)} className="cursor-pointer outline-none [&:focus-visible_circle]:stroke-[var(--accent)]" onMouseEnter={() => onTip({ x: marker.x, y: marker.y + (marker.state === 'merged' ? 0 : 22), text: pin(marker) })} onFocus={() => onTip({ x: marker.x, y: marker.y + (marker.state === 'merged' ? 0 : 22), text: pin(marker) })} onMouseLeave={() => onTip(null)} onBlur={() => onTip(null)}>
                        <circle cx={marker.x} cy={marker.y + (marker.state === 'merged' ? 0 : 22)} r={marker.state === 'merged' ? 5 : 4.5} fill={marker.state === 'merged' ? colour('merged') : 'var(--panel)'} stroke={marker.state === 'merged' ? 'var(--panel)' : colour(marker.state)} strokeWidth={2} className="transition-[r] duration-150 hover:[r:6.5px]" />
                    </g>
                ))}
            </svg>
            {tip !== null && (
                <div role="status" className="pointer-events-none absolute z-[8] -translate-x-1/2 -translate-y-[calc(100%+10px)] whitespace-nowrap rounded-[7px] bg-body px-2 py-1.5 text-[12px] text-panel shadow-overlay" style={{ left: `${(tip.x / width) * 100}%`, top: `${(tip.y / height) * 100}%` }}>{tip.text}</div>
            )}
            <div className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-[12px] text-muted" data-testid="chart-legend">
                <span className="inline-flex items-center gap-1.5"><Dot tone="brand" />{series.name}</span>
                <span className="inline-flex items-center gap-1.5"><Dot tone="merged" />Pull request merged</span>
                <span className="inline-flex items-center gap-1.5"><span aria-hidden className="size-[9px] rounded-full border-2 border-fail" />Closed unmerged</span>
                <span className="inline-flex items-center gap-1.5"><span aria-hidden className="size-[9px] rounded-full border-2 border-brand" />Open</span>
            </div>
        </div>
    );
}

/** The width of an element in pixels, so a drawing made in those units keeps its text the same size on any screen. */
function useMeasuredWidth(element: HTMLElement | null): number {
    const [width, setWidth] = useState<number>(CHART_SIZE.width);

    useEffect(() => {
        if (element === null) {
            return;
        }

        const observer = new ResizeObserver(([entry]) => {
            const next = Math.round(entry?.contentRect.width ?? 0);

            // Left of the axis labels and right of the "where it started" label need room; below that the chart would fold on itself.
            setWidth(Math.max(next, 240));
        });
        observer.observe(element);

        return () => observer.disconnect();
    }, [element]);

    return width;
}

function NoReadings({ hasRuns }: { hasRuns: boolean }) {
    return (
        <div className="flex flex-wrap items-center gap-4 py-2" data-testid="no-readings">
            <svg viewBox="0 0 160 70" width="160" height="70" aria-hidden="true" className="shrink-0">
                <path d="M4 60h152" stroke="var(--border-strong)" fill="none" />
                <path d="M4 40 C40 40 50 28 80 30 S130 18 156 20" fill="none" stroke="var(--border-strong)" strokeDasharray="3 5" strokeWidth="1.5" />
            </svg>
            <p className="min-w-0 flex-1 basis-56 text-[13px] text-muted">
                <b className="font-semibold text-body">{hasRuns ? 'Nothing recorded yet.' : 'The chart starts after the first run.'}</b>
                <br />
                {hasRuns ? 'A run records a number when its work has one worth tracking. The trend shows from the second reading.' : 'A run records the number it works on, so you see the trend from the second run.'}
            </p>
        </div>
    );
}

function Figures({ value, counts, cost }: Pick<Props, 'value' | 'counts' | 'cost'>) {
    const series = value?.series[0];
    const entrance = useContentEntrance(value === undefined || counts === undefined);
    const summary = series === undefined ? null : summarizeSeries(series.points);
    const merged = value?.markers.filter((marker) => marker.state === 'merged').length ?? 0;
    const total = value?.markers.length ?? 0;
    const fig = (id: string, main: string, text: React.ReactNode) => (
        <div key={id} data-testid={`figure-${id}`} className="min-w-[130px] flex-1 @2xl:flex-none">
            <b className="block text-[20px] font-semibold tracking-[-0.02em] tabular-nums">{main}</b>
            <span className="text-[12.5px] text-muted">{text}</span>
        </div>
    );

    if (value === undefined || counts === undefined) {
        return <div className="flex flex-wrap gap-4 p-4 @2xl:flex-col @2xl:justify-start @2xl:gap-5" aria-hidden="true" data-testid="figures-loading">{[0, 1, 2].map((i) => <div key={i} className="min-w-[130px] flex-1 @2xl:flex-none"><Skeleton className="mb-1.5 h-6 w-20" /><Skeleton className="h-3 w-32" /></div>)}</div>;
    }

    return (
        <div className={cn('flex flex-wrap gap-4 p-4 @2xl:flex-col @2xl:justify-start @2xl:gap-5', entrance)} data-testid="figures">
            {summary !== null && series !== undefined && fig('reading', formatReading(summary.last, series.unit), <>{series.name}, from {formatReading(summary.first, series.unit)} {summary.count > 1 && <span className="font-semibold text-body">{deltaText(summary)}</span>}</>)}
            {total > 0 && fig('prs', `${merged} of ${total}`, 'pull requests merged')}
            {fig('runs', String(counts.runs), `run${counts.runs === 1 ? '' : 's'} in the last ${counts.days} days`)}
            {cost !== undefined && cost !== null && cost.month !== null && fig('cost', formatUsd(cost.month, 0), <>spent this month <span className="text-faint">(you and admins see this)</span></>)}
        </div>
    );
}

function Strip({ runs, selectedRunId, onSelectRun, nextRunAt, isActive, onTry, isTrying, canTry }: { runs: BoardRun[]; selectedRunId: number | null; onSelectRun: (id: number | null) => void; nextRunAt: string | null; isActive: boolean; onTry: () => void; isTrying: boolean; canTry: boolean }) {
    const ordered = stripRuns(runs);
    const present = new Set(ordered.map((run) => runKind(run)));

    return (
        <div className="border-t border-hair px-4 pb-4 pt-3.5" data-testid="run-strip">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h3 className="text-[14px] font-semibold">Runs</h3>
                <span className="text-[12.5px] text-muted">{ordered.length === 0 ? '' : `Click a square to see what that run did`}</span>
            </div>
            {ordered.length === 0 ? (
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-3 rounded-card border border-dashed border-hair-strong px-4 py-4" data-testid="no-runs">
                    <div aria-hidden="true" className="flex gap-1">{Array.from({ length: 8 }, (_, i) => <i key={i} className="block h-8 w-3 rounded-[4px] border border-dashed border-hair-strong" />)}</div>
                    <p className="min-w-0 flex-1 basis-56 text-[13px] text-muted"><b className="font-semibold text-body">No runs yet.</b><br />{isActive && nextRunAt !== null ? `The first one starts ${new Date(nextRunAt).toLocaleString('en-US', { weekday: 'long', hour: 'numeric', minute: '2-digit' })}.` : isActive ? 'It starts when its trigger fires.' : 'It is off. Turn it on, or try it now.'}</p>
                    {canTry && <Button onClick={onTry} pending={isTrying} data-testid="strip-try">Try it now</Button>}
                </div>
            ) : (
                <>
                    <div role="group" aria-label="Runs, oldest on the left" className="mt-2 grid gap-[5px]" style={{ gridTemplateColumns: `repeat(${Math.max(ordered.length, 8)}, minmax(0, 1fr))` }}>
                        {ordered.map((run) => {
                            const kind = runKind(run);
                            const isSelected = run.id === selectedRunId;

                            return (
                                <button key={run.id} type="button" aria-pressed={isSelected} aria-label={`${new Date(run.at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}: ${RUN_KIND_LABELS[kind]}. ${runHeadline(run)}`} title={`${new Date(run.at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}: ${RUN_KIND_LABELS[kind]}`} onClick={() => onSelectRun(isSelected ? null : run.id)} data-testid={`run-cell-${run.id}`} data-kind={kind} className={cn('relative h-[34px] cursor-pointer rounded-[6px] border-0 transition-[transform,box-shadow] duration-150 hover:-translate-y-0.5 hover:shadow-overlay motion-reduce:transition-none', KIND_CELL[kind], isSelected && '-translate-y-0.5 outline-2 outline-offset-2 outline-body')} />
                            );
                        })}
                    </div>
                    <div aria-hidden="true" className="mt-1 grid gap-[5px] text-center text-[11px] text-faint tabular-nums" style={{ gridTemplateColumns: `repeat(${Math.max(ordered.length, 8)}, minmax(0, 1fr))` }}>
                        {stripLabels(ordered).map((label, at) => <span key={ordered[at].id} className="overflow-hidden whitespace-nowrap">{label.day}{label.time !== null && <span className="block">{label.time}</span>}</span>)}
                    </div>
                    <div className="mt-3 flex flex-wrap gap-x-3.5 gap-y-1 text-[12px] text-muted" data-testid="run-legend">
                        {RUN_KIND_ORDER.filter((kind) => kind !== 'running' && kind !== 'waiting' ? true : present.has(kind)).map((kind) => (
                            <span key={kind} className="inline-flex items-center gap-1.5"><i aria-hidden className={cn('block size-[11px] rounded-[3px]', KIND_CELL[kind])} />{RUN_KIND_LABELS[kind]}</span>
                        ))}
                    </div>
                </>
            )}
        </div>
    );
}

