import { useMemo, useRef, useState } from 'react';
import { chartModel, nearestSnap, NARROW_LAYOUT, WIDE_LAYOUT } from '@/pages/UsageLimits/usageLimits';
import type { Threshold, UsageAccount } from '@/types/usageLimits';

/**
 * The weekly line and the 5-hour columns of one account over five weeks, in one SVG that shares the time axis. Geometry
 * comes from `chartModel`, in px of the viewBox; text uses text tokens, never a series colour.
 */
export function UsageChart({ account, threshold, now, isNarrow }: { account: UsageAccount; threshold: Threshold; now: number; isNarrow: boolean }) {
    const model = useMemo(() => chartModel(account, threshold, now, isNarrow ? NARROW_LAYOUT : WIDE_LAYOUT), [account, threshold, now, isNarrow]);
    const svgReference = useRef<SVGSVGElement>(null);
    const [hover, setHover] = useState(-1);

    if (model === null) {
        return null;
    }

    const { layout } = model;
    const snap = hover >= 0 ? (model.snaps[hover] ?? null) : null;
    const point = (event: React.PointerEvent<SVGSVGElement>): void => {
        const box = svgReference.current?.getBoundingClientRect();

        if (box !== undefined && box.width > 0) {
            setHover(nearestSnap(model.snaps, ((event.clientX - box.left) / box.width) * layout.width));
        }
    };
    const columnKey = (isHigh: boolean): string => (isHigh ? model.highColor : model.lowColor);

    return (
        <div className="relative" data-testid="usage-chart">
            <svg ref={svgReference} viewBox={model.viewBox} role="img" aria-label={model.ariaLabel} onPointerMove={point} onPointerDown={point} onPointerLeave={() => setHover(-1)} className="block h-auto w-full touch-pan-y overflow-visible">
                <rect x={model.nowX} y={model.top} width={model.futureWidth} height={model.bottom - model.top} fill="var(--panel-2)" opacity="0.6" />
                {model.grid.map((line, index) => (
                    <g key={index}>
                        <line x1={layout.left} x2={model.rightX} y1={line.y} y2={line.y} stroke="var(--border)" strokeWidth="1" />
                        <text x={layout.left - 7} y={line.textY} fontSize={layout.fontSize} textAnchor="end" fill="var(--text-2)">{line.label}</text>
                    </g>
                ))}
                {model.boundaries.map((x) => <line key={x} x1={x} x2={x} y1={model.top} y2={model.bottom} stroke="var(--border-strong)" strokeWidth="1" />)}
                <line x1={model.nowX} x2={model.nowX} y1={model.top} y2={model.bottom} stroke="var(--text-2)" strokeWidth="1" />
                <text x={layout.left} y={layout.weeklyTop - 16} fontSize="11" fontWeight="600" fill="var(--text)">Weekly limit, % used</text>
                {model.hasFiveHour && <text x={layout.left} y={layout.fiveTop - 16} fontSize="11" fontWeight="600" fill="var(--text)">5-hour windows, peak of each</text>}

                <path d={model.areaPath} fill="var(--info)" fillOpacity="0.1" />
                <line x1={layout.left} x2={model.rightX} y1={model.thresholdWeeklyY} y2={model.thresholdWeeklyY} stroke="var(--text-2)" strokeWidth="1.5" strokeDasharray="6 4" />
                <text x={model.rightX + 6} y={model.thresholdWeeklyY + 3.5} fontSize={layout.fontSize} fill="var(--text-2)">{threshold}%</text>
                <path d={model.linePath} fill="none" stroke="var(--info)" strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
                {model.projection !== null && (
                    <>
                        <path d={model.projection.path} fill="none" stroke="var(--info)" strokeWidth="2" strokeDasharray="4 4" strokeLinecap="round" />
                        <circle cx={model.projection.endX} cy={model.projection.endY} r="3.5" fill="var(--panel)" stroke="var(--info)" strokeWidth="2" />
                    </>
                )}
                {model.peaks.map((peak) => (
                    <g key={peak.x}>
                        <circle cx={peak.x} cy={peak.y} r="4" fill="var(--info)" stroke="var(--panel)" strokeWidth="2" />
                        <text x={peak.x} y={peak.labelY} fontSize="10.5" fontWeight="600" textAnchor="middle" fill="var(--text)">{peak.label}</text>
                    </g>
                ))}

                {model.hasFiveHour && (
                    <>
                        {model.columns.map((column, index) => <rect key={index} x={column.x} y={column.y} width={column.width} height={column.height} rx="1.2" fill={columnKey(column.isHigh)} opacity={column.isLive ? 0.6 : 1} />)}
                        <line x1={layout.left} x2={model.rightX} y1={model.thresholdFiveY} y2={model.thresholdFiveY} stroke="var(--text-2)" strokeWidth="1.5" strokeDasharray="6 4" />
                        <text x={model.rightX + 6} y={model.thresholdFiveY + 3.5} fontSize={layout.fontSize} fill="var(--text-2)">{threshold}%</text>
                    </>
                )}

                {model.labels.map((label) => <text key={`${label.text}${label.x}`} x={label.x} y={layout.axis} fontSize={layout.fontSize} fontWeight={label.bold ? 600 : 400} textAnchor={label.anchor} fill="var(--text-2)">{label.text}</text>)}

                {snap !== null && (
                    <>
                        <line x1={snap.x} x2={snap.x} y1={model.top} y2={model.bottom} stroke="var(--text)" strokeOpacity="0.35" strokeWidth="1" />
                        {snap.column !== null && <rect x={snap.column.x} y={snap.column.y} width={snap.column.width} height={snap.column.height} rx="2" fill="none" stroke="var(--text)" strokeWidth="1.5" />}
                        {snap.weeklyY !== null && <circle cx={snap.weeklyX} cy={snap.weeklyY} r="4.5" fill="var(--info)" stroke="var(--panel)" strokeWidth="2" />}
                    </>
                )}
            </svg>

            {snap !== null && (
                <div className="pointer-events-none absolute top-[34px] z-[2] box-border w-[216px] max-w-[70%] rounded-card border border-hair bg-panel px-[11px] py-[9px] text-[12px] shadow-overlay" style={{ left: `${(snap.x / layout.width) * 100}%`, transform: snap.x > layout.width * 0.7 ? 'translateX(calc(-100% - 14px))' : 'translateX(14px)' }} data-testid="usage-tooltip">
                    <div className="mb-[7px] text-[11.5px] text-muted">{snap.tooltip.when}</div>
                    {snap.tooltip.rows.map((row) => (
                        <div key={row.label} className="mt-1 flex items-center gap-2 first:mt-0">
                            <span aria-hidden="true" className="inline-block h-0.5 w-2.5 rounded-[1px]" style={{ background: row.swatch === 'weekly' ? 'var(--info)' : columnKey(snap.tooltip.columnIsHigh) }} />
                            <span className="min-w-[34px] font-semibold tabular-nums">{row.value}</span>
                            <span className="text-muted">{row.label}</span>
                        </div>
                    ))}
                    {snap.tooltip.limit !== null && (
                        <div className="mt-2 flex gap-[7px] border-t border-hair pt-2 leading-snug">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="var(--fail)" strokeWidth="2.25" strokeLinecap="round" strokeLinejoin="round" aria-hidden="true" className="mt-0.5 shrink-0"><circle cx="12" cy="12" r="10" /><path d="m4.9 4.9 14.2 14.2" /></svg>
                            <span>{snap.tooltip.limit}</span>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
