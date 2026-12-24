import { Link, router, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowRight, Sparkles, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Prose } from '@/components/Prose';
import { WHATS_NEW_DELAY_MS, shouldShowWhatsNew } from '@/lib/whatsNew';
import { useNewVersion } from '@/lib/useNewVersion';
import { changelog } from '@/routes';
import { dismiss } from '@/routes/changelog';
import type { SharedProps } from '@/types/shared';

/** Set once the person closed the card in this page session, so a later visit that still carries the prop does not bring it back. */
let isDismissed = false;

/**
 * Names the newest feature that the person has not seen, beside the rail's sparkle. Only on desktop widths, where the
 * rail shows; the dot in the phone's menu covers the rest. It never takes the focus.
 */
export function WhatsNewCard() {
    const { props, url } = usePage<SharedProps>();
    const { state: newVersionState } = useNewVersion();
    const [hasWaited, setHasWaited] = useState(false);
    const [, setDismissedVersion] = useState(0);
    const popout = props.changelogPopout;
    const isShown = shouldShowWhatsNew({
        hasPopout: popout !== undefined,
        hasWaited,
        isDismissed,
        isChangelogPage: url.split(/[?#]/)[0] === changelog.url(),
        newVersionState,
    });

    useEffect(() => {
        const timer = window.setTimeout(() => setHasWaited(true), WHATS_NEW_DELAY_MS);

        return () => window.clearTimeout(timer);
    }, []);

    function close(): void {
        isDismissed = true;
        setDismissedVersion((version) => version + 1);
        // Async, so a click on a link right after the close does not cancel it.
        router.post(dismiss.url(), {}, { preserveState: true, preserveScroll: true, async: true });
    }

    useEffect(() => {
        if (!isShown) {
            return;
        }

        const onKeyDown = (event: KeyboardEvent): void => {
            if (event.key === 'Escape' && !event.defaultPrevented) {
                close();
            }
        };
        window.addEventListener('keydown', onKeyDown);

        return () => window.removeEventListener('keydown', onKeyDown);
    }, [isShown]);

    if (!isShown || popout === undefined) {
        return null;
    }

    return (
        <div
            role="region"
            aria-label="New in Yak"
            data-testid="whats-new"
            className={cn(
                'fixed bottom-[calc(1rem+env(safe-area-inset-bottom))] left-[calc(64px+env(safe-area-inset-left))] z-50 hidden w-[296px] flex-col gap-2.5 rounded-xl border border-hair bg-panel p-3 text-body shadow-overlay lg:flex',
                'motion-safe:animate-[whats-new-in_360ms_cubic-bezier(.16,1,.3,1)_both] motion-reduce:animate-[new-version-fade_200ms_both]',
            )}
        >
            <div className="flex items-center gap-2">
                <span aria-hidden="true" className="flex size-6 shrink-0 items-center justify-center rounded-md bg-accent-soft text-accent-text">
                    <Sparkles className="size-3.5" />
                </span>
                <span className="flex-1 text-xs font-semibold text-muted">New since your last visit</span>
                <button type="button" aria-label="Close" data-testid="whats-new-close" onClick={close} className="flex size-6 items-center justify-center rounded-md text-muted hover:bg-panel-2 hover:text-body">
                    <X className="size-3.5" />
                </button>
            </div>
            {popout.imageUrl !== null ? <img data-testid="whats-new-image" src={popout.imageUrl} alt="" className="block h-[118px] w-full rounded-lg border border-hair bg-panel-2 object-cover object-top" /> : null}
            <div className="flex flex-col gap-1">
                <span className="text-sm leading-[1.35] font-semibold">{popout.title}</span>
                {popout.lineHtml !== '' ? <Prose html={popout.lineHtml} className="line-clamp-2 text-[13px] leading-normal text-muted" /> : null}
            </div>
            <div className="flex items-center justify-between gap-2 text-xs">
                {popout.link !== null ? (
                    <Link
                        href={popout.link.href}
                        data-testid="whats-new-open"
                        onClick={close}
                        className="inline-flex items-center rounded-control border border-hair-strong px-2.5 py-1 font-semibold text-body hover:bg-panel-2"
                    >
                        Open {popout.link.label}
                    </Link>
                ) : (
                    <span data-testid="whats-new-more" className="text-muted">
                        {popout.moreCount > 0 ? `and ${popout.moreCount} more` : null}
                    </span>
                )}
                <Link
                    href={changelog.url()}
                    data-testid="whats-new-link"
                    onClick={() => {
                        // Opening the changelog moves the baseline itself; a post here would be cancelled by that visit.
                        isDismissed = true;
                    }}
                    className="inline-flex items-center gap-1 font-semibold text-accent-text underline-offset-[3px] hover:underline"
                >
                    {popout.link !== null ? `See all ${popout.moreCount + 1}` : "See what's new"}
                    <ArrowRight aria-hidden="true" className="size-3.5" />
                </Link>
            </div>
        </div>
    );
}
