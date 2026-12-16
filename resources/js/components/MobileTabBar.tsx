import { Link, usePage } from '@inertiajs/react';
import { TabBar, type TabBarItem, type TabBarLinkProps } from '@geocodio/console-ui';
import { Code2, MessageSquare, Menu as MenuIcon, MessagesSquare, Plus } from 'lucide-react';
import { isThreadsSectionUrl, threadIdOfUrl } from '@/components/shell/threadUrl';
import { isActive, openMobileNav, openNewThread } from '@/components/Sidebar';
import { home, prReviews, repos } from '@/routes';
import type { SharedProps } from '@/types/shared';
import { useBadgeCount } from '@/components/shell/useThreadList';

/**
 * Tab links load their page in the background when the bar mounts and keep
 * it for 30 seconds, then refresh it in the background for another minute,
 * so switching tabs does not wait on the server. The current tab is not
 * prefetched.
 */
function PrefetchingTabLink(props: TabBarLinkProps) {
    return <Link {...props} prefetch={props['aria-current'] === 'page' ? false : ['mount', 'click']} cacheFor={['30s', '1m']} />;
}

/**
 * The floating bar shown below `lg`: the three pages used every day (Threads is home), a
 * More slot that opens the navigation drawer for the rest, and the round
 * New thread button. The slots come from the same `NAV_ITEMS` the sidebar
 * uses, so a renamed page or a moved route changes both at once.
 */
export function MobileTabBar() {
    const { props, url } = usePage<SharedProps>();
    const badge = useBadgeCount(props);

    // A thread page owns the whole phone screen below `sm`; the header's navigation button opens the drawer with the
    // thread list and the sections. Wider screens keep the bar.
    const isThreadPage = threadIdOfUrl(url) !== null;

    const slots = [
        { key: 'tasks', label: 'Threads', icon: <MessagesSquare size={22} />, url: home.url(), activePrefix: true, badge },
        { key: 'reviews', label: 'Reviews', icon: <MessageSquare size={22} />, url: prReviews.url(), activePrefix: false, badge: null },
        { key: 'repos', label: 'Repos', icon: <Code2 size={22} />, url: repos.url(), activePrefix: false, badge: null },
    ];
    const items: TabBarItem[] = slots.map((slot) => ({
        key: slot.url,
        label: slot.label,
        icon: slot.icon,
        href: slot.url,
        active: slot.activePrefix ? isThreadsSectionUrl(url) : isActive(url, slot.url),
        badge: slot.badge,
        testId: `mobile-tab-${slot.key}`,
    }));

    items.push({
        key: 'more',
        label: 'More',
        icon: <MenuIcon size={22} />,
        onSelect: openMobileNav,
        testId: 'mobile-nav-trigger',
    });

    return (
        <TabBar
            className={isThreadPage ? 'max-sm:hidden lg:hidden' : 'lg:hidden'}
            LinkComponent={PrefetchingTabLink}
            items={items}
            action={{ label: 'New thread', icon: <Plus size={24} />, onSelect: () => openNewThread(), testId: 'tab-new-task' }}
            data-testid="mobile-tab-bar"
        />
    );
}
