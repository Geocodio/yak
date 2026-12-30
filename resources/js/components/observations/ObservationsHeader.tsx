import { Link, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { CircleAlert, History } from 'lucide-react';
import type { ReactNode } from 'react';
import { useUnclaimedErrorCount } from '@/components/shell/useThreadList';
import { observations } from '@/routes';
import { open } from '@/routes/observations';
import type { SharedProps } from '@/types/shared';

const VIEWS = [
    { key: 'open', label: 'Open', icon: CircleAlert, href: open.url() },
    { key: 'timeline', label: 'Timeline', icon: History, href: observations.url() },
] as const;

/**
 * The header of Observations: a tab for each of its two views, the threads that came out of it and the log of what Yak
 * noticed, and then the controls of the view. The rail names the page, so the header does not say it again.
 */
export function ObservationsHeader({ current, children }: { current: (typeof VIEWS)[number]['key']; children?: ReactNode }) {
    const unclaimedCount = useUnclaimedErrorCount(usePage<SharedProps>().props);

    return (
        <header className="flex min-h-12 shrink-0 flex-wrap items-center gap-x-4 border-b border-hair bg-app px-4 sm:px-5">
            <h1 className="sr-only">Observations</h1>
            <nav aria-label="Views of Observations" className="-mb-px -ml-3 flex gap-1" data-testid="observation-views">
                {VIEWS.map(({ key, label, icon: Icon, href }) => (
                    <Link
                        key={key}
                        href={href}
                        aria-current={key === current ? 'page' : undefined}
                        className={cn('inline-flex min-h-12 items-center gap-2 border-b-2 px-3 text-[13.5px] focus-visible:-outline-offset-2', key === current ? 'border-brand font-semibold text-body' : 'border-transparent text-muted hover:text-body')}
                    >
                        <Icon size={15} className="shrink-0" aria-hidden />
                        {label}
                        {key === 'open' && unclaimedCount > 0 ? (
                            <span className="tnum rounded-pill bg-brand-soft px-1.5 text-[11.5px]/[18px] font-semibold text-brand" data-testid="observations-unclaimed">
                                {unclaimedCount}<span className="sr-only"> without an owner</span>
                            </span>
                        ) : null}
                    </Link>
                ))}
            </nav>
            {children}
        </header>
    );
}
