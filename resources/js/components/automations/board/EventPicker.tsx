import { Checkbox, TextInput, cn } from '@geocodio/console-ui';
import { IconBrandGithub, IconBrandSentry } from '@tabler/icons-react';
import { ChevronRight, MessagesSquare, Search, SquareCheck, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { FILTER_LABELS, filterFieldsFor, keptFilters, parseFilterValues, searchEvents, serviceOf, eventName, type EventService, type FilterField } from './eventGroups.ts';
import { Fold } from '@/components/Fold';

export type EventTrigger = { kinds: string[]; batch: string; filters: Record<string, unknown> };

const SERVICE_ICONS: Record<EventService, (size: number) => ReactNode> = {
    github: (size) => <IconBrandGithub size={size} stroke={1.8} aria-hidden />,
    sentry: (size) => <IconBrandSentry size={size} stroke={1.8} aria-hidden />,
    linear: (size) => <SquareCheck size={size} aria-hidden />,
    yak: (size) => <MessagesSquare size={size} aria-hidden />,
};

/**
 * The events that start a run, by the service they come from: the picked ones as chips, a search over all of them,
 * and the filters every picked event can be narrowed by.
 */
export function EventPicker({ trigger, onChange }: { trigger: EventTrigger; onChange: (next: EventTrigger) => void }) {
    const [query, setQuery] = useState('');
    const [toggled, setToggled] = useState<Record<string, boolean>>({});
    const groups = searchEvents(query);
    const fields = filterFieldsFor(trigger.kinds);
    const setKinds = (kinds: string[]) => onChange({ ...trigger, kinds, filters: keptFilters(trigger.filters, kinds) });

    return (
        <div className="grid gap-2.5" data-testid="event-picker">
            <div className="flex items-baseline justify-between">
                <span className="text-[12.5px] font-semibold">When</span>
                <span className="text-[12px] text-muted">{trigger.kinds.length === 0 ? 'Pick at least one' : `${trigger.kinds.length} picked`}</span>
            </div>
            {trigger.kinds.length > 0 && (
                <div className="flex flex-wrap gap-1.5" data-testid="event-chips">
                    {trigger.kinds.map((kind) => (
                        <span key={kind} className="inline-flex h-6 items-center gap-1.5 rounded-chip bg-brand-soft pl-2 pr-1 text-[12px] font-medium text-brand">
                            {SERVICE_ICONS[serviceOf(kind)](12)}
                            {eventName(kind)}
                            <button type="button" aria-label={`Remove ${eventName(kind)}`} className="grid size-4 place-items-center rounded-[4px] hover:bg-brand/15" onClick={() => setKinds(trigger.kinds.filter((one) => one !== kind))}><X size={11} aria-hidden /></button>
                        </span>
                    ))}
                </div>
            )}
            <div className="relative">
                <Search size={14} className="pointer-events-none absolute left-2.5 top-1/2 -translate-y-1/2 text-faint" aria-hidden />
                <TextInput className="w-full pl-8" type="search" placeholder="Search events" aria-label="Search events" value={query} onChange={(event) => setQuery(event.target.value)} />
            </div>
            <div className="grid gap-2" role="group" aria-label="Events">
                {groups.length === 0 && <p className="text-[12.5px] text-muted">No event matches “{query}”.</p>}
                {groups.map((group) => {
                    const kinds = group.sections.flatMap((section) => section.events.map((event) => event.kind));
                    const picked = kinds.filter((kind) => trigger.kinds.includes(kind)).length;
                    const isOpen = query.trim() !== '' || (toggled[group.service] ?? picked > 0);

                    return (
                        <div key={group.service} className="overflow-hidden rounded-card border border-hair" data-testid={`event-group-${group.service}`}>
                            <button type="button" aria-expanded={isOpen} className="flex w-full items-center gap-2.5 px-2.5 py-2 text-left text-[13px] font-medium hover:bg-panel-2" onClick={() => setToggled({ ...toggled, [group.service]: ! isOpen })}>
                                <span className="grid size-6 shrink-0 place-items-center rounded-[6px] bg-panel-2 text-body">{SERVICE_ICONS[group.service](14)}</span>
                                {group.name}
                                <span className={cn('ml-auto text-[11.5px]', picked > 0 ? 'font-medium text-brand' : 'text-faint')}>{picked > 0 ? `${picked} of ${kinds.length}` : kinds.length}</span>
                                <ChevronRight size={14} className={cn('text-faint transition-transform', isOpen && 'rotate-90')} aria-hidden />
                            </button>
                            <Fold isOpen={isOpen}>
                                <div className="grid gap-2 border-t border-hair px-2.5 py-2">
                                    {group.sections.map((section) => (
                                        <div key={section.name ?? group.service} className="grid gap-1.5">
                                            {section.name !== null && <span className="text-[11.5px] font-medium text-faint">{section.name}</span>}
                                            {section.events.map((event) => (
                                                <Checkbox key={event.kind} label={event.label} checked={trigger.kinds.includes(event.kind)} onCheckedChange={(checked) => setKinds(checked ? [...trigger.kinds, event.kind] : trigger.kinds.filter((one) => one !== event.kind))} />
                                            ))}
                                        </div>
                                    ))}
                                </div>
                            </Fold>
                        </div>
                    );
                })}
            </div>
            {fields.length > 0 && (
                <div className="grid gap-2 rounded-card bg-panel-2 p-2.5" data-testid="event-filters">
                    <span className="text-[12.5px] font-semibold">Only when</span>
                    {fields.map((field) => (
                        <FilterRow key={field} field={field} values={(trigger.filters[field] as string[] | undefined) ?? []} onChange={(values) => {
                            const { [field]: _dropped, ...rest } = keptFilters(trigger.filters, trigger.kinds);

                            onChange({ ...trigger, filters: values.length === 0 ? rest : { ...rest, [field]: values } });
                        }} />
                    ))}
                    <p className="text-[12px] text-muted">Leave a field empty for any. A comma separates two values; it starts when one of them matches.</p>
                </div>
            )}
        </div>
    );
}

/** Keeps what the person types, so a trailing comma stays while the next value is on its way. */
function FilterRow({ field, values, onChange }: { field: FilterField; values: string[]; onChange: (values: string[]) => void }) {
    const [text, setText] = useState(values.join(', '));

    return (
        <label className="grid grid-cols-[4.5rem_1fr] items-center gap-2 text-[12.5px]">
            <span className="text-muted">{FILTER_LABELS[field].label}</span>
            <TextInput placeholder={FILTER_LABELS[field].placeholder} value={text} maxLength={500} onChange={(event) => {
                setText(event.target.value);
                onChange(parseFilterValues(event.target.value));
            }} />
        </label>
    );
}
