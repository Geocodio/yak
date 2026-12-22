import { cn, Table, Tbody, Td, Th, Thead } from '@geocodio/console-ui';
import hljs from 'highlight.js/lib/core';
import json from 'highlight.js/lib/languages/json';
import sql from 'highlight.js/lib/languages/sql';
import { lazy, Suspense, useMemo, useState } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import { cellText, chartOf, holdsDays, rowCountText, type QueryResult } from './queryResult';
import type { StepQuery } from './types';

hljs.registerLanguage('json', json);
hljs.registerLanguage('sql', sql);

const QueryChart = lazy(() => import('./QueryChart'));

/** The query a step ran, in colour. */
export function QueryText({ query: { language, text } }: { query: StepQuery }) {
    const html = useMemo(() => hljs.highlight(text, { language, ignoreIllegals: true }).value, [language, text]);

    return (
        <pre
            className="m-0 max-h-[190px] overflow-auto px-[11px] py-[9px] font-mono text-[12px] leading-[1.55] wrap-anywhere whitespace-pre-wrap"
            tabIndex={0}
            role="region"
            aria-label="Query"
            data-testid="query-text"
            dangerouslySetInnerHTML={{ __html: html }}
        />
    );
}

function Rows({ result: { columns, rows } }: { result: QueryResult }) {
    const isDay = useMemo(() => columns.map((column, index) => column.kind === 'date' && holdsDays(rows, index)), [columns, rows]);

    return (
        <div className="max-h-[260px] overflow-auto" tabIndex={0} role="region" aria-label="Rows">
            <Table data-testid="query-table">
                <Thead className="sticky top-0 bg-panel">
                    <tr>
                        {columns.map((column, index) => (
                            <Th key={index} className={cn('px-[11px] py-1.5 tracking-normal whitespace-nowrap normal-case', column.kind === 'number' && 'text-right')}>
                                {column.name}
                            </Th>
                        ))}
                    </tr>
                </Thead>
                <Tbody>
                    {rows.map((row, rowIndex) => (
                        <tr key={rowIndex} className="border-t border-hair">
                            {columns.map(({ kind }, index) => {
                                const text = cellText(row[index], kind, isDay[index]);

                                return (
                                    <Td key={index} className={cn('px-[11px] py-1.5 align-top', kind === 'number' && 'tnum text-right', kind !== 'text' && 'whitespace-nowrap', row[index] === null && 'text-muted italic')}>
                                        {kind === 'text' ? (
                                            <div className="line-clamp-3 w-max max-w-60 break-words" title={text}>
                                                {text}
                                            </div>
                                        ) : (
                                            text
                                        )}
                                    </Td>
                                );
                            })}
                        </tr>
                    ))}
                </Tbody>
            </Table>
        </div>
    );
}

/** What a query answered with: a chart first when the rows make one, with a switch to the rows, and the rows otherwise. */
export function QueryRows({ result }: { result: QueryResult }) {
    const chart = useMemo(() => chartOf(result), [result]);
    const [view, setView] = useState<'chart' | 'table'>('chart');

    return (
        <div data-testid="query-result">
            <div className="flex min-h-9 items-center justify-between gap-2 border-t border-hair px-[11px] py-1 text-[12px] text-muted">
                <span className="tnum">{rowCountText(result)}</span>
                {chart && (
                    <Segmented
                        label="Show the result as"
                        value={view}
                        options={[
                            { value: 'chart', label: 'Chart' },
                            { value: 'table', label: 'Table' },
                        ]}
                        onChange={setView}
                    />
                )}
            </div>
            {(chart || result.rows.length > 0) && (
                <div className="border-t border-hair bg-panel">
                    {chart && view === 'chart' ? (
                        <div className="px-[11px] py-2">
                            <Suspense fallback={<div className="h-[200px]" />}>
                                <QueryChart result={result} chart={chart} />
                            </Suspense>
                        </div>
                    ) : (
                        <Rows result={result} />
                    )}
                </div>
            )}
        </div>
    );
}
