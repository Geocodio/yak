import { Link, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { Menu as MenuIcon, MessagesSquare, ScanSearch, SquarePen, type LucideIcon } from 'lucide-react';
import type { MouseEvent } from 'react';
import { YakButton } from '@/ask/YakButton';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { isReviewUrl, isThreadsSectionUrl, threadIdOfUrl } from '@/components/shell/threadUrl';
import { isActive, openMobileNav, openNewThread } from '@/components/Sidebar';
import { useBadgeCount } from '@/components/shell/useThreadList';
import { home, reviews } from '@/routes';
import { index as projects } from '@/routes/projects';
import type { SharedProps } from '@/types/shared';

const SLOT = 'flex h-[52px] w-full cursor-pointer flex-col items-center justify-center gap-[3px] rounded-control text-[11px] leading-none font-medium select-none outline-offset-[-3px] [-webkit-tap-highlight-color:transparent]';

/** A tap on the tab of the open page goes back to its top, as in every phone app. Says whether there was anywhere to go. */
function scrollPageToTop(): boolean {
    const scrolled = [...document.querySelectorAll('[data-testid="app-content"] *')].filter((element) => element.scrollTop > 0);
    const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth';
    scrolled.forEach((element) => element.scrollTo({ top: 0, behavior }));

    return scrolled.length > 0;
}

function SlotContent({ icon: Icon, label, isActive: isCurrent, badge = null, badgeLabel = 'need you', badgeTestId = 'mobile-tab-tasks-badge', dotLabel }: { icon: LucideIcon; label: string; isActive: boolean; badge?: number | null; badgeLabel?: string; badgeTestId?: string; dotLabel?: string }) {
    return (
        <>
            <span className="relative">
                <Icon size={22} strokeWidth={isCurrent ? 2.25 : 1.9} aria-hidden />
                {badge !== null && badge > 0 && (
                    <span className="tnum absolute -top-1.5 left-full -ml-2.5 min-w-[17px] rounded-pill border-2 border-panel bg-accent px-[3px] text-center text-[10px] leading-[13px] font-semibold text-accent-ink" data-testid={badgeTestId}>
                        {badge > 99 ? '99+' : badge}
                        <span className="sr-only"> {badgeLabel}</span>
                    </span>
                )}
                {dotLabel !== undefined && (
                    <span className="absolute -right-1 -top-0.5 size-2 rounded-full bg-brand ring-2 ring-panel" data-testid="mobile-more-dot"><span className="sr-only">{dotLabel}</span></span>
                )}
            </span>
            <span>{label}</span>
        </>
    );
}

/**
 * The bar at the bottom edge of every page below `lg`, except a thread and the review of a pull request, which have the whole screen: its list of threads, a
 * new thread, the reviews, and the drawer with everything else. It has its own room, so it never covers the page.
 */
export function MobileTabBar() {
    const { props, url } = usePage<SharedProps>();
    const badge = useBadgeCount(props);
    const isWide = useMediaQuery('(min-width: 56.25rem)');

    if (threadIdOfUrl(url) !== null || isReviewUrl(url)) {
        return null;
    }

    const isThreads = isThreadsSectionUrl(url);
    const isReviews = isActive(url, reviews.url());
    // The projects stand in the list of threads, so none of the tabs is the way to them.
    const isMore = !isThreads && !isReviews && !isActive(url, projects.url());
    const tone = (isCurrent: boolean) => cn(SLOT, isCurrent ? 'text-accent-text' : 'text-muted');
    const goTo = (isCurrent: boolean) => (event: MouseEvent) => {
        if (isCurrent && scrollPageToTop()) {
            event.preventDefault();
        }
    };
    // The pages load in the background when the bar mounts, so a change of tab does not wait on the server. They are kept for
    // 30 seconds, and for another minute while a fresh copy loads.
    const link = (isCurrent: boolean) => ({ 'aria-current': isCurrent ? ('page' as const) : undefined, onClick: goTo(isCurrent), className: tone(isCurrent), prefetch: isCurrent ? false : ['mount' as const, 'click' as const], cacheFor: ['30s', '1m'] });

    return (
        <nav aria-label="Main" className="ui-tab-bar relative z-10 shrink-0 border-t border-hair bg-panel pb-[env(safe-area-inset-bottom)] lg:hidden" data-testid="mobile-tab-bar">
            <div className={cn('mx-auto grid max-w-[560px] px-1', props.hasAsk ? 'grid-cols-5' : 'grid-cols-4')}>
                <Link href={home.url()} {...link(isThreads)} data-testid="mobile-tab-tasks">
                    <SlotContent icon={MessagesSquare} label="Threads" isActive={isThreads} badge={badge} />
                </Link>
                <button type="button" onClick={() => openNewThread()} className={tone(false)} data-testid="tab-new-task">
                    <SlotContent icon={SquarePen} label="New thread" isActive={false} />
                </button>
                {props.hasAsk && !isWide && <YakButton place="bar" />}
                <Link href={reviews.url()} {...link(isReviews)} data-testid="mobile-tab-reviews">
                    <SlotContent icon={ScanSearch} label="Reviews" isActive={isReviews} badge={props.reviewCount} badgeLabel="to review" badgeTestId="mobile-tab-reviews-badge" />
                </Link>
                <button type="button" onClick={openMobileNav} aria-haspopup="dialog" className={tone(isMore)} data-testid="mobile-nav-trigger">
                    <SlotContent icon={MenuIcon} label="More" isActive={isMore} dotLabel={(props.automationCount ?? 0) > 0 ? 'Automations need you' : undefined} />
                </button>
            </div>
        </nav>
    );
}
