import { cn } from '@geocodio/console-ui';
import { CalendarClock, ChevronDown, FlaskConical, Gauge, LibraryBig, RotateCcw, Search, ShieldAlert, type LucideIcon } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { FEATURED, findTemplates, TEMPLATE_GROUPS, TEMPLATES, type Template, type TemplateGroup } from './templates';

const ICONS: Record<string, LucideIcon> = {
    'ci-run-time': Gauge,
    'flaky-tests': FlaskConical,
    'security-advisories': ShieldAlert,
    'weekly-digest': CalendarClock,
    'thread-retro': RotateCcw,
};

const CHIP = cn(
    'inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-control border border-hair bg-panel py-1.5 pl-2.5 pr-3 text-left text-[13px] font-medium text-body max-sm:min-h-10',
    'shadow-[0_1px_0_rgba(26,26,31,0.04),0_1px_2px_rgba(26,26,31,0.06)] transition-[transform,box-shadow,border-color,background-color] duration-150',
    'hover:-translate-y-px hover:border-[var(--accent-edge)] hover:bg-[var(--accent-tint)]',
    'active:translate-y-px active:scale-[0.98] active:bg-[var(--accent-tint-strong)] active:shadow-none',
    'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)]',
    'motion-reduce:transition-none motion-reduce:hover:translate-y-0',
);

/** Five starts for the describe box, and the whole library under them. A click writes the sentence into the box; nothing is sent. */
export function Templates({ onPick, isCentered }: { onPick: (template: Template) => void; isCentered: boolean }) {
    const [isOpen, setIsOpen] = useState(false);
    const libraryId = useId();

    return (
        <div className={cn('mt-3.5', isCentered && 'text-center')} data-testid="automation-templates">
            <div className={cn('mb-2 flex items-center gap-3 px-1', isCentered ? 'justify-center' : 'justify-between')}>
                <p className="text-[12.5px] text-faint">Or start from an idea</p>
                <button
                    type="button"
                    aria-expanded={isOpen}
                    aria-controls={libraryId}
                    onClick={() => setIsOpen((open) => !open)}
                    className="inline-flex cursor-pointer items-center gap-1 rounded-chip text-[12.5px] font-medium text-accent-text hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)]"
                    data-testid="automation-library-toggle"
                >
                    {isOpen ? 'Hide the ideas' : `All ${TEMPLATES.length} ideas`}
                    <ChevronDown size={13} className={cn('transition-transform duration-150 motion-reduce:transition-none', isOpen && 'rotate-180')} aria-hidden="true" />
                </button>
            </div>
            <div className={cn('flex flex-wrap gap-2', isCentered && 'justify-center')} role="group" aria-label="Templates">
                {FEATURED.map((template) => {
                    const Icon = ICONS[template.key] ?? LibraryBig;

                    return (
                        <button key={template.key} type="button" title={template.hint} onClick={() => onPick(template)} className={CHIP} data-testid="automation-template">
                            <Icon size={14} className="shrink-0 text-accent-text" aria-hidden="true" />
                            {template.label}
                        </button>
                    );
                })}
            </div>
            {isOpen && <Library id={libraryId} onPick={onPick} />}
        </div>
    );
}

function Library({ id, onPick }: { id: string; onPick: (template: Template) => void }) {
    const [search, setSearch] = useState('');
    const [group, setGroup] = useState<TemplateGroup | null>(null);
    const found = useMemo(() => findTemplates(search, group), [search, group]);
    const sections = TEMPLATE_GROUPS.map((one) => ({ ...one, ideas: found.filter((template) => template.group === one.key) })).filter((one) => one.ideas.length > 0);
    const tab = (key: TemplateGroup | null, label: string, count: number) => (
        <button
            key={key ?? 'all'}
            type="button"
            aria-pressed={group === key}
            onClick={() => setGroup(key)}
            className="cursor-pointer rounded-chip px-2 py-1 text-[12.5px] font-medium text-muted transition-colors hover:bg-panel-2 hover:text-body aria-pressed:bg-panel-2 aria-pressed:text-body focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-[var(--accent-edge)]"
        >
            {label} <span className="tabular-nums text-faint">{count}</span>
        </button>
    );

    return (
        <section id={id} aria-label="Ideas" className="mt-3 overflow-hidden rounded-card border border-hair bg-panel text-left shadow-card" data-testid="automation-library">
            <div className="flex flex-wrap items-center gap-2.5 border-b border-hair px-3.5 py-2.5">
                <h3 className="flex-1 text-[14px] font-semibold">Ideas</h3>
                <label className="relative flex items-center">
                    <Search size={13} aria-hidden="true" className="pointer-events-none absolute left-2.5 text-faint" />
                    <input
                        type="search"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        placeholder="Search ideas"
                        aria-label="Search ideas"
                        className="h-8 w-56 rounded-control border border-hair-strong bg-panel pl-8 pr-2.5 text-[13px] focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft max-sm:w-full"
                        data-testid="automation-library-search"
                    />
                </label>
            </div>
            <div className="flex flex-wrap gap-1 border-b border-hair px-3 py-2" role="group" aria-label="Groups">
                {tab(null, 'All', TEMPLATES.length)}
                {TEMPLATE_GROUPS.map((one) => tab(one.key, one.label, TEMPLATES.filter((template) => template.group === one.key).length))}
            </div>
            <div className="px-3.5 pb-4">
                {sections.length === 0 && <p className="pt-4 text-[13px] text-muted" data-testid="automation-library-empty">No idea matches. Describe what you want in the box above instead.</p>}
                {sections.map((section) => (
                    <div key={section.key}>
                        <h4 className="mb-2 mt-3.5 text-[12.5px] font-semibold text-muted">{section.label}</h4>
                        <div className="grid grid-cols-[repeat(auto-fill,minmax(230px,1fr))] gap-2">
                            {section.ideas.map((template) => (
                                <button
                                    key={template.key}
                                    type="button"
                                    onClick={() => onPick(template)}
                                    className="flex cursor-pointer flex-col gap-0.5 rounded-control border border-hair bg-panel px-3 py-2.5 text-left transition-colors hover:border-[var(--accent-edge)] hover:bg-[var(--accent-tint)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)]"
                                    data-testid="automation-idea"
                                >
                                    <span className="text-[13px] font-semibold text-body">{template.label}</span>
                                    <span className="text-[12.5px] leading-snug text-muted">{template.hint}</span>
                                    <span className="mt-auto flex flex-wrap gap-1 pt-1.5">
                                        <span className="rounded-chip bg-panel-2 px-1.5 text-[11px] text-muted">{template.when}</span>
                                        {template.needs !== null && <span className="rounded-chip bg-brand-soft px-1.5 text-[11px] text-brand">Needs {template.needs.toLowerCase()}</span>}
                                    </span>
                                </button>
                            ))}
                        </div>
                    </div>
                ))}
                <p className="mt-4 text-[12px] text-faint">An idea is only a starting sentence. Yak reads your repositories and draws the rest, and you change anything before you turn it on.</p>
            </div>
        </section>
    );
}
