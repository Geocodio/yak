import { Eye, GitPullRequest, Lightbulb, Zap } from 'lucide-react';
import type { NavItem } from '@/components/Sidebar';
import { SETTINGS_SECTIONS } from '@/components/shell/settingsSections';
import { ideas, observations, reviews } from '@/routes';
import { index as automationsIndex } from '@/routes/automations';

export type RailSection = 'threads' | 'settings';

export const RAIL_SECTIONS: RailSection[] = ['threads', 'settings'];

/** Pages with their own rail entry and no section panel; the phone's drawer lists them above the settings. */
export type RailPage = 'reviews' | 'ideas' | 'automations' | 'observations';

export const RAIL_PAGE_ITEMS: (NavItem & { page: RailPage })[] = [
    { page: 'reviews', label: 'Reviews', icon: GitPullRequest, url: reviews.url() },
    { page: 'ideas', label: 'Ideas', icon: Lightbulb, url: ideas.url() },
    { page: 'automations', label: 'Automations', icon: Zap, url: automationsIndex.url() },
    { page: 'observations', label: 'Observations', icon: Eye, url: observations.url() },
];

/** Paths of Settings that are not the address of a page in its list: the settings home, and old addresses that redirect. */
const SETTINGS_PREFIXES = ['/settings', '/mcp', '/tasks'];

function startsWithPath(url: string, prefix: string): boolean {
    const path = url.split(/[?#]/)[0];

    return path === prefix || path.startsWith(`${prefix}/`);
}

export function railPageForUrl(url: string): RailPage | null {
    return RAIL_PAGE_ITEMS.find((item) => startsWithPath(url, item.url))?.page ?? null;
}

/** The rail section a URL belongs to; anything unrecognised is the thread list. */
export function sectionForUrl(url: string): RailSection {
    const prefixes = [...SETTINGS_PREFIXES, ...RAIL_PAGE_ITEMS.map((item) => item.url), ...SETTINGS_SECTIONS.flatMap((section) => section.items.map((item) => item.href))];

    return prefixes.some((prefix) => startsWithPath(url, prefix)) ? 'settings' : 'threads';
}
