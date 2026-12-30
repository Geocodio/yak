import { isNewSince } from '@/components/changelog/changelogDates';
import { FeatureCard } from '@/components/changelog/FeatureCard';
import { FixList } from '@/components/changelog/FixList';
import type { ChangelogDayData } from '@/types/changelog';

/** Today's dot is filled and pings; earlier days are hollow. The ring in the page colour cuts the timeline behind it. */
function DayDot({ isToday }: { isToday: boolean }) {
    if (!isToday) {
        return <span aria-hidden className="block size-[9px] shrink-0 rounded-full border-2 border-hair-strong bg-app ring-4 ring-app @2xl:size-[11px]" />;
    }

    return (
        <span aria-hidden className="relative block size-[9px] shrink-0 @2xl:size-[11px]">
            <span className="absolute inset-0 rounded-full bg-accent opacity-50 motion-safe:animate-[ping_2.4s_cubic-bezier(0,0,0.2,1)_infinite]" />
            <span className="absolute inset-0 rounded-full bg-accent ring-4 ring-app" />
        </span>
    );
}

/**
 * A day on the timeline: the date beside its cards when the page itself is wide enough, a header that sticks to the
 * top when it is not: on a phone, or beside the thread list on a small screen.
 */
export function ChangelogDay({ day, firstOrder, lastSeenAt }: { day: ChangelogDayData; firstOrder: number; lastSeenAt: string | null }) {
    return (
        <section className="relative flex flex-col gap-3 @2xl:grid @2xl:grid-cols-[150px_minmax(0,1fr)] @2xl:gap-x-7" data-testid="changelog-day">
            <div className="sticky top-0 z-[1] flex h-12 items-center gap-2.5 bg-app pl-1 @2xl:static @2xl:h-auto @2xl:flex-row-reverse @2xl:items-start @2xl:gap-3.5 @2xl:bg-transparent @2xl:py-0 @2xl:pl-0 @2xl:pt-2">
                <span className="flex @2xl:mt-[5px]"><DayDot isToday={day.isToday} /></span>
                <h2 className="flex items-baseline gap-2.5 @2xl:flex-1 @2xl:flex-col @2xl:items-end @2xl:gap-0.5 @2xl:text-right">
                    <span className="text-[15px] font-semibold">{day.label}</span>
                    <span className="text-[13px] font-normal text-muted @2xl:text-[12.5px]">{day.detail}</span>
                </h2>
            </div>
            <div className="flex min-w-0 flex-col gap-3 @2xl:gap-3.5">
                {day.features.map((entry, index) => <FeatureCard key={entry.slug} entry={entry} order={firstOrder + index} isNew={isNewSince(entry, lastSeenAt)} />)}
                {day.fixes.length > 0 ? <FixList fixes={day.fixes} /> : null}
            </div>
        </section>
    );
}
