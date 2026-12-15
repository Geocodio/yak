import { ChevronDown } from 'lucide-react';
import { useState } from 'react';

type Props = {
    name: string;
    options: string[];
    values: string[];
    isCut: boolean;
    onChange: (values: string[]) => void;
};

/** A parameter that takes several known values: a button that opens a search over the values, each one a checkbox. */
export function ListParameter({ name, options, values, isCut, onChange }: Props) {
    const [isOpen, setIsOpen] = useState(false);
    const [search, setSearch] = useState('');
    const matches = options.filter((option) => option.toLowerCase().includes(search.trim().toLowerCase()));
    const toggle = (option: string) => onChange(values.includes(option) ? values.filter((value) => value !== option) : [...values, option]);

    return (
        <div className="flex min-w-0 flex-1 flex-col gap-1.5">
            <button
                type="button"
                aria-expanded={isOpen}
                onClick={() => setIsOpen((open) => !open)}
                data-testid={`api-list-toggle-${name}`}
                className="flex cursor-pointer items-center justify-between gap-2 rounded-control border border-hair bg-app px-2 py-1 text-left text-[12.5px] text-body"
            >
                <span className="truncate">{values.length === 0 ? `Choose ${name}` : values.join(', ')}</span>
                <ChevronDown size={13} aria-hidden="true" className="shrink-0 text-muted" />
            </button>
            {isOpen && (
                <div role="group" aria-label={`Values of ${name}`} className="flex flex-col gap-1 rounded-chip border border-hair bg-panel p-2">
                    <input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        onKeyDown={(event) => event.key === 'Enter' && event.preventDefault()}
                        aria-label={`Search ${name}`}
                        placeholder={`Search ${options.length} values`}
                        className="rounded-control border border-hair bg-app px-2 py-1 text-[12.5px] text-body outline-none"
                    />
                    <div className="flex max-h-44 flex-col overflow-y-auto" data-testid="api-list-options">
                        {matches.map((option) => (
                            <label key={option} className="flex cursor-pointer items-center gap-2 rounded-chip px-1.5 py-0.5 font-mono text-[12px] text-body hover:bg-panel-2">
                                <input type="checkbox" checked={values.includes(option)} onChange={() => toggle(option)} />
                                {option}
                            </label>
                        ))}
                        {matches.length === 0 && <p className="px-1.5 py-1 text-[12px] text-muted">No value matches.</p>}
                    </div>
                    {isCut && <p className="text-[12px] text-muted">Only the first 5,000 values are listed.</p>}
                </div>
            )}
        </div>
    );
}
