import { Button, cn } from '@geocodio/console-ui';
import { ChartGantt, Table2 } from 'lucide-react';
import type { BoardRow, BoardSpan } from '@/types/redesign';
import { barOf, percentOf, roughDuration, spanMilliseconds, SPAN_WORDS, timeScale, totalsOf, type SpanKind } from './boardTime';

const KINDS: SpanKind[] = ['waiting', 'working', 'checks', 'recording'];
const DAY = 24 * 60 * 60_000;

const clock = (time: number, withDay: boolean): string => new Date(time).toLocaleString([], withDay ? { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' } : { hour: 'numeric', minute: '2-digit' });

function barName(row: BoardRow, span: BoardSpan, now: number, withDay: boolean): string {
    const length = spanMilliseconds(span, now);

    // "CI" keeps its capitals in the middle of a sentence.
    const word = span.kind === 'checks' ? SPAN_WORDS.checks : SPAN_WORDS[span.kind].toLowerCase();

    return `${row.name}: ${word} for ${roughDuration(length)}, from ${clock(Date.parse(span.from), withDay)}${span.to === null ? ', still going' : ` to ${clock(Date.parse(span.to), withDay)}`}`;
}

/** One lane for each sub-thread with the real times; a table says the same in words. */
export function BoardTimeline({ rows, now, isTable, onTableChange, onOpenRow }: { rows: BoardRow[]; now: number; isTable: boolean; onTableChange: (isTable: boolean) => void; onOpenRow: (key: string) => void }) {
    const lanes = rows.filter((row) => row.spans.length > 0);
    const scale = timeScale(lanes, now);

    if (scale === null) {
        return (
            <div className="border-t border-hair px-3.5 py-3 text-[12.5px] text-muted" data-testid="board-timeline">
                Nothing has started yet. The times show here as soon as a sub-thread starts.
            </div>
        );
    }

    const withDay = scale.to - scale.from > DAY;
    const kinds = KINDS.filter((kind) => lanes.some((row) => row.spans.some((span) => span.kind === kind)));

    return (
        <section className="board-open border-t border-hair px-3.5 py-3 @max-[34rem]:px-3" aria-label="Timeline" data-testid="board-timeline">
            <div className="mb-1.5 flex flex-wrap items-center gap-x-3.5 gap-y-1.5 text-[12px] text-muted">
                {!isTable &&
                    kinds.map((kind) => (
                        <span key={kind} className="flex items-center gap-1.5">
                            <i className="board-bar h-[9px] w-3.5 rounded-[3px]" data-kind={kind} aria-hidden />
                            {SPAN_WORDS[kind]}
                        </span>
                    ))}
                <Button variant="tertiary" className="ml-auto h-7 px-2 text-[12.5px] max-sm:h-9" icon={isTable ? <ChartGantt aria-hidden /> : <Table2 aria-hidden />} onClick={() => onTableChange(!isTable)} data-testid="board-timeline-table-toggle">
                    {isTable ? 'Show as chart' : 'Show as table'}
                </Button>
            </div>
            {isTable ? (
                <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="Times of each sub-thread">
                    <table className="w-full min-w-[520px] border-collapse @max-[34rem]:min-w-[400px] text-left text-[12.5px] text-body" data-testid="board-timeline-table">
                        <thead>
                            <tr className="text-[12px] text-muted">
                                <th scope="col" className="py-1.5 pr-3 font-medium">Sub-thread</th>
                                <th scope="col" className="py-1.5 pr-3 font-medium">From</th>
                                <th scope="col" className="py-1.5 pr-3 font-medium">To</th>
                                {kinds.map((kind) => (
                                    <th key={kind} scope="col" className="py-1.5 pr-3 font-medium">{SPAN_WORDS[kind]}</th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {lanes.map((row) => {
                                const totals = totalsOf(row, now);
                                const isOngoing = row.spans.some((span) => span.to === null);

                                return (
                                    <tr key={row.key} className="border-t border-hair">
                                        <th scope="row" className="max-w-[180px] truncate py-1.5 pr-3 font-medium" title={row.name}>{row.name}</th>
                                        <td className="py-1.5 pr-3 whitespace-nowrap tabular-nums">{clock(Math.min(...row.spans.map((span) => Date.parse(span.from))), withDay)}</td>
                                        <td className="py-1.5 pr-3 whitespace-nowrap tabular-nums">{isOngoing ? 'Still going' : clock(Math.max(...row.spans.map((span) => Date.parse(span.to as string))), withDay)}</td>
                                        {kinds.map((kind) => (
                                            <td key={kind} className="py-1.5 pr-3 whitespace-nowrap tabular-nums">{totals[kind] === 0 ? <span className="text-muted">None</span> : roughDuration(totals[kind])}</td>
                                        ))}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            ) : (
                <div className="grid grid-cols-[minmax(0,128px)_minmax(0,1fr)] @max-[34rem]:grid-cols-[minmax(0,88px)_minmax(0,1fr)]" data-testid="board-timeline-chart">
                    {lanes.map((row) => (
                        <div key={row.key} className="contents">
                            <span className="flex h-8 items-center pr-2 text-[12.5px] text-body"><span className="truncate" title={row.name}>{row.name}</span></span>
                            <div className="relative h-8 border-t border-hair">
                                {scale.ticks.map((tick) => (
                                    <i key={tick} aria-hidden className="absolute inset-y-0 w-px bg-[var(--border)]" style={{ left: `${percentOf(scale, tick)}%` }} />
                                ))}
                                {row.spans.map((span, index) => {
                                    const { left, width } = barOf(scale, span, now);
                                    const name = barName(row, span, now, withDay);

                                    return (
                                        <button
                                            key={`${span.kind}:${span.from}:${index}`}
                                            type="button"
                                            onClick={() => onOpenRow(row.key)}
                                            aria-label={`${name}. Show the row.`}
                                            title={name}
                                            className={cn('board-bar absolute top-[7px] h-[18px] min-w-[4px] cursor-pointer rounded-[4px] after:absolute after:-inset-y-[7px] after:inset-x-0', 'hover:outline-[1.5px] hover:outline-accent')}
                                            data-kind={span.kind}
                                            data-ongoing={span.to === null ? '' : undefined}
                                            data-testid="board-timeline-bar"
                                            style={{ left: `min(${left}%, calc(100% - 4px))`, width: `max(4px, calc(${width}% - 2px))` }}
                                        />
                                    );
                                })}
                            </div>
                        </div>
                    ))}
                    <div className="relative col-start-2 h-[18px] border-t border-hair text-[11.5px] text-muted" aria-hidden>
                        {scale.ticks.map((tick) => {
                            const left = percentOf(scale, tick);

                            return (
                                <span key={tick} className={cn('absolute pt-0.5 whitespace-nowrap tabular-nums', left > 92 ? '-translate-x-full' : left > 6 && '-translate-x-1/2')} style={{ left: `${left}%` }}>
                                    {clock(tick, withDay)}
                                </span>
                            );
                        })}
                    </div>
                </div>
            )}
        </section>
    );
}
