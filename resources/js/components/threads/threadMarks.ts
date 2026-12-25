import { IconBrandGithub, IconBrandSentry, IconBrandSlack } from '@tabler/icons-react';
import { BookOpen, LaptopMinimal, LayoutDashboard, Layers, Lightbulb, Mail, MonitorPlay, Search, SquareCheck, Terminal, Wrench, Zap, type LucideIcon } from 'lucide-react';
import type { ComponentType } from 'react';
import type { ThreadWorkType } from '@/types/shell';

export type MarkIcon = ComponentType<{ size?: number; strokeWidth?: number; className?: string; 'aria-hidden'?: boolean }>;

/** How the marks are drawn beside small text: a thinner line keeps the Slack mark readable. */
export const SMALL_MARK = { size: 13, strokeWidth: 1.6, 'aria-hidden': true } as const;

/** What a person starts a thread for. The start form, the sidebar and its tooltip share the icons, so one teaches the other. */
export const WORK_TYPES: Record<ThreadWorkType, { label: string; icon: LucideIcon }> = {
    change: { label: 'Change', icon: Wrench },
    research: { label: 'Research', icon: Search },
    idea: { label: 'Idea', icon: Lightbulb },
};

const SOURCE_ICONS: Record<string, MarkIcon> = {
    slack: IconBrandSlack,
    linear: SquareCheck,
    sentry: IconBrandSentry,
    github: IconBrandGithub,
    email: Mail,
    dashboard: LayoutDashboard,
    cli: Terminal,
    teleport: LaptopMinimal,
    stack: Layers,
    repository_research: BookOpen,
    preview_repair: MonitorPlay,
    automation: Zap,
};

/** The icon of where a thread came from; a source without one, such as an API client, gets the terminal. */
export function sourceIcon(key: string): MarkIcon {
    return SOURCE_ICONS[key] ?? Terminal;
}
