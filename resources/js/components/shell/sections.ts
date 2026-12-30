import { Eye, GitPullRequest, Lightbulb, Zap } from 'lucide-react';
import type { NavItem } from '@/components/Sidebar';
import { SETTINGS_SECTIONS } from '@/components/shell/settingsSections';
import { ideas, observations, reviews } from '@/routes';
import { index as automationsIndex } from '@/routes/automations';
import { open as openObservations } from '@/routes/observations';

export type RailSection = 'threads' | 'settings';

export const RAIL_SECTIONS: RailSection[] = ['threads', 'settings'];

/** Pages with their own rail entry. Observations keeps the thread list beside it, the others have no section panel. The phone's drawer lists them above the settings. */
export type RailPage = 'reviews' | 'ideas' | 'automations' | 'observations';

export const RAIL_PAGE_ITEMS: (NavItem & { page: RailPage })[] = [
    { page: 'reviews', label: 'Reviews', icon: GitPullRequest, url: reviews.url() },
    { page: 'ideas', label: 'Ideas', icon: Lightbulb, url: ideas.url() },
    { page: 'automations', label: 'Automations', icon: Zap, url: automationsIndex.url() },
    { page: 'observations', label: 'Observations', icon: Eye, url: openObservations.url() },
];

/** Paths of Settings that are not the address of a page in its list: the settings home, and old addresses that redirect. */
const SETTINGS_PREFIXES = ['/settings', '/mcp', '/tasks'];

function startsWithPath(url: string, prefix: string): boolean {
    const path = url.split(/[?#]/)[0];

    return path === prefix || path.startsWith(`${prefix}/`);
}

export function railPageForUrl(url: string): RailPage | null {
    // The timeline, which old links open, is the parent address of the open work.
    if (startsWithPath(url, observations.url())) {
        return 'observations';
    }

    return RAIL_PAGE_ITEMS.find((item) => startsWithPath(url, item.url))?.page ?? null;
}

/** The rail section a URL belongs to; anything unrecognised is the thread list. */
export function sectionForUrl(url: string): RailSection {
    const prefixes = [...SETTINGS_PREFIXES, ...RAIL_PAGE_ITEMS.filter(({ page }) => page !== 'observations').map((item) => item.url), ...SETTINGS_SECTIONS.flatMap((section) => section.items.map((item) => item.href))];

    return prefixes.some((prefix) => startsWithPath(url, prefix)) ? 'settings' : 'threads';
}
