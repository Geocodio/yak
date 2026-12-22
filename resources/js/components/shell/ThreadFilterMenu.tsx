import { Popover } from '@base-ui/react/popover';
import { Button, Checkbox, cn } from '@geocodio/console-ui';
import { ListFilter } from 'lucide-react';
import type { ThreadListFacets } from '@/types/shell';

type Option = { key: string; label: string; count: number; isWorking?: boolean; isMono?: boolean };

/** The readable part of a picked key that no row carries any more. */
export function filterKeyLabel(key: string): string {
    return key.startsWith('name:') ? key.slice(5) : key === NO_OWNER_KEY ? 'No owner' : key;
}

/** The key of "No owner", which the server lists with the starters. It narrows the list on its own, so it has its own group. */
const NO_OWNER_KEY = 'no_owner';

/** The label for a starter: "You" for the viewer, "Yak (no person)" for Yak, otherwise its name. */
export function starterLabel(key: string, name: string, viewerStarterKey: string | null): string {
    return key === viewerStarterKey ? 'You' : key === 'yak' ? 'Yak (no person)' : name;
}

function withPicked(options: Option[], picked: string[]): Option[] {
    const known = new Set(options.map((option) => option.key));

    return [...options, ...picked.filter((key) => !known.has(key)).map((key) => ({ key, label: filterKeyLabel(key), count: 0 }))];
}

function toggled(picked: string[], key: string): string[] {
    return picked.includes(key) ? picked.filter((item) => item !== key) : [...picked, key];
}

function Group({ title, options, picked, onChange, testIdPrefix }: { title: string; options: Option[]; picked: string[]; onChange: (next: string[]) => void; testIdPrefix: string }) {
    return (
        <div role="group" aria-label={title} className="py-1">
            <div className="px-2 pb-1 text-[11px] font-medium text-muted">{title}</div>
            {options.map((option) => (
                <div
                    key={option.key}
                    className="flex cursor-pointer items-center gap-2 rounded-control px-2 py-1 hover:bg-panel-2"
                    onClick={(event) => {
                        if (!(event.target as Element).closest('label, input, [role="checkbox"]')) {
                            onChange(toggled(picked, option.key));
                        }
                    }}
                >
                    <Checkbox
                        checked={picked.includes(option.key)}
                        onCheckedChange={() => onChange(toggled(picked, option.key))}
                        label={option.label}
                        className={cn('min-w-0 flex-1', option.isMono && 'font-mono text-[12px]')}
                        data-testid={`${testIdPrefix}-${option.key}`}
                    />
                    {option.isWorking ? (
                        <span role="img" aria-label="Threads working now" title="Threads working now" className="size-1.5 shrink-0 rounded-full bg-info" data-testid={`${testIdPrefix}-${option.key}-working`} />
                    ) : null}
                    <span className="text-[12px] tabular-nums text-muted" data-testid={`${testIdPrefix}-${option.key}-count`}>{option.count}</span>
                </div>
            ))}
        </div>
    );
}

export function ThreadFilterMenu({
    facets,
    sources,
    starters,
    repos,
    onSourcesChange,
    onStartersChange,
    onReposChange,
    viewerStarterKey,
    className,
}: {
    facets: ThreadListFacets | null;
    sources: string[];
    starters: string[];
    repos: string[];
    onSourcesChange: (next: string[]) => void;
    onStartersChange: (next: string[]) => void;
    onReposChange: (next: string[]) => void;
    viewerStarterKey: string | null;
    className?: string;
}) {
    const repoOptions = withPicked(
        (facets?.repos ?? []).map((repo) => ({ key: repo.key, label: repo.key, count: repo.count, isWorking: repo.workingCount > 0 })),
        repos,
    ).map((option) => ({ ...option, isMono: true }));
    const sourceOptions = withPicked(facets?.sources ?? [], sources);
    const starterOptions = withPicked(
        (facets?.starters ?? []).map((starter) => ({ key: starter.key, label: starter.name, count: starter.count })),
        starters,
    ).map((option) => ({ ...option, label: starterLabel(option.key, option.label, viewerStarterKey) }));
    const ownerOptions = starterOptions.filter((option) => option.key === NO_OWNER_KEY);
    const pickedCount = sources.length + starters.length + repos.length;

    return (
        <Popover.Root>
            <Popover.Trigger
                render={<Button variant="secondary" icon={<ListFilter size={13} />} className={cn('shrink-0 px-2', className)} data-testid="thread-filter-menu-button" />}
            >
                <span className="sr-only">Filter</span>
                {pickedCount > 0 ? <span className="ml-1 rounded-pill bg-panel-2 px-1.5 text-[11px] tabular-nums">{pickedCount}</span> : null}
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner align="end" sideOffset={4} className="z-50 outline-none">
                    <Popover.Popup className="ui-floating max-h-[70vh] w-[260px] max-w-[calc(100vw-24px)] overflow-y-auto rounded-card border border-hair bg-panel p-1 shadow-overlay outline-none" data-testid="thread-filter-menu">
                        {repoOptions.length > 0 ? <Group title="Repository" options={repoOptions} picked={repos} onChange={onReposChange} testIdPrefix="thread-filter-repo" /> : null}
                        <Group title="Source" options={sourceOptions} picked={sources} onChange={onSourcesChange} testIdPrefix="thread-filter-source" />
                        <Group title="Started by" options={starterOptions.filter((option) => option.key !== NO_OWNER_KEY)} picked={starters} onChange={onStartersChange} testIdPrefix="thread-filter-starter" />
                        {ownerOptions.length > 0 ? <Group title="Owner" options={ownerOptions} picked={starters} onChange={onStartersChange} testIdPrefix="thread-filter-owner" /> : null}
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}
