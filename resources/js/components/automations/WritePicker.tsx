import { Button, Checkbox, cn, TextInput } from '@geocodio/console-ui';
import { Search } from 'lucide-react';
import { useState } from 'react';
import { allowedSummary, shortConnectionName, writeSections, type WriteFilter, type WriteTool } from './writeTools';
import { Fold } from '@/components/Fold';

/** What an automation may change without asking. One summary line; Choose opens a searchable list by connection. Anything not ticked is refused. */
export function WritePicker({ tools, allowed, onChange, disabled = false }: { tools: WriteTool[]; allowed: string[]; onChange: (allowed: string[]) => void; disabled?: boolean }) {
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState<WriteFilter>('all');
    const summary = allowedSummary(tools, allowed);
    const sections = writeSections(tools, allowed, query, filter);
    const connections = [...new Set(tools.map((tool) => tool.connection))];
    const filters: { value: WriteFilter; label: string; count: number | null }[] = [
        { value: 'all', label: 'All', count: null },
        ...connections.map((connection) => ({ value: connection, label: shortConnectionName(connection), count: tools.filter((tool) => tool.connection === connection).length })),
        { value: 'allowed', label: 'Allowed', count: allowed.filter((name) => tools.some((tool) => tool.name === name)).length },
    ];

    return (
        <div className="@container min-w-0 overflow-hidden rounded-lg border border-hair" data-testid="write-picker">
            <div className="flex items-center gap-2.5 bg-panel-2/40 px-2.5 py-1.5">
                <span className="min-w-0 flex-1 text-[13px] text-body wrap-anywhere" data-testid="write-picker-summary">{summary === null ? 'Changes nothing' : `May change things: ${summary}`}</span>
                <Button variant="secondary" aria-expanded={isOpen} disabled={disabled} onClick={() => setIsOpen((open) => !open)} data-testid="write-picker-toggle">
                    {isOpen ? 'Done' : 'Choose'}
                </Button>
            </div>
            <Fold isOpen={isOpen}>
                <div className="border-t border-hair">
                    <div className="flex flex-wrap items-center gap-2 p-2.5">
                        <div className="relative min-w-[200px] flex-1">
                            <TextInput placeholder="Search, e.g. comment" aria-label="Search what it may change" className="w-full pl-8" value={query} onChange={(event) => setQuery(event.target.value)} data-testid="write-picker-search" />
                            <Search size={14} className="pointer-events-none absolute top-1/2 left-2.5 -translate-y-1/2 text-faint" aria-hidden="true" />
                        </div>
                        <div role="group" aria-label="Show" className="flex min-w-0 flex-wrap rounded-control bg-panel-2 p-0.5">
                            {filters.map((option) => (
                                <button
                                    key={option.value}
                                    type="button"
                                    aria-pressed={filter === option.value}
                                    onClick={() => setFilter(option.value)}
                                    className={cn('cursor-pointer rounded-control px-2 py-0.5 text-[12px] text-muted', filter === option.value && 'bg-panel font-medium text-body shadow-card')}
                                    data-testid={`write-picker-filter-${option.value}`}
                                >
                                    {option.label}
                                    {option.count !== null && <span className="tnum ml-1 text-faint">{option.count}</span>}
                                </button>
                            ))}
                        </div>
                    </div>
                    <div className="max-h-[380px] overflow-y-auto px-2.5 pb-2.5">
                        {sections.map((section) => {
                            const isAllShownOn = section.tools.every((tool) => tool.isAllowed);
                            const shownNames = section.tools.map((tool) => tool.name);

                            return (
                                <div key={section.connection} role="group" aria-label={section.connection}>
                                    <div className="sticky top-0 flex items-center gap-2 bg-panel px-1 pt-2.5 pb-1">
                                        <span className="text-[12.5px] font-semibold text-body">{section.connection}</span>
                                        <span className="tnum text-[12px] text-faint">{section.allowedCount} of {section.total} allowed</span>
                                        <button
                                            type="button"
                                            className="ml-auto cursor-pointer text-[12px] text-accent-text hover:underline"
                                            onClick={() => onChange(isAllShownOn ? allowed.filter((name) => !shownNames.includes(name)) : [...new Set([...allowed, ...shownNames])])}
                                            data-testid="write-picker-all"
                                        >
                                            {isAllShownOn ? 'Clear' : query.trim() !== '' ? 'Allow these' : 'Allow all'}
                                        </button>
                                    </div>
                                    <div className="grid gap-x-2 @lg:grid-cols-2">
                                        {section.tools.map((tool) => (
                                            <div key={tool.name} className="flex min-h-[30px] min-w-0 items-center gap-2 rounded-md px-1.5 hover:bg-panel-2/55" data-testid="write-picker-tool">
                                                <Checkbox
                                                    className="min-w-0 text-[13px]"
                                                    label={tool.label}
                                                    checked={tool.isAllowed}
                                                    disabled={disabled}
                                                    onCheckedChange={(isOn) => onChange(isOn ? [...allowed, tool.name] : allowed.filter((name) => name !== tool.name))}
                                                />
                                                {tool.isRemoving && <span className="shrink-0 rounded-full bg-warn-soft px-1.5 text-[11px] text-body">Removes</span>}
                                            </div>
                                        ))}
                                    </div>
                                </div>
                            );
                        })}
                        {sections.length === 0 && <p className="px-1 py-3 text-[13px] text-muted">{filter === 'allowed' && query.trim() === '' ? 'Nothing is allowed yet.' : 'Nothing matches. Try another word.'}</p>}
                    </div>
                    <p className="border-t border-hair px-2.5 py-1.5 text-[12px] text-muted">Anything not ticked is refused. Reading is always allowed.</p>
                </div>
            </Fold>
        </div>
    );
}
