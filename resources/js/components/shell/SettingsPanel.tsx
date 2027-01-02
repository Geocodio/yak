import { Link, router, usePage } from '@inertiajs/react';
import { PanelLeftClose, Search } from 'lucide-react';
import { Button, IconButton, TextInput, cn, searchSettingsNav, settingsSearchHitHref, type SettingsNavItem, type SettingsNavRow } from '@geocodio/console-ui';
import { useEffect, useRef, useState, type MouseEvent } from 'react';
import { ShortcutTip } from '@/components/ShortcutTip';
import { RAIL_PAGE_ITEMS, railPageForUrl } from '@/components/shell/sections';
import { settingsSectionsFor, type SettingsSlug } from '@/components/shell/settingsSections';
import { isActive } from '@/components/Sidebar';
import { formatCount } from '@/lib/format';
import type { SharedProps } from '@/types/shared';

type Trailing = { text: string; className: string };

/** Right-aligned live figure of a page; hidden when absent or zero. */
function trailingFigures(panel: SharedProps['operationsPanel']): Partial<Record<SettingsSlug | 'observations', Trailing>> {
    if (!panel) {
        return {};
    }
    const entry = (count: number, text: string, className: string): Trailing | undefined => (count > 0 ? { text, className } : undefined);

    return {
        repositories: entry(panel.counts.repositories, formatCount(panel.counts.repositories), 'text-muted'),
        deployments: entry(panel.deploymentsRunning, `${formatCount(panel.deploymentsRunning)} running`, 'text-ok') ?? entry(panel.counts.deployments, formatCount(panel.counts.deployments), 'text-muted'),
        'pr-reviews': entry(panel.prReviewsOpen, `${formatCount(panel.prReviewsOpen)} open`, 'text-muted') ?? entry(panel.counts.prReviews, formatCount(panel.counts.prReviews), 'text-muted'),
        observations: entry(panel.observationsNew, `${formatCount(panel.observationsNew)} new`, 'text-warn') ?? entry(panel.counts.observations, formatCount(panel.counts.observations), 'text-muted'),
    };
}

function Figure({ trailing }: { trailing?: Trailing }) {
    return trailing ? <span className={cn('text-[11.5px] tabular-nums', trailing.className)}>{trailing.text}</span> : null;
}

const rowClass = (touch: boolean, active: boolean): string =>
    cn(
        touch ? 'h-11 text-[15px] [&>svg]:size-[18px]' : 'h-[30px] text-[13px]',
        'flex shrink-0 items-center gap-2 rounded-control px-2 text-muted hover:bg-panel-2 hover:text-body',
        active && 'bg-brand-soft font-medium text-brand hover:bg-brand-soft hover:text-brand',
    );

/** The list of Settings: a search over the pages and their sections, and the pages in groups. */
export function SettingsPanel({ touch = false, onNavigate, onCollapse }: { touch?: boolean; onNavigate?: () => void; onCollapse?: () => void }) {
    const { url, props } = usePage<SharedProps>();
    const [query, setQuery] = useState('');
    const list = useRef<HTMLElement>(null);
    const search = useRef<HTMLInputElement>(null);
    const trailing = trailingFigures(props.operationsPanel);
    const needsYou = props.automationCount ?? 0;
    const automations: Trailing | undefined = needsYou > 0 ? { text: `${formatCount(needsYou)} ${needsYou === 1 ? 'needs' : 'need'} you`, className: 'text-warn' } : undefined;
    const suggestions = props.operationsPanel?.tuningSuggestions ?? 0;
    const sections = settingsSectionsFor(props.auth.user?.isAdmin ?? false);
    const isSearching = query.trim() !== '';
    const hits = searchSettingsNav(sections, query);
    const path = url.split(/[?#]/)[0];

    useEffect(() => setQuery(''), [url]);

    // The list is longer than a small screen, so the open page can be below its edge. The phone's drawer starts at its top, where Ideas is.
    useEffect(() => {
        if (!touch && !isSearching) {
            list.current?.querySelector('[aria-current="page"]')?.scrollIntoView({ block: 'nearest' });
        }
    }, [touch, path, isSearching]);

    const clear = () => {
        setQuery('');
        search.current?.focus();
    };

    /** The address stays the same when somebody picks the page they are on, so the pick itself ends the search. */
    const leave = () => {
        setQuery('');
        onNavigate?.();
    };

    /** A click that opens a new tab leaves the results in place. */
    const leaveOnClick = (event: MouseEvent) => {
        if (!event.metaKey && !event.ctrlKey && !event.shiftKey) {
            leave();
        }
    };

    const pageLink = (item: SettingsNavItem) => {
        const active = isActive(url, item.href);

        return (
            <Link key={item.slug} href={item.href} onClick={leaveOnClick} aria-current={active ? 'page' : undefined} className={rowClass(touch, active)} data-testid={`settings-nav-${item.slug}`}>
                {item.icon}
                <span className="flex-1">{item.label}</span>
                {item.slug === 'pr-reviews' && suggestions > 0 ? (
                    <span className="rounded-pill bg-brand px-1.5 text-[11px] font-medium tabular-nums text-accent-ink" data-testid="pr-reviews-suggestions-badge" aria-label={`${suggestions} new check tuning suggestions`}>
                        {suggestions}
                    </span>
                ) : null}
                <Figure trailing={trailing[item.slug as SettingsSlug]} />
            </Link>
        );
    };

    const rowLink = (item: SettingsNavItem, row: SettingsNavRow) => (
        <Link
            key={row.id}
            href={`${item.href}#${row.id}`}
            onClick={leaveOnClick}
            className={cn('flex shrink-0 items-center rounded-control text-muted hover:bg-panel-2 hover:text-body', touch ? 'h-11 pl-[34px] text-[14px]' : 'h-7 pl-[31px] text-[12.5px]')}
            data-testid={`settings-search-row-${row.id}`}
        >
            {row.label}
        </Link>
    );

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="section-panel-settings">
            {/* The phone's drawer names the section in its own tabs. */}
            {touch ? null : (
                <div className="flex h-12 shrink-0 items-center justify-between px-3">
                    <span className="text-[13.5px] font-semibold tracking-tight">Settings</span>
                    {onCollapse ? (
                        <ShortcutTip label="Hide settings" shortcut="toggleSidebar" side="bottom">
                            <IconButton label="Collapse panel" onClick={onCollapse} data-testid="section-panel-collapse">
                                <PanelLeftClose size={14} />
                            </IconButton>
                        </ShortcutTip>
                    ) : null}
                </div>
            )}
            <div className="relative mx-2 mb-1 shrink-0">
                <Search size={14} className="pointer-events-none absolute left-2.5 top-1/2 z-10 -translate-y-1/2 text-faint" aria-hidden="true" />
                <TextInput
                    ref={search}
                    type="search"
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && hits[0]) {
                            event.preventDefault();
                            router.visit(settingsSearchHitHref(hits[0]));
                            leave();
                        }
                        // In the phone's drawer the first Escape clears the search, and the next one closes the drawer.
                        if (event.key === 'Escape' && query !== '') {
                            event.preventDefault();
                            event.stopPropagation();
                            setQuery('');
                        }
                    }}
                    placeholder="Search settings"
                    aria-label="Search settings"
                    className={cn('w-full pl-8', touch && 'h-11 text-[16px]')}
                    data-testid="settings-search"
                />
            </div>
            <p role="status" className="sr-only">{isSearching ? `${hits.length} ${hits.length === 1 ? 'page' : 'pages'} found` : ''}</p>
            {/* The "What's new" card floats over the end of the list, so while it shows the list gets room to scroll its last pages above the card. */}
            <nav ref={list} className="flex min-h-0 flex-1 flex-col gap-px overflow-y-auto px-2 pb-3 lg:[body:has([data-testid=whats-new])_&]:pb-80" aria-label="Settings">
                {isSearching ? (
                    hits.length === 0 ? (
                        <div className="flex flex-col items-start gap-2 px-2 py-3 text-[12.5px] text-muted" data-testid="settings-search-empty">
                            <p>
                                <span className="block font-medium text-body">No settings match "{query.trim()}"</span>
                                Try the name of a page, or a word like budget, theme or login.
                            </p>
                            <Button variant="secondary" onClick={clear}>Clear search</Button>
                        </div>
                    ) : (
                        hits.map(({ item, rowHits }) => (
                            <div key={item.slug} className="flex flex-col gap-px">
                                {pageLink(item)}
                                {rowHits.map((row) => rowLink(item, row))}
                            </div>
                        ))
                    )
                ) : (
                    <>
                        {/* The desktop rail has its own entries for these pages. */}
                        {touch && (
                            <div className="mb-1 flex flex-col gap-px border-b border-hair pb-2">
                                {RAIL_PAGE_ITEMS.map(({ page, label, icon: Icon, url: href }) => (
                                    <Link key={page} href={href} onClick={onNavigate} aria-current={railPageForUrl(url) === page ? 'page' : undefined} className={rowClass(true, railPageForUrl(url) === page)}>
                                        <Icon size={18} />
                                        <span className="flex-1">{label}</span>
                                        <Figure trailing={page === 'observations' ? trailing.observations : page === 'automations' ? automations : undefined} />
                                    </Link>
                                ))}
                            </div>
                        )}
                        {sections.map((section) => (
                            <div key={section.title} className="flex flex-col gap-px">
                                <div className="px-2 pb-1 pt-2.5 text-[11px] font-medium text-faint">{section.title}</div>
                                {section.items.map(pageLink)}
                            </div>
                        ))}
                    </>
                )}
            </nav>
        </div>
    );
}
