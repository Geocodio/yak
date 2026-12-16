import { Plus, X } from 'lucide-react';
import { useState } from 'react';
import type { ApiEndpoint, ApiEndpointParameter, ApiRow } from '@/types/api-requests';
import { ListParameter } from './ListParameter';

type Props = {
    kind: 'parameter' | 'header';
    rows: ApiRow[];
    onChange: (rows: ApiRow[]) => void;
    /** What the OpenAPI file says about the query parameters; empty for headers and for a path the file does not name. */
    endpoint?: ApiEndpoint | null;
};

/** A row keeps the id it was made with while it is edited, so that its fields keep their focus and their state. */
const rowIds = new WeakMap<ApiRow, string>();

function rowId(row: ApiRow): string {
    let id = rowIds.get(row);

    if (id === undefined) {
        id = crypto.randomUUID();
        rowIds.set(row, id);
    }

    return id;
}

const inputClass = 'min-w-0 rounded-control border border-hair bg-app px-2 py-1 font-mono text-[12.5px] text-body outline-none placeholder:text-faint';

export function ParameterRows({ kind, rows, onChange, endpoint = null }: Props) {
    const [isAdding, setIsAdding] = useState(false);
    const [search, setSearch] = useState('');
    const known = (endpoint?.parameters ?? []).filter((parameter) => parameter.in === (kind === 'header' ? 'header' : 'query'));
    const hintFor = (name: string): ApiEndpointParameter | undefined => known.find((parameter) => parameter.name === name);
    const optional = known.filter((parameter) => !rows.some((row) => row.name === parameter.name) && `${parameter.name} ${parameter.description}`.toLowerCase().includes(search.trim().toLowerCase()));
    const replace = (index: number, change: Partial<ApiRow>) =>
        onChange(
            rows.map((row, at) => {
                if (at !== index) {
                    return row;
                }

                // An optional row that was added empty and off is sent once a value is typed into it.
                const next = { ...row, ...change, ...(row.value === '' && change.value !== undefined && change.value !== '' && change.isOn === undefined ? { isOn: true } : {}) };
                rowIds.set(next, rowId(row));

                return next;
            }),
        );
    const add = (name: string) => {
        onChange([...rows, { name, value: '', isOn: true }]);
        setIsAdding(false);
        setSearch('');
    };
    /** A repeated parameter is one row for each value. Its rows are rewritten together, starting at the first one. */
    const setRepeated = (name: string, values: string[]) => {
        const first = rows.findIndex((row) => row.name === name);
        const kept = rows.filter((row) => row.name !== name);
        kept.splice(first === -1 ? kept.length : first, 0, ...values.map((value): ApiRow => ({ name, value, isOn: true })));
        onChange(kept);
    };
    const label = kind === 'header' ? 'Header' : 'Parameter';

    return (
        <div className="flex flex-col gap-1.5 p-3">
            {rows.map((row, index) => {
                const hint = hintFor(row.name);
                const isRepeatedRow = hint?.isRepeated === true && hint.options.length > 0;

                if (isRepeatedRow && rows.findIndex((candidate) => candidate.name === row.name) !== index) {
                    return null;
                }

                const hasList = hint !== undefined && hint.options.length > 0 && (hint.isList || hint.isRepeated);
                const values = isRepeatedRow ? rows.filter((candidate) => candidate.name === row.name).map((candidate) => candidate.value) : row.value === '' ? [] : row.value.split(',');

                return (
                    <div key={rowId(row)} data-testid="api-param-row" className={`flex items-start gap-2 ${row.isOn ? '' : 'opacity-60'}`}>
                        <label className="mt-1.5 flex shrink-0 items-center justify-center @max-[44rem]:mt-0 @max-[44rem]:size-11">
                            <input type="checkbox" checked={row.isOn} onChange={(event) => replace(index, { isOn: event.target.checked })} aria-label={`Send ${row.name || `this ${kind}`}`} />
                        </label>
                        <input value={row.name} onChange={(event) => replace(index, { name: event.target.value })} aria-label={`${label} name`} spellCheck={false} className={`${inputClass} w-36 shrink-0 @max-[44rem]:w-28`} />
                        {hasList ? (
                            <ListParameter
                                name={row.name}
                                options={hint.options}
                                values={values}
                                isCut={hint.isOptionsCut}
                                onChange={(next) => (isRepeatedRow ? setRepeated(row.name, next) : replace(index, { value: next.join(',') }))}
                            />
                        ) : hint !== undefined && hint.options.length > 0 ? (
                            <select value={row.value} onChange={(event) => replace(index, { value: event.target.value })} aria-label={`${row.name} value`} className={`${inputClass} flex-1`}>
                                <option value="" />
                                {[...new Set([...hint.options, ...(row.value === '' || hint.options.includes(row.value) ? [] : [row.value])])].map((option) => (
                                    <option key={option} value={option}>
                                        {option}
                                    </option>
                                ))}
                            </select>
                        ) : (
                            <input value={row.value} onChange={(event) => replace(index, { value: event.target.value })} aria-label={`${row.name || label} value`} placeholder={hint?.hint || 'Empty'} spellCheck={false} className={`${inputClass} flex-1`} />
                        )}
                        {hint?.isRequired === true && <span className="mt-1.5 shrink-0 text-[11px] text-faint">required</span>}
                        <button type="button" aria-label={`Remove ${row.name || kind}`} onClick={() => onChange(rows.filter((_, at) => at !== index))} className="mt-1 shrink-0 cursor-pointer text-muted hover:text-body">
                            <X size={13} aria-hidden="true" />
                        </button>
                    </div>
                );
            })}
            {rows.length === 0 && <p className="text-[12.5px] text-muted">{kind === 'header' ? 'No headers are sent.' : 'No parameters are sent.'}</p>}
            <div className="flex flex-col gap-1.5">
                <button
                    type="button"
                    aria-expanded={isAdding}
                    onClick={() => setIsAdding((open) => !open)}
                    data-testid={kind === 'header' ? 'api-add-header' : 'api-add-parameter'}
                    className="flex w-fit cursor-pointer items-center gap-1 text-[12.5px] text-accent-text hover:underline"
                >
                    <Plus size={12} aria-hidden="true" />
                    {kind === 'header' ? 'Add header' : 'Add parameter'}
                </button>
                {isAdding && (
                    <div className="flex flex-col gap-1 rounded-chip border border-hair bg-panel p-2">
                        {known.length > 0 && (
                            <input
                                type="search"
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                onKeyDown={(event) => event.key === 'Enter' && event.preventDefault()}
                                aria-label={`Search ${kind === 'header' ? 'headers' : 'parameters'}`}
                                placeholder="Search"
                                className={inputClass}
                            />
                        )}
                        {optional.map((parameter) => (
                            <button key={parameter.name} type="button" onClick={() => add(parameter.name)} className="flex cursor-pointer flex-col items-start rounded-chip px-1.5 py-1 text-left hover:bg-panel-2">
                                <span className="font-mono text-[12.5px] text-body">{parameter.name}</span>
                                {parameter.description !== '' && <span className="text-[12px] text-muted">{parameter.description}</span>}
                            </button>
                        ))}
                        <button type="button" onClick={() => add('')} className="w-fit cursor-pointer rounded-chip px-1.5 py-1 text-[12.5px] text-muted hover:bg-panel-2 hover:text-body">
                            Other name
                        </button>
                        {endpoint?.isCut === true && <p className="px-1.5 text-[12px] text-muted">This endpoint has more parameters than shown.</p>}
                    </div>
                )}
            </div>
        </div>
    );
}
