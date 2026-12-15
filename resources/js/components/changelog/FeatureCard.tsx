import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowRight } from 'lucide-react';
import type { CSSProperties } from 'react';
import { changelogIcon } from '@/components/changelog/changelogIcon';
import { iconTone, type IconTone } from '@/components/changelog/iconTone';
import { Prose } from '@/components/Prose';
import type { ChangelogEntryData } from '@/types/changelog';

const TONE_CLASSES: Record<IconTone, string> = {
    accent: 'bg-accent-soft text-accent-text',
    info: 'bg-info-soft text-info',
    merged: 'bg-merged-soft text-merged',
    ok: 'bg-ok-soft text-ok',
};

const LIFT = 'motion-safe:transition-[translate,box-shadow] motion-safe:duration-250 motion-safe:ease-[cubic-bezier(0.16,1,0.3,1)] motion-safe:hover:-translate-y-0.5 hover:shadow-[0_18px_40px_-16px_rgb(16_16_20/0.25)]';
const FOCUS = 'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent';
const NUDGE = 'motion-safe:transition-transform motion-safe:duration-250 motion-safe:group-hover:translate-x-[3px]';

const TILE_CLASSES: Record<IconTone, string> = {
    accent: 'bg-accent-soft/50',
    info: 'bg-info-soft/50',
    merged: 'bg-merged-soft/50',
    ok: 'bg-ok-soft/50',
};

const ICON_TEXT: Record<IconTone, string> = {
    accent: 'text-accent-text',
    info: 'text-info',
    merged: 'text-merged',
    ok: 'text-ok',
};

/** One feature: a tinted icon, the title with a New pill when it came out after the last visit, its points and a screenshot that opens full size, or, when the entry has a link, the page it is about. `order` staggers the fade in. */
export function FeatureCard({ entry, order, isNew }: { entry: ChangelogEntryData; order: number; isNew: boolean }) {
    const Icon = changelogIcon(entry.icon);
    const tone = iconTone(entry.slug);
    const style: CSSProperties = { animationDelay: `${Math.min(order, 8) * 60}ms` };

    return (
        <article
            style={style}
            className="flex flex-col gap-3 rounded-[14px] border border-hair bg-panel p-4 motion-safe:animate-[row-enter_0.5s_cubic-bezier(0.16,1,0.3,1)_both] sm:gap-3.5 sm:px-[22px] sm:py-5"
            data-testid="changelog-feature"
        >
            <div className="flex items-center gap-2.5 sm:gap-3">
                <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-[9px] sm:size-9 sm:rounded-[10px]', TONE_CLASSES[tone])}>
                    <Icon size={18} aria-hidden />
                </span>
                <h3 className="flex-1 text-[15.5px] font-semibold leading-[1.35] sm:text-[16.5px]">{entry.title}</h3>
                {isNew ? <span className="shrink-0 rounded-pill bg-accent-soft px-[7px] py-0.5 text-[11px] font-semibold tracking-[0.03em] text-accent-text" data-testid="changelog-new">New</span> : null}
            </div>
            <div className="flex flex-col gap-3 sm:gap-4 sm:pl-12">
                {entry.bulletsHtml.length > 0 ? (
                    <ul className="flex flex-col gap-1.5">
                        {entry.bulletsHtml.map((html, index) => (
                            <li key={index} className="flex gap-2.5">
                                <span aria-hidden className="mt-[9.5px] size-1 shrink-0 rounded-full bg-hair-strong" />
                                <Prose html={html} className="min-w-0 flex-1 text-[14px] leading-[1.55] text-body/80" />
                            </li>
                        ))}
                    </ul>
                ) : null}
                {entry.imageUrl !== null && entry.link !== null ? (
                    <Link
                        href={entry.link.href}
                        aria-label={`Open ${entry.link.label}`}
                        className={cn('group relative block rounded-[10px] shadow-[0_10px_30px_-18px_rgb(16_16_20/0.25)]', LIFT, FOCUS)}
                        data-testid="changelog-link"
                    >
                        <img src={entry.imageUrl} alt="" loading="lazy" className="block h-auto max-h-[480px] w-full rounded-[10px] border border-hair bg-panel-2 object-cover object-top" />
                        <span className="absolute inset-x-0 bottom-0 flex items-center justify-between rounded-b-[10px] bg-gradient-to-b from-transparent to-black/70 px-3.5 pb-3 pt-9 text-white">
                            <span className="text-[13px] font-semibold">Open {entry.link.label}</span>
                            <ArrowRight aria-hidden size={16} className={NUDGE} />
                        </span>
                    </Link>
                ) : entry.imageUrl !== null ? (
                    <a
                        href={entry.imageUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        aria-label={`Open the screenshot of ${entry.title}`}
                        className="block cursor-zoom-in rounded-[10px] shadow-[0_10px_30px_-18px_rgb(16_16_20/0.25)] motion-safe:transition-[translate,box-shadow] motion-safe:duration-250 motion-safe:ease-[cubic-bezier(0.16,1,0.3,1)] motion-safe:hover:-translate-y-0.5 hover:shadow-[0_18px_40px_-16px_rgb(16_16_20/0.25)]"
                        data-testid="changelog-image"
                    >
                        <img src={entry.imageUrl} alt="" loading="lazy" className="block h-auto max-h-[480px] w-full rounded-[10px] border border-hair bg-panel-2 object-cover object-top" />
                    </a>
                ) : null}
                {entry.imageUrl === null && entry.link !== null ? (
                    <Link
                        href={entry.link.href}
                        className={cn('group flex items-center gap-3 rounded-[10px] border border-hair p-3.5', TILE_CLASSES[tone], LIFT, FOCUS)}
                        data-testid="changelog-link"
                    >
                        <span className={cn('flex size-[34px] shrink-0 items-center justify-center rounded-lg bg-white', ICON_TEXT[tone])}>
                            <Icon size={18} aria-hidden />
                        </span>
                        <span className="flex min-w-0 flex-1 flex-col">
                            <span className="text-[13.5px] font-semibold">Open {entry.link.label}</span>
                            <span className="truncate font-mono text-[11.5px] text-muted">{entry.link.href}</span>
                        </span>
                        <ArrowRight aria-hidden size={16} className={cn('shrink-0', ICON_TEXT[tone], NUDGE)} />
                    </Link>
                ) : null}
            </div>
        </article>
    );
}
