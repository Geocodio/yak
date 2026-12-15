import { isNewSince } from '@/components/changelog/changelogDates';
import { FeatureCard } from '@/components/changelog/FeatureCard';
import { FixList } from '@/components/changelog/FixList';
import type { ChangelogDayData } from '@/types/changelog';

/** Today's dot is filled and pings; earlier days are hollow. The ring in the page colour cuts the timeline behind it. */
function DayDot({ isToday }: { isToday: boolean }) {
    if (!isToday) {
        return <span aria-hidden className="block size-[9px] shrink-0 rounded-full border-2 border-hair-strong bg-app ring-4 ring-app sm:size-[11px]" />;
    }

    return (
        <span aria-hidden className="relative block size-[9px] shrink-0 sm:size-[11px]">
            <span className="absolute inset-0 rounded-full bg-accent opacity-50 motion-safe:animate-[ping_2.4s_cubic-bezier(0,0,0.2,1)_infinite]" />
            <span className="absolute inset-0 rounded-full bg-accent ring-4 ring-app" />
        </span>
    );
}

/**
 * A day on the timeline: the date beside its cards from `sm` up, a header that sticks to the top on a phone. The
 * phone's header clears the navigation toggle in the corner.
 */
export function ChangelogDay({ day, firstOrder, lastSeenAt }: { day: ChangelogDayData; firstOrder: number; lastSeenAt: string | null }) {
    return (
        <section className="relative flex flex-col gap-3 sm:grid sm:grid-cols-[150px_minmax(0,1fr)] sm:gap-x-7" data-testid="changelog-day">
            <div className="sticky top-0 z-[1] flex h-12 items-center gap-2.5 bg-app pl-11 sm:static sm:h-auto sm:flex-row-reverse sm:items-start sm:gap-3.5 sm:bg-transparent sm:py-0 sm:pl-0 sm:pt-2">
                <span className="flex sm:mt-[5px]"><DayDot isToday={day.isToday} /></span>
                <h2 className="flex items-baseline gap-2.5 sm:flex-1 sm:flex-col sm:items-end sm:gap-0.5 sm:text-right">
                    <span className="text-[15px] font-semibold">{day.label}</span>
                    <span className="text-[13px] font-normal text-muted sm:text-[12.5px]">{day.detail}</span>
                </h2>
            </div>
            <div className="flex min-w-0 flex-col gap-3 sm:gap-3.5">
                {day.features.map((entry, index) => <FeatureCard key={entry.slug} entry={entry} order={firstOrder + index} isNew={isNewSince(entry, lastSeenAt)} />)}
                {day.fixes.length > 0 ? <FixList fixes={day.fixes} /> : null}
            </div>
        </section>
    );
}
