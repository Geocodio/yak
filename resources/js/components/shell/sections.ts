import { Activity, BarChart3, Code2, DollarSign, Eye, Gauge, Heart, Lightbulb, ListChecks, MessageSquare, Rocket, Zap } from 'lucide-react';
import type { NavItem } from '@/components/Sidebar';
import { SETTINGS_SECTIONS } from '@/components/shell/settingsSections';
import { analytics, costs, deployments, health, ideas, observations, prReviews, repos, system, usage } from '@/routes';
import { index as automationsIndex } from '@/routes/automations';
import { log as threadLog } from '@/routes/threads';

export type RailSection = 'threads' | 'operations' | 'insights' | 'settings';

export const RAIL_SECTIONS: RailSection[] = ['threads', 'operations', 'insights', 'settings'];

export const OPERATIONS_ITEMS: NavItem[] = [
    { label: 'Thread log', icon: ListChecks, url: threadLog.url() },
    { label: 'Ideas', icon: Lightbulb, url: ideas.url() },
    { label: 'Repositories', icon: Code2, url: repos.url() },
    { label: 'Deployments', icon: Rocket, url: deployments.url() },
    { label: 'PR reviews', icon: MessageSquare, url: prReviews.url() },
    { label: 'Automations', icon: Zap, url: automationsIndex.url() },
    { label: 'Observations', icon: Eye, url: observations.url() },
];

export const INSIGHTS_ITEMS: NavItem[] = [
    { label: 'Analytics', icon: BarChart3, url: analytics.url() },
    { label: 'Costs', icon: DollarSign, url: costs.url() },
    { label: 'Usage', icon: Gauge, url: usage.url() },
    { label: 'Health', icon: Heart, url: health.url() },
    { label: 'System', icon: Activity, url: system.url() },
];

const SETTINGS_PREFIXES = ['/settings', '/prompts', '/skills', '/mcp', '/channels'];

function startsWithPath(path: string, prefix: string): boolean {
    return path === prefix || path.startsWith(`${prefix}/`);
}

/** Pages with their own rail entry and no section panel; the phone's drawer still lists them under Operations. */
export type RailPage = 'ideas' | 'automations' | 'observations';

export function railPageForUrl(url: string): RailPage | null {
    const path = url.split(/[?#]/)[0];

    if (startsWithPath(path, ideas.url())) {
        return 'ideas';
    }
    if (startsWithPath(path, automationsIndex.url())) {
        return 'automations';
    }
    if (startsWithPath(path, observations.url())) {
        return 'observations';
    }

    return null;
}

/** The rail section a URL belongs to; anything unrecognised is the thread list. */
export function sectionForUrl(url: string): RailSection {
    const path = url.split('?')[0].split('#')[0];

    if (SETTINGS_PREFIXES.some((prefix) => startsWithPath(path, prefix))) {
        return 'settings';
    }
    if (startsWithPath(path, '/tasks') || OPERATIONS_ITEMS.some((item) => startsWithPath(path, item.url))) {
        return 'operations';
    }
    if (INSIGHTS_ITEMS.some((item) => startsWithPath(path, item.url))) {
        return 'insights';
    }

    return 'threads';
}

/** Settings pages only admins can open; the nav hides them for members. */
export const ADMIN_ONLY_URLS = ['/settings/people', '/settings/limits', '/settings/pr-review'];

export const SETTINGS_PANEL_GROUPS: { title: string; items: NavItem[] }[] = SETTINGS_SECTIONS.map((section) => ({
    title: section.title,
    items: section.items.map((item) => ({ label: item.label, icon: () => item.icon, url: item.href })),
}));

type SectionCopy = { title: string; description: string; items?: NavItem[]; groups?: { title: string; items: NavItem[] }[] };

export const SECTION_COPY: Record<Exclude<RailSection, 'threads'>, SectionCopy> = {
    operations: { title: 'Operations', description: 'The repositories, previews and reviews Yak works across.', items: OPERATIONS_ITEMS },
    insights: { title: 'Insights', description: 'How Yak is performing, what it costs, how close it is to its limits and whether it is healthy.', items: INSIGHTS_ITEMS },
    settings: { title: 'Settings', description: '', groups: SETTINGS_PANEL_GROUPS },
};
