import { router } from '@inertiajs/react';
import { PageHeader, cn } from '@geocodio/console-ui';
import { TelemetryToolbar, TelemetryUiProvider, useBoot } from '@cboxdk/telemetry-ui';
import '../../../css/telemetry-ui.css';
import { useCallback, useState } from 'react';
import type { ComponentProps, ReactNode } from 'react';
import { useIsDark, useLookRevision } from '@/look/lookStore';

/** Where the section lives; the package's own paths sit under it unchanged. */
const SECTION_PATH = '/system';

/** The window and scope carried from page to page; filters stay behind. */
const CARRIED_PARAMS = ['period', 'from', 'to', 'service', 'env', 'refresh'];

/** A package path (`/p/queues`, `/traces/<id>`) as a Yak URL. */
export function sectionUrl(pathname: string, search = ''): string {
    return `${SECTION_PATH}${pathname === '/' ? '' : pathname}${search}`;
}

function carriedSearch(): string {
    const current = new URLSearchParams(window.location.search);
    const kept = new URLSearchParams();

    for (const key of CARRIED_PARAMS) {
        const value = current.get(key);
        if (value) {
            kept.set(key, value);
        }
    }

    const search = kept.toString();

    return search === '' ? '' : `?${search}`;
}

/** A link inside the section that keeps the time window. */
export function SectionLink({ to, ...props }: { to: string } & Omit<ComponentProps<'a'>, 'href' | 'onClick'>) {
    return (
        <a
            {...props}
            href={sectionUrl(to)}
            onClick={(event) => {
                if (event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) {
                    return;
                }
                event.preventDefault();
                router.visit(sectionUrl(to, carriedSearch()));
            }}
        />
    );
}

type NavGroup = { group: string; items: { href: string; label: string }[] };

function SectionNav({ pathname, groups }: { pathname: string; groups: NavGroup[] }) {
    const all = [{ group: 'Machines', items: [{ href: '/servers', label: 'Servers' }] }, ...groups];
    const isCurrent = (href: string) => href === pathname || (href === '/servers' && pathname.startsWith('/servers/'));

    return (
        <nav aria-label="System" className="flex flex-col gap-4 max-lg:flex-row max-lg:flex-wrap max-lg:gap-x-6" data-testid="system-nav">
            {all.map((group) => (
                <div key={group.group}>
                    <div className="mb-1 px-2 text-[11px] font-medium text-faint">{group.group}</div>
                    <ul className="flex flex-col">
                        {group.items.map((item) => (
                            <li key={item.href}>
                                <SectionLink
                                    to={item.href}
                                    aria-current={isCurrent(item.href) ? 'page' : undefined}
                                    className={cn(
                                        'block rounded-chip px-2 py-1 text-[12px] text-muted hover:bg-panel-2 hover:text-body',
                                        isCurrent(item.href) && 'bg-accent-soft text-accent-text hover:bg-accent-soft hover:text-accent-text',
                                    )}
                                >
                                    {item.label}
                                </SectionLink>
                            </li>
                        ))}
                    </ul>
                </div>
            ))}
        </nav>
    );
}

/** Every page the package found data for, in its own groups, with Explore after the overview. */
function PackageNav({ pathname }: { pathname: string }) {
    const boot = useBoot();

    const pages = boot.nav.map((group) => ({
        group: group.group,
        items: group.pages.map((page) => ({ href: `/p/${page.slug}`, label: page.label })),
    }));
    const isOverview = (group: { items: { href: string }[] }) => group.items.some((item) => item.href === '/p/dashboard');

    return (
        <SectionNav
            pathname={pathname}
            groups={[
                ...pages.filter(isOverview),
                { group: 'Explore', items: boot.explore.map((entry) => ({ href: `/explore/${entry.signal}`, label: entry.label })) },
                ...pages.filter((group) => !isOverview(group)),
            ]}
        />
    );
}

function Frame({ nav, children }: { nav: ReactNode; children: ReactNode }) {
    return (
        <div className="min-h-0 flex-1 overflow-auto">
            <div className="mx-auto grid max-w-[1400px] gap-6 px-4 py-6 sm:px-8 lg:grid-cols-[180px_minmax(0,1fr)]">
                {nav}
                <div className="min-w-0" data-testid="system-body">
                    {children}
                </div>
            </div>
        </div>
    );
}

/**
 * The System section: the header, the package's toolbar and the section nav around a page. The package's links become
 * Yak URLs under /system, and the window, filters and open drawer live in the address bar so a view survives a reload.
 * With telemetry off the package is not there to ask, so neither its provider nor its pages show.
 */
export function SystemShell({ telemetryBase, pathname, telemetryEnabled = true, children }: {
    telemetryBase: string;
    pathname: string;
    telemetryEnabled?: boolean;
    children: ReactNode;
}) {
    const prefersDark = useIsDark();
    const lookRevision = useLookRevision();
    const [search, setSearch] = useState(() => window.location.search);
    const onSearchChange = useCallback((next: string) => {
        setSearch(next);
        window.history.replaceState(window.history.state, '', `${window.location.pathname}${next}`);
    }, []);

    if (!telemetryEnabled) {
        return (
            <>
                <PageHeader crumbs={['Insights', 'System']} />
                <Frame nav={<SectionNav pathname={pathname} groups={[]} />}>{children}</Frame>
            </>
        );
    }

    return (
        <TelemetryUiProvider
            // The package's charts read their colors once, when they mount.
            key={`${pathname}:${lookRevision}`}
            config={{ base: telemetryBase }}
            className={prefersDark ? 'dark' : undefined}
            pathname={pathname}
            search={search}
            onSearchChange={onSearchChange}
            onNavigate={({ pathname: to, search: next }) => router.visit(sectionUrl(to, next))}
            href={({ pathname: to, search: next }) => sectionUrl(to, next)}
        >
            <PageHeader crumbs={['Insights', 'System']}>
                <div className="ml-4 min-w-0">
                    <TelemetryToolbar />
                </div>
            </PageHeader>

            <Frame nav={<PackageNav pathname={pathname} />}>{children}</Frame>
        </TelemetryUiProvider>
    );
}
