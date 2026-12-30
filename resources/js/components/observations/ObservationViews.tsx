import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { observations } from '@/routes';
import { open } from '@/routes/observations';

const VIEWS = [
    { key: 'open', label: 'Open', href: open.url() },
    { key: 'timeline', label: 'Timeline', href: observations.url() },
] as const;

/** The two views of Observations: the threads that came out of it, and the log of what Yak noticed. */
export function ObservationViews({ current }: { current: (typeof VIEWS)[number]['key'] }) {
    return (
        <nav aria-label="Views of Observations" className="inline-flex rounded-control bg-panel-2 p-0.5" data-testid="observation-views">
            {VIEWS.map(({ key, label, href }) => (
                <Link
                    key={key}
                    href={href}
                    aria-current={key === current ? 'page' : undefined}
                    className={cn('inline-flex min-h-8 items-center rounded-[6px] px-3 text-[12.5px] max-md:min-h-10', key === current ? 'bg-panel font-medium text-body shadow-card' : 'text-muted hover:text-body')}
                >
                    {label}
                </Link>
            ))}
        </nav>
    );
}
