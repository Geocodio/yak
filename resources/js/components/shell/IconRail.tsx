import { Link, usePage } from '@inertiajs/react';
import { Menu, cn } from '@geocodio/console-ui';
import { BookOpen, Eye, GitPullRequest, House, Lightbulb, PanelLeftOpen, LayoutList, LogOut, Settings as SettingsIcon, Smartphone, Sparkles, Zap } from 'lucide-react';
import type { ComponentType } from 'react';
import { YakButton } from '@/ask/YakButton';
import type { RailPage, RailSection } from '@/components/shell/sections';
import { isChangelogUnread } from '@/lib/changelogSeen';
import type { ShortcutId } from '@/commandPalette/shortcuts';
import { ShortcutTip } from '@/components/ShortcutTip';
import { YakMarkFace } from '@/components/brand/YakMark';
import { phoneApp } from '@/lib/phoneApp';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { changelog, home, ideas, reviews } from '@/routes';
import { index as automationsIndex } from '@/routes/automations';
import { open as openObservations } from '@/routes/observations';
import { logOut } from '@/threads/outbox/useOutbox';
import type { SharedProps } from '@/types/shared';
import { useBadgeCount, useUnclaimedErrorCount } from '@/components/shell/useThreadList';

export const SECTION_ICONS: Record<RailSection, { label: string; icon: ComponentType<{ size?: number }> }> = {
    threads: { label: 'Threads', icon: LayoutList },
    settings: { label: 'Settings', icon: SettingsIcon },
};

const railControl = (active: boolean): string => cn(
    'relative flex h-9 w-9 items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body',
    active && 'bg-brand-soft text-brand hover:bg-brand-soft hover:text-brand',
);

function RailButton({ section, tip, shortcut, active, badge, onSelect }: { section: RailSection; tip: string; shortcut: ShortcutId; active: boolean; badge?: number; onSelect: (section: RailSection) => void }) {
    const { label, icon: Icon } = SECTION_ICONS[section];

    return (
        <ShortcutTip label={tip} shortcut={shortcut}>
            <button
                type="button"
                aria-label={label}
                aria-current={active ? 'true' : undefined}
                onClick={() => onSelect(section)}
                data-testid={`rail-${section}`}
                className={railControl(active)}
            >
                <Icon size={18} />
                {badge && badge > 0 ? (
                    <span
                        data-testid="rail-threads-badge"
                        className="tnum absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-pill bg-brand px-1 text-[10px] font-medium text-accent-ink"
                    >
                        {badge}
                    </span>
                ) : null}
            </button>
        </ShortcutTip>
    );
}

/** The small dot says that something new waits on the page. */
function RailLink({ href, label, tip, shortcut, icon: Icon, active, dotLabel, badge = 0, testId }: { href: string; label: string; tip: string; shortcut: ShortcutId; icon: ComponentType<{ size?: number }>; active: boolean; dotLabel?: string; badge?: number; testId: string }) {
    const spoken = badge > 0 ? `${label}, ${badge} waiting` : label;

    return (
        <ShortcutTip label={tip} shortcut={shortcut}>
            <Link href={href} aria-label={dotLabel === undefined ? spoken : `${label}. ${dotLabel}`} aria-current={active ? 'page' : undefined} className={railControl(active)} data-testid={testId}>
                <Icon size={18} />
                {badge > 0 ? (
                    <span className="tnum absolute -right-1 -top-1 flex h-4 min-w-4 items-center justify-center rounded-pill bg-brand px-1 text-[10px] font-medium text-accent-ink" data-testid={`${testId}-badge`}>
                        {badge > 99 ? '99+' : badge}
                    </span>
                ) : null}
                {dotLabel === undefined ? null : <span className="absolute right-1.5 top-1.5 size-2 rounded-full bg-accent ring-2 ring-sidebar" data-testid={`${testId}-dot`} />}
            </Link>
        </ShortcutTip>
    );
}

/** `active` is null on a page that has no section panel, such as Ideas or Automations; `railPage` names that page. */
export function IconRail({ active, railPage = null, isThreadListShown, onSelect, onShowThreads }: { active: RailSection | null; railPage?: RailPage | null; isThreadListShown: boolean; onSelect: (section: RailSection) => void; onShowThreads?: () => void }) {
    const { props, url } = usePage<SharedProps>();
    const badge = useBadgeCount(props);
    const unclaimedErrorCount = useUnclaimedErrorCount(props);
    const user = props.auth.user;
    const app = phoneApp();
    // Below `lg` the yak sits in the bar at the bottom or in the header of a thread.
    const isWide = useMediaQuery('(min-width: 56.25rem)');
    const path = url.split(/[?#]/)[0];
    const isChangelog = path === changelog.url();
    // Home shows the thread list beside it, but the rail marks one place only.
    const isHome = path === home.url();

    return (
        <div className="flex w-[52px] shrink-0 flex-col items-center gap-2 border-r border-hair py-3" data-testid="icon-rail">
            {props.hasAsk ? isWide && <YakButton place="rail" /> : (
                <ShortcutTip label="Go to home" shortcut="goHome">
                    <Link href={home.url()} aria-label="Yak home" className="mb-2 flex h-8 w-8 items-center justify-center" data-testid="app-brand">
                        <YakMarkFace className="size-[22px]" />
                    </Link>
                </ShortcutTip>
            )}
            {onShowThreads ? (
                <ShortcutTip label="Show threads" shortcut="toggleSidebar">
                    <button
                        type="button"
                        aria-label="Show threads"
                        onClick={onShowThreads}
                        data-testid="show-threads"
                        className="flex h-9 w-9 items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body"
                    >
                        <PanelLeftOpen size={18} />
                    </button>
                </ShortcutTip>
            ) : null}
            <RailLink href={home.url()} label="Home" tip="Go to home" shortcut="goHome" icon={House} active={isHome} testId="rail-home" />
            <RailButton section="threads" tip={isThreadListShown ? 'Hide threads' : 'Go to threads'} shortcut={isThreadListShown ? 'toggleSidebar' : 'goThreads'} active={active === 'threads' && !isHome} badge={badge} onSelect={onSelect} />
            <RailLink href={reviews.url()} label="Reviews" tip="Go to reviews" shortcut="goReviews" icon={GitPullRequest} active={railPage === 'reviews'} badge={props.reviewCount} testId="rail-reviews" />
            <RailLink href={ideas.url()} label="Ideas" tip="Go to ideas" shortcut="goIdeas" icon={Lightbulb} active={railPage === 'ideas'} dotLabel={props.hasAwakeIdea === true ? 'One is back today' : undefined} testId="rail-ideas" />
            <RailLink href={automationsIndex.url()} label="Automations" tip="Go to automations" shortcut="goAutomations" icon={Zap} active={railPage === 'automations'} badge={props.automationCount} testId="rail-automations" />
            <RailLink href={openObservations.url()} label="Observations" tip="Go to observations" shortcut="goObservations" icon={Eye} active={railPage === 'observations'} badge={unclaimedErrorCount} testId="rail-observations" />
            <div className="mt-auto flex flex-col items-center gap-2">
                <ShortcutTip label="See what's new" shortcut="goChangelog">
                    <Link href={changelog.url()} aria-label="What's new" aria-current={isChangelog ? 'page' : undefined} className={railControl(isChangelog)} data-testid="rail-changelog">
                        <Sparkles size={18} />
                        {isChangelogUnread(props.changelogUnread) && !isChangelog ? (
                            <span className="absolute right-1.5 top-1.5 size-2 rounded-full bg-accent ring-2 ring-sidebar" data-testid="rail-changelog-dot" />
                        ) : null}
                    </Link>
                </ShortcutTip>
                <RailButton section="settings" tip="Open settings" shortcut="openSettings" active={active === 'settings'} onSelect={onSelect} />
                {user ? (
                    <ShortcutTip label="Your account">
                        <Menu
                            trigger={
                                <span
                                    className="flex h-8 w-8 items-center justify-center rounded-pill bg-panel-2 text-[11px] font-medium"
                                    aria-label={user.name}
                                    data-testid="rail-user"
                                >
                                    {user.initials}
                                </span>
                            }
                            className="h-8 border-0 bg-transparent p-0 shadow-none"
                            items={[
                                {
                                    key: 'help',
                                    label: 'Help & docs',
                                    icon: <BookOpen size={14} />,
                                    onSelect: () => window.open(props.docs.baseUrl, '_blank', 'noopener'),
                                },
                                ...(app === null ? [] : [{ key: 'app-settings', label: 'App settings', icon: <Smartphone size={14} />, onSelect: () => app.post({ type: 'openSettings' }), testId: 'rail-app-settings' }]),
                                // The apps sign in by themselves, so logging out would only sign the person in again.
                                ...(props.isDesktopSession ? [] : [{ key: 'logout', label: 'Log out', icon: <LogOut size={14} />, dividerAbove: true, onSelect: () => void logOut() }]),
                            ]}
                        />
                    </ShortcutTip>
                ) : null}
            </div>
        </div>
    );
}
