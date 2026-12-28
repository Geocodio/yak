import { PageHeader, cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useEffect, type ReactNode } from 'react';
import { SETTINGS_SECTIONS, type SettingsSlug } from '@/components/shell/settingsSections';
import { useEmbed } from '@/embed/useEmbed';

/** The one column of every Settings page. */
export const SETTINGS_COLUMN = 'mx-auto w-full max-w-[1200px] px-4 sm:px-8';

/** The card around a table on a wide screen, where a table wider than the column scrolls inside it. A phone stacks the rows instead. */
export const TABLE_CARD = 'md:overflow-x-auto md:rounded-card md:border md:border-hair md:bg-panel md:shadow-card';

/** The width where fields and short lists stop, so they read well. */
export const FORM_WIDTH = 'max-w-[720px]';

/** Pages of fields and short lists: their content stops at {@link FORM_WIDTH}, from the same left edge as the title. */
const FORM_PAGES: SettingsSlug[] = ['profile', 'look', 'devices', 'notifications', 'ssh-keys', 'agents-md', 'limits', 'pr-review', 'automations'];

function pageOf(slug: SettingsSlug) {
    const section = SETTINGS_SECTIONS.find(({ items }) => items.some((item) => item.slug === slug));

    return { group: section?.title ?? '', label: section?.items.find((item) => item.slug === slug)?.label ?? '', description: section?.items.find((item) => item.slug === slug)?.description };
}

/** The breadcrumbs of a page in the Settings list. A page below it leaves out the group, so its own name has room. */
export function settingsCrumbs(slug: SettingsSlug, ...below: string[]): string[] {
    const { group, label } = pageOf(slug);

    return below.length === 0 ? ['Settings', group, label] : ['Settings', label, ...below];
}

/** What a person does to use the page. */
const TAKES_OVER = ['wheel', 'touchmove', 'pointerdown', 'keydown'];

/**
 * Scrolls to the section that the address names when it renders after the page, such as one that waits for a deferred
 * prop. Inertia scrolls to a section that is there from the start. It stops when the person starts to use the page.
 */
function useLateSectionScroll(): void {
    // Renders again on every visit. Its own `url` has no fragment when the page is opened directly, so the browser's address counts.
    usePage();
    const { pathname, hash } = window.location;

    useEffect(() => {
        const id = decodeURIComponent(hash.slice(1));

        if (id === '' || document.getElementById(id) !== null) {
            return;
        }

        const observer = new MutationObserver(() => {
            const section = document.getElementById(id);

            if (section !== null) {
                stop();
                section.scrollIntoView();
            }
        });
        const stop = () => {
            observer.disconnect();
            TAKES_OVER.forEach((type) => window.removeEventListener(type, stop));
        };
        TAKES_OVER.forEach((type) => window.addEventListener(type, stop, { passive: true }));
        observer.observe(document.body, { childList: true, subtree: true });

        return stop;
    }, [pathname, hash]);
}

/**
 * The frame of a page in the Settings list: breadcrumbs, then one scrolling column with the title, what the page is for,
 * and its buttons and filters. The phone's web view draws its own header, so there the page is the column alone.
 */
export function SettingsLayout({ slug, action, children }: { slug: SettingsSlug; action?: ReactNode; children: ReactNode }) {
    const isEmbed = useEmbed() !== null;
    const { label, description } = pageOf(slug);
    useLateSectionScroll();

    return (
        <>
            {!isEmbed && <PageHeader crumbs={settingsCrumbs(slug)} />}
            {/* The key starts each page at its top. The keyboard must reach the column to scroll it. */}
            <div key={slug} className="min-h-0 flex-1 overflow-auto outline-none" tabIndex={0} role="region" aria-label={label} data-testid="settings-scroll">
                <div className={cn(SETTINGS_COLUMN, isEmbed ? 'py-3' : 'pb-12 pt-6')} data-testid="settings-column">
                    {!isEmbed && (
                        <div className="mb-6 flex flex-wrap items-start justify-between gap-x-6 gap-y-3" data-testid="settings-title">
                            <div className="min-w-0 max-w-[640px]">
                                <h1 className="text-[18px] font-semibold">{label}</h1>
                                {description ? <p className="text-[13px] text-muted">{description}</p> : null}
                            </div>
                            {action ? <div className="flex min-w-0 max-w-full flex-wrap items-center gap-2">{action}</div> : null}
                        </div>
                    )}
                    {FORM_PAGES.includes(slug) ? <div className={FORM_WIDTH}>{children}</div> : children}
                </div>
            </div>
        </>
    );
}
