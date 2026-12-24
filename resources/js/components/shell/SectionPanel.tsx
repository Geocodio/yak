import { Link, usePage } from '@inertiajs/react';
import { PanelLeftClose } from 'lucide-react';
import { IconButton, cn } from '@geocodio/console-ui';
import { ADMIN_ONLY_URLS, SECTION_COPY, railPageForUrl } from '@/components/shell/sections';
import type { RailSection } from '@/components/shell/sections';
import { isActive } from '@/components/Sidebar';
import { formatCount } from '@/lib/format';
import { deployments, observations, prReviews, repos } from '@/routes';
import type { SharedProps } from '@/types/shared';

type Trailing = { text: string; className: string };

/** Right-aligned live figure per Operations row; hidden when absent or zero. */
function operationsTrailing(panel: SharedProps['operationsPanel']): Record<string, Trailing | undefined> {
    if (!panel) {
        return {};
    }
    const entry = (count: number, text: string, className: string): Trailing | undefined => (count > 0 ? { text, className } : undefined);

    return {
        [repos.url()]: entry(panel.counts.repositories, formatCount(panel.counts.repositories), 'text-muted'),
        [deployments.url()]: entry(panel.deploymentsRunning, `${formatCount(panel.deploymentsRunning)} running`, 'text-ok') ?? entry(panel.counts.deployments, formatCount(panel.counts.deployments), 'text-muted'),
        [prReviews.url()]: entry(panel.prReviewsOpen, `${formatCount(panel.prReviewsOpen)} open`, 'text-muted') ?? entry(panel.counts.prReviews, formatCount(panel.counts.prReviews), 'text-muted'),
        [observations.url()]: entry(panel.observationsNew, `${formatCount(panel.observationsNew)} new`, 'text-warn') ?? entry(panel.counts.observations, formatCount(panel.counts.observations), 'text-muted'),
    };
}

/** The Operations, Insights and Settings drawers: a description line and the section's pages. */
export function SectionPanel({ section, touch = false, onNavigate, onCollapse }: { section: Exclude<RailSection, 'threads'>; touch?: boolean; onNavigate?: () => void; onCollapse?: () => void }) {
    const { url, props } = usePage<SharedProps>();
    const operationsPanel = section === 'operations' ? props.operationsPanel : null;
    const trailing = operationsTrailing(operationsPanel);
    const { title, description, items, groups } = SECTION_COPY[section];
    const isAdmin = props.auth.user?.isAdmin ?? false;
    const navGroups = (groups ?? [{ title: '', items: items ?? [] }]).map((group) => ({
        ...group,
        // The desktop rail has its own entries for Ideas, Automations and Observations; the phone's drawer lists them here.
        items: group.items.filter((item) => (isAdmin || !ADMIN_ONLY_URLS.includes(item.url)) && (touch || railPageForUrl(item.url) === null)),
    }));

    return (
        <div className={cn('flex min-h-0 flex-1 flex-col', !touch && 'overflow-y-auto')} data-testid={`section-panel-${section}`}>
            {/* The phone's drawer names the section in its own tabs. */}
            {touch ? null : (
                <div className="flex h-12 items-center justify-between px-3">
                    <span className="text-[13.5px] font-semibold tracking-tight">{title}</span>
                    {onCollapse ? (
                        <IconButton label="Collapse panel" onClick={onCollapse} data-testid="section-panel-collapse">
                            <PanelLeftClose size={14} />
                        </IconButton>
                    ) : null}
                </div>
            )}
            {description ? <p className="px-3 pb-3 text-[12px] text-muted">{description}</p> : null}
            <nav className="flex flex-col gap-px px-2" aria-label={title}>
                {navGroups.map((group) => (
                    <div key={group.title} className="flex flex-col gap-px">
                        {group.title ? <div className="px-2 pb-1 pt-3 text-[11px] font-medium text-faint">{group.title}</div> : null}
                        {group.items.map((item) => {
                            const active = isActive(url, item.url);
                            const Icon = item.icon;
                            return (
                                <Link
                                    key={item.url}
                                    href={item.url}
                                    onClick={onNavigate}
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        touch ? 'h-11 text-[15px]' : 'h-8 text-[13px]',
                                        'flex items-center gap-2 rounded-control px-2 text-muted hover:bg-panel-2 hover:text-body',
                                        active && 'bg-brand-soft font-medium text-brand hover:bg-brand-soft hover:text-brand',
                                    )}
                                >
                                    <Icon size={touch ? 18 : 15} />
                                    <span className="flex-1">{item.label}</span>
                                    {item.url === prReviews.url() && (operationsPanel?.tuningSuggestions ?? 0) > 0 ? (
                                        <span className="rounded-pill bg-brand px-1.5 text-[11px] font-medium tabular-nums text-accent-ink" data-testid="pr-reviews-suggestions-badge" aria-label={`${operationsPanel?.tuningSuggestions} new review tuning suggestions`}>
                                            {operationsPanel?.tuningSuggestions}
                                        </span>
                                    ) : null}
                                    {trailing[item.url] ? <span className={cn('text-[11.5px] tabular-nums', trailing[item.url]?.className)}>{trailing[item.url]?.text}</span> : null}
                                </Link>
                            );
                        })}
                    </div>
                ))}
            </nav>
        </div>
    );
}
