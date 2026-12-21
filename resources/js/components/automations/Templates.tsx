import { cn } from '@geocodio/console-ui';
import { Search } from 'lucide-react';
import { useEffect, useId, useState } from 'react';
import { scrollToId } from './board/parts';
import { HerdYak } from './HerdYak';
import { findTemplates, TEMPLATE_GROUPS, type Template, type TemplateGroup } from './templates';

/** The herd: six yaks, one for each kind of work. A picked yak shows its ideas, and an idea writes its sentence into the box; nothing is sent. */
export function Templates({ onPick }: { onPick: (template: Template) => void }) {
    const [group, setGroup] = useState<TemplateGroup | null>(null);
    const [search, setSearch] = useState('');
    const libraryId = useId();
    const headingId = useId();
    const ideasId = useId();
    const isSearching = search.trim() !== '';
    // A search looks through every yak's ideas, so nobody has to know who keeps the one they want.
    const ideas = isSearching ? findTemplates(search) : group === null ? [] : findTemplates('', group);

    // The ideas open below the yaks, which is often below the bottom of the screen.
    useEffect(() => {
        if (isSearching) {
            // At once: the browser cancels a smooth scroll that starts during a keystroke.
            document.getElementById(libraryId)?.scrollIntoView({ block: 'nearest' });
        } else if (group !== null) {
            scrollToId(libraryId, 'nearest');
        }
    }, [libraryId, isSearching, group]);

    const pickGroup = (key: TemplateGroup) => {
        setSearch('');
        setGroup(group === key && !isSearching ? null : key);
    };

    return (
        <section id={libraryId} aria-labelledby={headingId} className="@container relative mt-6 scroll-my-4 max-lg:scroll-mb-28 overflow-hidden rounded-[20px] border border-hair bg-panel shadow-card" data-testid="automation-library">
            <div className="bg-linear-to-b from-paper to-paper-deep px-3 pt-5 sm:px-5">
                <div className="relative flex flex-col items-center gap-3 text-center">
                    <div>
                        <h2 id={headingId} className="text-[21px] font-semibold tracking-[-0.018em] text-body">Who do you want on the job?</h2>
                        <p className="mt-0.5 text-[13px] text-muted">Pick a yak to see what it can take on. An idea fills in the box above.</p>
                    </div>
                    <label className="relative flex w-full items-center @3xl:absolute @3xl:right-0 @3xl:top-0.5 @3xl:w-44">
                        <Search size={14} aria-hidden="true" className="pointer-events-none absolute left-2.5 text-muted" />
                        <input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Search ideas"
                            aria-label="Search ideas"
                            className="h-9 w-full rounded-[10px] border border-hair-strong bg-panel pl-8 pr-2.5 text-[13px] placeholder:text-muted focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft"
                            data-testid="automation-library-search"
                        />
                    </label>
                </div>
                <div className="mt-2 grid grid-cols-3 @3xl:grid-cols-6" role="group" aria-label="Kinds of work">
                    {TEMPLATE_GROUPS.map((one) => {
                        const isPicked = !isSearching && group === one.key;

                        return (
                            <button
                                key={one.key}
                                type="button"
                                aria-pressed={isPicked}
                                aria-controls={ideasId}
                                onClick={() => pickGroup(one.key)}
                                className={cn(
                                    'group flex cursor-pointer flex-col items-center rounded-t-2xl px-1 pb-3.5 text-center transition-colors duration-150 focus-visible:outline-2 focus-visible:-outline-offset-3 focus-visible:outline-[var(--accent-edge)] motion-reduce:transition-none',
                                    isPicked && 'bg-panel @max-3xl:rounded-b-2xl',
                                )}
                                data-testid="automation-goal"
                            >
                                <HerdYak
                                    kind={one.key}
                                    className={cn(
                                        'h-[112px] w-auto origin-bottom @lg:h-[150px] transition-[scale,opacity] duration-300 ease-out group-hover:scale-105 group-hover:opacity-100 motion-reduce:transition-none',
                                        isPicked ? 'scale-105' : group !== null && !isSearching && 'opacity-65',
                                    )}
                                />
                                <span className="text-[12.5px] font-semibold leading-tight text-body @lg:text-[13.5px]">{one.label}</span>
                            </button>
                        );
                    })}
                </div>
            </div>
            <p className="sr-only" role="status" data-testid="automation-ideas-announcement">
                {isSearching || group !== null ? (ideas.length === 0 ? 'No idea matches' : `${ideas.length} ${ideas.length === 1 ? 'idea' : 'ideas'}`) : ''}
            </p>
            <div id={ideasId}>
                {isSearching && ideas.length === 0 && <p className="px-5 py-4 text-[13.5px] text-body" data-testid="automation-library-empty">No idea matches. Describe what you want in the box above instead.</p>}
                {ideas.length > 0 && (
                    <div key={isSearching ? 'search' : group} className="row-enter grid grid-cols-1 gap-1 p-3 @xl:grid-cols-2 @3xl:grid-cols-3" data-testid="automation-ideas">
                        {ideas.map((template) => (
                            <button
                                key={template.key}
                                type="button"
                                onClick={() => onPick(template)}
                                className="flex cursor-pointer gap-3 rounded-xl p-2.5 text-left transition-colors duration-150 hover:bg-paper focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[var(--accent-edge)] motion-reduce:transition-none"
                                data-testid="automation-idea"
                            >
                                <template.icon size={20} strokeWidth={1.75} className="mt-px shrink-0 text-accent-text" aria-hidden="true" />
                                <span className="min-w-0">
                                    <span className="block text-[14px] font-semibold leading-snug text-body">{template.label}</span>
                                    <span className="block text-[12.5px] leading-snug text-muted">{template.hint}</span>
                                    <span className="mt-1 block text-[12px] text-muted">{template.when}{template.needs !== null && `. Needs ${template.needs}`}</span>
                                </span>
                            </button>
                        ))}
                    </div>
                )}
            </div>
        </section>
    );
}
