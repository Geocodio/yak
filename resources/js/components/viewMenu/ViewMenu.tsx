import { Menu } from '@base-ui/react/menu';
import { Sheet, cn } from '@geocodio/console-ui';
import { Check, ChevronLeft, ChevronRight, ChevronsUpDown, X } from 'lucide-react';
import { Fragment, useState, type ReactNode } from 'react';
import { submenuAt, type MenuAction, type MenuChoice, type MenuEntry, type MenuSection, type MenuSubmenu } from '@/components/viewMenu/menuSpec';
import { useMediaQuery } from '@/lib/useMediaQuery';

const POPUP = 'ui-floating max-h-[min(560px,var(--available-height))] overflow-y-auto rounded-[12px] border border-hair-strong bg-panel p-1.5 shadow-overlay outline-none';
const LINE = 'flex h-8 w-full cursor-default select-none items-center gap-2 rounded-control px-2.5 text-left text-[13px] text-body outline-none data-[highlighted]:bg-panel-2 max-md:h-11 max-md:text-[14px]';
const SUBMENU_OPEN = 'data-[popup-open]:bg-panel-2';
const TITLE = 'px-2.5 pt-2 pb-1 text-[12px] text-muted';
const TRIGGER = 'flex h-8 shrink-0 items-center gap-1 rounded-control px-2 text-[14.5px] font-semibold tracking-tight text-body hover:bg-panel-2 data-[popup-open]:bg-panel-2 max-md:h-10';

function ChoiceContent({ entry }: { entry: MenuChoice }) {
    return (
        <>
            <span className={cn('min-w-0 flex-1 truncate', entry.isMono && 'font-mono text-[12px]', entry.isPicked && 'font-medium')}>{entry.label}</span>
            {entry.isWorking && <span role="img" aria-label="Threads working now" title="Threads working now" className="size-1.5 shrink-0 rounded-full bg-info" data-testid={entry.testId && `${entry.testId}-working`} />}
            {entry.note !== undefined && <span className="max-w-[60%] truncate text-[12px] text-muted" title={entry.note}>{entry.note}</span>}
            {entry.count !== undefined && <span className="tnum text-[12px] text-muted" data-testid={entry.testId && `${entry.testId}-count`}>{entry.count}</span>}
            <span className="flex size-3.5 shrink-0 text-accent-text">{entry.isPicked && <Check size={14} aria-hidden />}</span>
        </>
    );
}

function SubmenuContent({ entry }: { entry: MenuSubmenu }) {
    return (
        <>
            <span className="shrink-0">{entry.label}</span>
            <span className="min-w-0 flex-1 truncate text-right text-muted">{entry.value}</span>
            <ChevronRight size={13} className="shrink-0 text-faint" aria-hidden />
        </>
    );
}

const actionClass = (entry: MenuAction) => cn(LINE, entry.isDanger && 'text-fail');

/** The sections with a line between them, or side by side as the columns of one choice. */
function Sections({ sections, isColumns = false, separator, children }: { sections: MenuSection[]; isColumns?: boolean; separator: ReactNode; children: (section: MenuSection) => ReactNode }) {
    return isColumns ? (
        <div className={cn('grid gap-x-1.5 max-md:grid-cols-1', sections.length > 1 && 'grid-cols-2')}>{sections.map((section) => <div key={section.key} className="min-w-0">{children(section)}</div>)}</div>
    ) : (
        sections.map((section, index) => (
            <Fragment key={section.key}>
                {index > 0 && separator}
                {children(section)}
            </Fragment>
        ))
    );
}

function MenuEntryLine({ entry, picks }: { entry: MenuEntry; picks?: MenuSection['picks'] }) {
    if (entry.kind === 'submenu') {
        return (
            <Menu.SubmenuRoot>
                <Menu.SubmenuTrigger className={cn(LINE, SUBMENU_OPEN)} data-testid={entry.testId}>
                    <SubmenuContent entry={entry} />
                </Menu.SubmenuTrigger>
                <Menu.Portal>
                    <Menu.Positioner side="right" align="start" sideOffset={8} alignOffset={-7} className="z-50 outline-none">
                        <Menu.Popup className={cn(POPUP, entry.isColumns && entry.sections.length > 1 ? 'w-[320px]' : 'w-[248px]')} data-testid={entry.testId && `${entry.testId}-menu`}>
                            <MenuSections sections={entry.sections} isColumns={entry.isColumns} />
                        </Menu.Popup>
                    </Menu.Positioner>
                </Menu.Portal>
            </Menu.SubmenuRoot>
        );
    }
    if (entry.kind === 'action') {
        return (
            <Menu.Item className={actionClass(entry)} onClick={entry.onSelect} data-testid={entry.testId}>
                {entry.label}
            </Menu.Item>
        );
    }

    return picks === 'one' ? (
        <Menu.RadioItem value={entry.key} closeOnClick={entry.closes ?? false} className={LINE} data-testid={entry.testId}>
            <ChoiceContent entry={entry} />
        </Menu.RadioItem>
    ) : (
        <Menu.CheckboxItem checked={entry.isPicked} onCheckedChange={entry.onSelect} closeOnClick={entry.closes ?? false} className={LINE} data-testid={entry.testId}>
            <ChoiceContent entry={entry} />
        </Menu.CheckboxItem>
    );
}

function MenuSections({ sections, isColumns }: { sections: MenuSection[]; isColumns?: boolean }) {
    return (
        <Sections sections={sections} isColumns={isColumns} separator={<Menu.Separator className="-mx-1.5 my-1.5 h-px bg-hair" />}>
            {(section) => {
                const lines = section.entries.length === 0 ? <p className={TITLE}>Nothing to pick yet.</p> : section.entries.map((entry) => <MenuEntryLine key={entry.key} entry={entry} picks={section.picks} />);
                const choices = section.entries.filter((entry): entry is MenuChoice => entry.kind === 'choice');

                return (
                    <Menu.Group>
                        {section.title !== undefined && <Menu.GroupLabel className={TITLE}>{section.title}</Menu.GroupLabel>}
                        {section.picks === 'one' ? (
                            <Menu.RadioGroup value={choices.find((choice) => choice.isPicked)?.key ?? null} onValueChange={(key) => choices.find((choice) => choice.key === key)?.onSelect()}>
                                {lines}
                            </Menu.RadioGroup>
                        ) : (
                            lines
                        )}
                    </Menu.Group>
                );
            }}
        </Sections>
    );
}

/** The phone has no room beside a menu, so a submenu takes the sheet over and a Back line returns. */
function SheetSections({ sections, isColumns, onOpen, onClose }: { sections: MenuSection[]; isColumns?: boolean; onOpen: (key: string) => void; onClose: () => void }) {
    return (
        <Sections sections={sections} isColumns={isColumns} separator={<div role="separator" className="my-1.5 h-px bg-hair" />}>
            {(section) => (
                <div role={section.picks === 'one' ? 'radiogroup' : 'group'} aria-label={section.title}>
                    {section.title !== undefined && <div className={TITLE}>{section.title}</div>}
                    {section.entries.length === 0 && <p className={TITLE}>Nothing to pick yet.</p>}
                    {section.entries.map((entry) =>
                        entry.kind === 'submenu' ? (
                            <button key={entry.key} type="button" className={LINE} onClick={() => onOpen(entry.key)} data-testid={entry.testId}>
                                <SubmenuContent entry={entry} />
                            </button>
                        ) : (
                            <button
                                key={entry.key}
                                type="button"
                                {...(entry.kind === 'choice' ? { role: section.picks === 'one' ? 'radio' : 'checkbox', 'aria-checked': entry.isPicked } : {})}
                                className={entry.kind === 'action' ? actionClass(entry) : LINE}
                                onClick={() => {
                                    entry.onSelect();
                                    if (entry.kind === 'action' || entry.closes) {
                                        onClose();
                                    }
                                }}
                                data-testid={entry.testId}
                            >
                                {entry.kind === 'choice' ? <ChoiceContent entry={entry} /> : entry.label}
                            </button>
                        ),
                    )}
                </div>
            )}
        </Sections>
    );
}

function ViewSheet({ sections, testId, trigger }: { sections: MenuSection[]; testId: string; trigger: (open: () => void, isOpen: boolean) => ReactNode }) {
    const [isOpen, setIsOpen] = useState(false);
    const [path, setPath] = useState<string[]>([]);
    const submenu = submenuAt(sections, path);

    return (
        <>
            {trigger(() => {
                setPath([]);
                setIsOpen(true);
            }, isOpen)}
            <Sheet open={isOpen} onOpenChange={setIsOpen} side="bottom" title={submenu?.label ?? 'View'} hideTitle className="z-50" data-testid={`${testId}-menu`}>
                <div className="-mx-2 max-h-[70vh] overflow-y-auto pb-2">
                    {submenu !== null && (
                        <button type="button" className={cn(LINE, 'font-semibold')} onClick={() => setPath(path.slice(0, -1))} data-testid="view-menu-back">
                            <ChevronLeft size={16} className="-ml-1 text-muted" aria-hidden />
                            <span className="sr-only">Back from </span>
                            {submenu.label}
                        </button>
                    )}
                    <SheetSections sections={submenu?.sections ?? sections} isColumns={submenu?.isColumns} onOpen={(key) => setPath([...(submenu === null ? [] : path), key])} onClose={() => setIsOpen(false)} />
                </div>
            </Sheet>
        </>
    );
}

/** The filters that are on, in words; one click takes them off. Nothing while none is on. */
export function ShownFilters({ filters, onClear, testId, className }: { filters: string[]; onClear: () => void; testId: string; className?: string }) {
    const summary = filters.join(', ');

    return filters.length === 0 ? null : (
        <button
            type="button"
            title={`Remove filters: ${summary}`}
            onClick={onClear}
            className={cn('flex h-7 min-w-0 items-center gap-1 rounded-control px-1.5 text-[12px] text-muted hover:bg-panel-2 hover:text-body max-md:h-10', className)}
            data-testid={`${testId}-filters`}
        >
            <span className="sr-only">Remove filters: </span>
            <span className="truncate">{summary}</span>
            <X size={12} className="shrink-0" aria-hidden />
        </button>
    );
}

/**
 * The title of a list, which is also its menu: which view it shows, what it leaves out, how it is grouped and sorted,
 * and what each row says. The filters that are on stand beside the title, unless the list shows them itself.
 */
export function ViewMenu({ title, note, sections, filters = [], onClearFilters, testId, className }: { title: string; note?: string; sections: MenuSection[]; filters?: string[]; onClearFilters?: () => void; testId: string; className?: string }) {
    const isPhone = useMediaQuery('(max-width: 767px)');
    // The name keeps its whole width until only the least of the filters is left beside it; a shrinking flex item loses a fraction and cuts it.
    const triggerClass = cn(TRIGGER, filters.length > 0 ? 'max-w-[calc(100%-3.75rem)]' : 'max-w-full');
    const label = (
        <>
            <span className="truncate">{title}</span>
            {note !== undefined && <span className="shrink-0 text-[12px] font-normal tracking-normal text-muted">{note}</span>}
            <ChevronsUpDown size={13} className="shrink-0 text-muted" aria-hidden />
        </>
    );

    return (
        <div className={cn('flex min-w-0 items-center gap-1', className)}>
            {isPhone ? (
                <ViewSheet
                    sections={sections}
                    testId={testId}
                    trigger={(open, isOpen) => (
                        <button type="button" aria-haspopup="dialog" aria-expanded={isOpen} title="Change this view" className={triggerClass} onClick={open} data-testid={testId}>
                            {label}
                        </button>
                    )}
                />
            ) : (
                <Menu.Root>
                    <Menu.Trigger title="Change this view" className={triggerClass} data-testid={testId}>
                        {label}
                    </Menu.Trigger>
                    <Menu.Portal>
                        <Menu.Positioner side="bottom" align="start" sideOffset={4} className="z-50 outline-none">
                            <Menu.Popup className={cn(POPUP, 'w-[288px]')} data-testid={`${testId}-menu`}>
                                <MenuSections sections={sections} />
                            </Menu.Popup>
                        </Menu.Positioner>
                    </Menu.Portal>
                </Menu.Root>
            )}
            {onClearFilters === undefined ? null : <ShownFilters filters={filters} onClear={onClearFilters} testId={testId} />}
        </div>
    );
}
