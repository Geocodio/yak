import { useMemo } from 'react';
import { EChart, type EChartsOption } from '@/components/analytics/EChart';
import { seriesColor, useChartTheme } from '@/components/analytics/chartTheme';
import { HorizontalBars } from '@/components/analytics/HorizontalBars';
import { asParams, numericValue, tooltipHtml } from '@/components/analytics/tooltip';
import { formatNumber } from '@/lib/format';
import { cellText, formatDate, holdsDays, wallClock, type QueryChart as Chart, type QueryResult } from './queryResult';

function Lines({ result, chart }: { result: QueryResult; chart: Chart }) {
    const { palette } = useChartTheme();

    const option = useMemo<EChartsOption>(() => {
        const isDay = holdsDays(result.rows, chart.dimension);
        const rows = [...result.rows].sort((a, b) => wallClock(a[chart.dimension]) - wallClock(b[chart.dimension]));

        return {
            useUTC: true,
            legend: { show: chart.measures.length > 1 },
            tooltip: {
                trigger: 'axis',
                formatter: (raw: unknown) => {
                    const params = asParams(raw);
                    const [time] = (params[0]?.value ?? []) as number[];

                    return tooltipHtml(time === undefined ? null : formatDate(time, isDay), params.map((param) => ({ color: String(param.color), label: String(param.seriesName), value: formatNumber(numericValue(param)) })));
                },
            },
            // A day names its month too: a tick is not always on the first of a month, where the library names it.
            xAxis: { type: 'time', splitLine: { show: false }, axisLabel: { formatter: { day: '{MMM} {d}' } }, ...(isDay ? { minInterval: 86_400_000 } : {}) },
            yAxis: { type: 'value', axisLabel: { formatter: (value: number) => formatNumber(value) } },
            series: chart.measures.map((measure, index) => ({
                type: 'line' as const,
                name: result.columns[measure].name,
                data: rows.map((row) => [wallClock(row[chart.dimension]), row[measure] as number | null]),
                showSymbol: false,
                symbolSize: 8,
                lineStyle: { width: 2 },
                itemStyle: { color: seriesColor(index + 1, palette) },
            })),
        };
    }, [result, chart, palette]);

    return <EChart option={option} height={200} />;
}

/** The rows of a query as lines or bars. Its own chunk, because only an opened query needs the chart library. */
export default function QueryChart({ result, chart }: { result: QueryResult; chart: Chart }) {
    const dimension = result.columns[chart.dimension];
    const bars = useMemo(() => result.rows.map((row) => ({ label: cellText(row[chart.dimension], dimension.kind, false), value: row[chart.measures[0]] as number })), [result, chart, dimension]);

    return (
        <div role="img" aria-label={`${chart.measures.map((measure) => result.columns[measure].name).join(', ')} by ${dimension.name}`} data-testid="query-chart" data-kind={chart.kind}>
            {chart.kind === 'line' ? <Lines result={result} chart={chart} /> : <HorizontalBars rows={bars} valueLabel={result.columns[chart.measures[0]].name} />}
        </div>
    );
}
