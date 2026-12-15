import { cn } from '@geocodio/console-ui';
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

/** One feature: a tinted icon, the title with a New pill when it came out after the last visit, its points and a screenshot that opens full size. `order` staggers the fade in. */
export function FeatureCard({ entry, order, isNew }: { entry: ChangelogEntryData; order: number; isNew: boolean }) {
    const Icon = changelogIcon(entry.icon);
    const style: CSSProperties = { animationDelay: `${Math.min(order, 8) * 60}ms` };

    return (
        <article
            style={style}
            className="flex flex-col gap-3 rounded-[14px] border border-hair bg-panel p-4 motion-safe:animate-[row-enter_0.5s_cubic-bezier(0.16,1,0.3,1)_both] sm:gap-3.5 sm:px-[22px] sm:py-5"
            data-testid="changelog-feature"
        >
            <div className="flex items-center gap-2.5 sm:gap-3">
                <span className={cn('flex size-8 shrink-0 items-center justify-center rounded-[9px] sm:size-9 sm:rounded-[10px]', TONE_CLASSES[iconTone(entry.slug)])}>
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
                {entry.imageUrl !== null ? (
                    <a
                        href={entry.imageUrl}
                        target="_blank"
                        rel="noopener noreferrer"
                        aria-label={`Open the screenshot of ${entry.title}`}
                        className="block cursor-zoom-in rounded-[10px] shadow-[0_10px_30px_-18px_rgb(16_16_20/0.25)] motion-safe:transition-[translate,box-shadow] motion-safe:duration-250 motion-safe:ease-[cubic-bezier(0.16,1,0.3,1)] motion-safe:hover:-translate-y-0.5 hover:shadow-[0_18px_40px_-16px_rgb(16_16_20/0.25)]"
                        data-testid="changelog-image"
                    >
                        <img src={entry.imageUrl} alt="" loading="lazy" className="block h-[210px] w-full rounded-[10px] border border-hair bg-panel-2 object-cover object-top-left sm:h-[330px]" />
                    </a>
                ) : null}
            </div>
        </article>
    );
}
