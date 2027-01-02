import { Link, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import {
    Activity,
    BarChart3,
    BookOpen,
    ClipboardList,
    Code2,
    DollarSign,
    ExternalLink,
    Gauge,
    GitPullRequest,
    Eye,
    Heart,
    Inbox,
    Lightbulb,
    LogOut,
    MessageSquare,
    Puzzle,
    Rocket,
    Server,
    Settings as SettingsIcon,
    Type,
    Zap,
} from 'lucide-react';
import type { ComponentType } from 'react';
import { analytics, channels, costs, deployments, health, ideas, prReviews, prompts, repos, reviews, skills, system, usage } from '@/routes';
import { index as automationsIndex } from '@/routes/automations';
import { open as openObservations } from '@/routes/observations';
import { index as connectionsIndex } from '@/routes/connections';
import { edit as profileEdit } from '@/routes/profile';
import { log as threadLog } from '@/routes/threads';
import type { ShortcutId } from '@/commandPalette/shortcuts';
import { ShellSidebar } from '@/components/shell/ShellSidebar';
import type { StartMode } from '@/components/threads/start/startDraft';
import { logOut } from '@/threads/outbox/useOutbox';
import type { PickedTicket } from '@/types/linear';
import type { SharedProps } from '@/types/shared';
import type { ProjectRef } from '@/types/projects';
import type { IdeaStart } from '@/types/threads';

export type NavItem = {
    label: string;
    icon: ComponentType<{ size?: number; className?: string }>;
    url: string;
    shortcut?: ShortcutId;
};

export const NAV_ITEMS: NavItem[] = [
    { label: 'Thread log', icon: ClipboardList, url: threadLog.url() },
    { label: 'Reviews', icon: GitPullRequest, url: reviews.url(), shortcut: 'goReviews' },
    { label: 'Ideas', icon: Lightbulb, url: ideas.url(), shortcut: 'goIdeas' },
    { label: 'Observations', icon: Eye, url: openObservations.url(), shortcut: 'goObservations' },
    { label: 'Automations', icon: Zap, url: automationsIndex.url(), shortcut: 'goAutomations' },
    { label: 'Repositories', icon: Code2, url: repos.url() },
    { label: 'Deployments', icon: Rocket, url: deployments.url() },
    { label: "Yak's comments", icon: MessageSquare, url: prReviews.url() },
    { label: 'Prompts', icon: Type, url: prompts.url() },
    { label: 'Costs', icon: DollarSign, url: costs.url() },
    { label: 'Usage', icon: Gauge, url: usage.url() },
    { label: 'Analytics', icon: BarChart3, url: analytics.url() },
    { label: 'Skills', icon: Puzzle, url: skills.url() },
    { label: 'Connections', icon: Server, url: connectionsIndex.url() },
    { label: 'Health', icon: Heart, url: health.url() },
    { label: 'System', icon: Activity, url: system.url() },
];

/**
 * A page of Settings that the command palette offers under "Go to".
 */
export const SECONDARY_NAV_ITEMS: NavItem[] = [{ label: 'Channels', icon: Inbox, url: channels.url() }];

export const SETTINGS_ITEM: NavItem = { label: 'Settings', icon: SettingsIcon, url: profileEdit.url() };

export function openNewThread(options: { prompt?: string; mode?: StartMode; repository?: string; pullRequest?: { repo: string; number: number }; /** The prompt is the text of an idea. */ idea?: IdeaStart; /** The project the thread starts in. */ project?: ProjectRef; /** The Linear ticket the thread starts from. */ ticket?: PickedTicket } = {}): void {
    window.dispatchEvent(new CustomEvent('yak:open-new-thread', { detail: options }));
}

export function openPalette(): void {
    window.dispatchEvent(new CustomEvent('yak:open-palette'));
}

/** Asks the app shell to open the navigation drawer shown below `lg`. */
export function openMobileNav(): void {
    window.dispatchEvent(new CustomEvent('yak:open-nav'));
}

export function isActive(currentUrl: string, itemUrl: string): boolean {
    return currentUrl.split('?')[0].startsWith(itemUrl);
}

/**
 * The nav links, settings, help and signed-in user, shared by the desktop
 * sidebar and the mobile drawer. `touch` loosens the row height for a
 * thumb instead of a pointer; `onNavigate` lets the drawer close itself.
 */
export function SidebarNav({ touch = false, onNavigate }: { touch?: boolean; onNavigate?: () => void }) {
    const { props, url } = usePage<SharedProps>();
    const user = props.auth.user;

    const rowClass = cn(
        'flex items-center gap-2 rounded-control px-2 text-muted hover:bg-panel-2 hover:text-body',
        touch ? 'h-10 text-[14px]' : 'h-7 text-[13px]',
    );
    const activeClass = 'bg-brand-soft font-medium text-brand hover:bg-brand-soft hover:text-brand';
    const iconSize = touch ? 17 : 15;

    return (
        <>
            <nav className="flex flex-col gap-px px-2" aria-label="Main">
                {NAV_ITEMS.map((item) => {
                    const active = isActive(url, item.url);
                    const Icon = item.icon;
                    return (
                        <Link
                            key={item.url}
                            href={item.url}
                            aria-current={active ? 'page' : undefined}
                            onClick={onNavigate}
                            className={cn(rowClass, active && activeClass)}
                        >
                            <Icon size={iconSize} />
                            <span className="flex-1">{item.label}</span>
                            {item.label === 'Thread log' && (props.nav?.activeTaskCount ?? 0) > 0 ? (
                                <span className="tnum text-[11px] text-faint">{props.nav?.activeTaskCount}</span>
                            ) : null}
                        </Link>
                    );
                })}
            </nav>

            <div className="mt-auto flex flex-col gap-px p-2">
                <Link
                    href={SETTINGS_ITEM.url}
                    aria-current={isActive(url, SETTINGS_ITEM.url) ? 'page' : undefined}
                    onClick={onNavigate}
                    className={cn(rowClass, isActive(url, SETTINGS_ITEM.url) && activeClass)}
                >
                    <SettingsIcon size={iconSize} />
                    Settings
                </Link>
                <a href={props.docs.baseUrl} target="_blank" rel="noopener noreferrer" className={rowClass}>
                    <BookOpen size={iconSize} />
                    <span className="flex-1">Help</span>
                    <ExternalLink size={12} className="text-faint" />
                </a>
                {touch && !props.isDesktopSession ? (
                    <button type="button" onClick={() => void logOut()} className={rowClass}>
                        <LogOut size={iconSize} />
                        Log out
                    </button>
                ) : null}
                {user ? (
                    <div className="mt-2 flex items-center gap-2 px-2 py-1.5">
                        <span className="flex h-6 w-6 items-center justify-center rounded-pill bg-panel-2 text-[11px] font-medium">
                            {user.initials}
                        </span>
                        <div className="min-w-0 leading-tight">
                            <div className="truncate text-[12px] font-medium">{user.name}</div>
                            <div className="truncate text-[11px] text-muted">{user.email}</div>
                        </div>
                    </div>
                ) : null}
            </div>
        </>
    );
}

/** The desktop sidebar: icon rail plus thread list or section panel. */
export function Sidebar() {
    return <ShellSidebar />;
}
